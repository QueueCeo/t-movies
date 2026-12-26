<?php
declare(strict_types=1);

/**
 * Asynchronous Adaptive HLS Encoder Worker (720p @ 2800k + 480p @ 1400k).
 *
 * Polls `custom_platform_encode_jobs` for queued uploads, runs scripts/encode_hls.sh
 * safely via proc_open() argv arrays (zero shell interpolation), verifies generated
 * master.m3u8 + 720p/480p playlists and .ts segments, updates videos duration, and
 * optionally deletes the raw source .mp4 (DELETE_SOURCE_AFTER_HLS=true) to avoid 2x disk usage.
 *
 * Usage:
 *   php encoder_worker.php            # daemon loop (Docker CMD)
 *   php encoder_worker.php --once     # process at most one queued job and exit
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "CLI access only.\n";
    exit(1);
}

// Match avideo-web www-data group permissions (0775 dirs / 0664 files) on shared Linux volumes
umask(0002);

$args = $argv ?? [];
$runOnce = in_array('--once', $args, true);
$heartbeatPath = getenv('ENCODER_HEARTBEAT_FILE') ?: '/tmp/encoder/worker.heartbeat';
$storageDir = rtrim((string) (getenv('VIDEOS_CONTAINER_PATH') ?: '/mnt/storage/videos'), '/\\');
$deleteSourceEnv = strtolower(trim((string) (getenv('DELETE_SOURCE_AFTER_HLS') ?: 'true')));
$deleteSourceAfterHls = !in_array($deleteSourceEnv, ['0', 'false', 'no', 'off'], true);

$encodeScript = '/opt/encoder/encode_hls.sh';
if (!is_file($encodeScript)) {
    $encodeScript = __DIR__ . '/encode_hls.sh';
}

$dbHost = getenv('DB_HOST') ?: 'mariadb';
$dbPort = (int) (getenv('DB_PORT') ?: 3306);
$dbUser = getenv('DB_USER') ?: '';
$dbPass = getenv('DB_PASS') ?: '';
$dbName = getenv('DB_NAME') ?: '';

if ($dbUser === '' || $dbName === '') {
    fwrite(STDERR, "[encoder_worker] Missing DB_HOST/DB_USER/DB_NAME environment variables.\n");
    exit(1);
}

$touchHeartbeat = static function () use ($heartbeatPath): void {
    @file_put_contents($heartbeatPath, (string) time());
};

$connectDb = static function () use ($dbHost, $dbPort, $dbUser, $dbPass, $dbName): mysqli {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
    $db->set_charset('utf8mb4');
    return $db;
};

$ensureJobsTable = static function (mysqli $db): void {
    $db->query(
        "CREATE TABLE IF NOT EXISTS `custom_platform_encode_jobs` (
            `id` INT(11) NOT NULL AUTO_INCREMENT,
            `videos_id` INT(11) NOT NULL,
            `filename` VARCHAR(120) NOT NULL,
            `source_path` VARCHAR(255) NOT NULL,
            `status` VARCHAR(20) NOT NULL DEFAULT 'queued',
            `error_msg` VARCHAR(255) DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `started_at` DATETIME DEFAULT NULL,
            `finished_at` DATETIME DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_cp_jobs_status_created` (`status`, `created_at`),
            KEY `idx_cp_jobs_video` (`videos_id`, `id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
};

$markJobFailed = static function (mysqli $db, int $jobId, string $reason): void {
    $msg = substr(trim($reason), 0, 250);
    $st = $db->prepare("UPDATE custom_platform_encode_jobs SET status = 'failed', error_msg = ?, finished_at = NOW() WHERE id = ?");
    $st->bind_param('si', $msg, $jobId);
    $st->execute();
    $st->close();
};

$verifyHlsOutput = static function (string $outDir): bool {
    $requiredPlaylists = [
        $outDir . DIRECTORY_SEPARATOR . 'master.m3u8',
        $outDir . DIRECTORY_SEPARATOR . '720p' . DIRECTORY_SEPARATOR . 'index.m3u8',
        $outDir . DIRECTORY_SEPARATOR . '480p' . DIRECTORY_SEPARATOR . 'index.m3u8',
    ];
    foreach ($requiredPlaylists as $pl) {
        // $outDir is strictly canonicalized via realpath() inside $storageDir
        // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
        if (!is_file($pl) || (int) @filesize($pl) < 20) {
            return false;
        }
    }
    $segs720 = glob($outDir . DIRECTORY_SEPARATOR . '720p' . DIRECTORY_SEPARATOR . '*.ts') ?: [];
    $segs480 = glob($outDir . DIRECTORY_SEPARATOR . '480p' . DIRECTORY_SEPARATOR . '*.ts') ?: [];
    if (empty($segs720) || empty($segs480)) {
        return false;
    }
    foreach ([$segs720[0], $segs480[0]] as $seg) {
        // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
        if (!is_file($seg) || (int) @filesize($seg) <= 0) {
            return false;
        }
    }
    return true;
};

$processOneJob = static function (mysqli $db) use (
    $storageDir,
    $encodeScript,
    $deleteSourceAfterHls,
    $markJobFailed,
    $verifyHlsOutput,
    $touchHeartbeat
): bool {
    $touchHeartbeat();

    $sel = $db->query(
        "SELECT id, videos_id, filename, source_path FROM custom_platform_encode_jobs "
        . "WHERE status = 'queued' ORDER BY id ASC LIMIT 1"
    );
    $job = $sel ? $sel->fetch_assoc() : null;
    if ($sel) {
        $sel->free();
    }
    if (!is_array($job)) {
        return false;
    }

    $jobId = (int) $job['id'];
    $videoId = (int) $job['videos_id'];
    $rawKey = basename(trim((string) $job['filename']));

    // Atomically claim the job so multiple workers never double-encode
    $claim = $db->prepare(
        "UPDATE custom_platform_encode_jobs SET status = 'encoding', started_at = NOW(), error_msg = NULL WHERE id = ? AND status = 'queued'"
    );
    $claim->bind_param('i', $jobId);
    $claim->execute();
    $claimed = $claim->affected_rows > 0;
    $claim->close();

    if (!$claimed) {
        return false;
    }

    if ($rawKey === '' || !preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $rawKey)) {
        $markJobFailed($db, $jobId, 'Invalid media filename key');
        return true;
    }

    $storageReal = realpath($storageDir);
    if ($storageReal === false || !is_dir($storageReal)) {
        $markJobFailed($db, $jobId, 'Videos storage directory unavailable');
        return true;
    }

    $targetDir = realpath($storageReal . DIRECTORY_SEPARATOR . $rawKey);
    if ($targetDir === false || !str_starts_with($targetDir, $storageReal . DIRECTORY_SEPARATOR) || !is_dir($targetDir)) {
        $markJobFailed($db, $jobId, 'Video media directory not found');
        return true;
    }

    $sourceFile = basename(trim((string) $job['source_path']));
    if ($sourceFile === '' || !preg_match('/^[a-zA-Z0-9_.-]{1,120}\.mp4$/i', $sourceFile)) {
        $sourceFile = $rawKey . '.mp4';
    }
    $sourceReal = realpath($targetDir . DIRECTORY_SEPARATOR . $sourceFile);
    if ($sourceReal === false || !str_starts_with($sourceReal, $targetDir . DIRECTORY_SEPARATOR) || !is_file($sourceReal)) {
        $markJobFailed($db, $jobId, 'Source MP4 file missing');
        return true;
    }

    if (!is_file($encodeScript)) {
        $markJobFailed($db, $jobId, 'encode_hls.sh script missing');
        return true;
    }

    fwrite(STDOUT, "[encoder_worker] Job #{$jobId} (video #{$videoId}, {$rawKey}): encoding 720p + 480p adaptive HLS...\n");

    $cmd = ['/bin/sh', $encodeScript, $sourceReal, $targetDir];
    // Fixed /bin/sh + repo encode_hls.sh with strictly realpath-contained paths (zero shell interpolation)
    // nosemgrep: php.lang.security.tainted-exec.tainted-exec, php.lang.security.exec-use
    $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        $markJobFailed($db, $jobId, 'Unable to start encode_hls.sh process');
        return true;
    }
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);
    $touchHeartbeat();

    if ($exitCode !== 0 || !$verifyHlsOutput($targetDir)) {
        $errSnippet = trim($stderr !== '' ? $stderr : $stdout);
        $markJobFailed($db, $jobId, 'HLS transcode failed (exit ' . $exitCode . '): ' . substr($errSnippet, -180));
        fwrite(STDERR, "[encoder_worker] Job #{$jobId} FAILED (exit={$exitCode})\n");
        return true;
    }

    // Probe duration from source MP4 before optional cleanup
    $durationSec = 0;
    $durationStr = '';
    if (is_executable('/usr/bin/ffprobe')) {
        $probeCmd = [
            '/usr/bin/ffprobe', '-v', 'error',
            '-show_entries', 'format=duration',
            '-of', 'default=noprint_wrappers=1:nokey=1',
            $sourceReal,
        ];
        // nosemgrep: php.lang.security.tainted-exec.tainted-exec, php.lang.security.exec-use
        $p2 = proc_open($probeCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
        if (is_resource($p2)) {
            $durOut = trim((string) stream_get_contents($pipes2[1]));
            stream_get_contents($pipes2[2]);
            fclose($pipes2[1]);
            fclose($pipes2[2]);
            proc_close($p2);
            if (is_numeric($durOut) && (float) $durOut > 0) {
                $durationSec = (int) round((float) $durOut);
                $durationStr = sprintf(
                    '%02d:%02d:%02d',
                    intdiv($durationSec, 3600),
                    intdiv($durationSec % 3600, 60),
                    $durationSec % 60
                );
            }
        }
    }

    if ($durationSec > 0 && $videoId > 0) {
        $uVid = $db->prepare('UPDATE videos SET duration = ?, duration_in_seconds = ?, modified = NOW() WHERE id = ?');
        $uVid->bind_param('sii', $durationStr, $durationSec, $videoId);
        $uVid->execute();
        $uVid->close();
    }

    // Remove source MP4 after verified adaptive HLS output when DELETE_SOURCE_AFTER_HLS=true (avoids 2x storage cost)
    if ($deleteSourceAfterHls) {
        // $sourceReal is strictly canonicalized inside $targetDir and verified as .mp4
        // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
        if (@unlink($sourceReal)) {
            fwrite(STDOUT, "[encoder_worker] Job #{$jobId}: deleted source MP4 after verified HLS output.\n");
        }
    }

    // Mark job ready
    $done = $db->prepare("UPDATE custom_platform_encode_jobs SET status = 'ready', error_msg = NULL, finished_at = NOW() WHERE id = ?");
    $done->bind_param('i', $jobId);
    $done->execute();
    $done->close();

    // Clear public catalog cache so stream availability updates immediately
    $pubCache = $storageReal . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'cp_public_catalog_v1.json';
    if (is_file($pubCache)) {
        @unlink($pubCache);
    }

    fwrite(STDOUT, "[encoder_worker] Job #{$jobId} READY (720p + 480p master.m3u8 verified).\n");
    return true;
};

fwrite(STDOUT, "[encoder_worker] Starting adaptive HLS worker (storage={$storageDir}, delete_source=" . ($deleteSourceAfterHls ? 'true' : 'false') . ", mode=" . ($runOnce ? 'once' : 'daemon') . ")\n");
$touchHeartbeat();

do {
    try {
        $db = $connectDb();
        $ensureJobsTable($db);
        $worked = $processOneJob($db);
        $db->close();
        if ($runOnce) {
            exit(0);
        }
        if (!$worked) {
            sleep(3);
        }
    } catch (Throwable $e) {
        $touchHeartbeat();
        fwrite(STDERR, '[encoder_worker] Error: ' . $e->getMessage() . "\n");
        if ($runOnce) {
            exit(1);
        }
        sleep(5);
    }
} while (true);
