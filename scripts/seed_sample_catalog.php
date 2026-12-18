<?php
declare(strict_types=1);

/**
 * Local/Dev Temporary Sample Catalog Seeder for Queue Movies.
 *
 * Safety Guardrails:
 * - CLI-only (HTTP access returns 403).
 * - Refuses to run if APP_ENV === 'production'.
 * - Requires explicit --confirm-sample CLI flag.
 * - Flags every seeded video is_sample = 1 in custom_platform_video_meta so
 *   scripts/purge_sample_catalog.php or the Admin Panel can delete ONLY sample rows cleanly.
 * - Generates tiny valid local .mp4 + HLS (index.m3u8 + .ts) test streams using ffmpeg via proc_open()
 *   with explicit argv arrays (zero shell interpolation, zero external URLs).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "CLI access only.\n";
    exit(1);
}

$appEnv = strtolower(trim((string) (getenv('APP_ENV') ?: 'development')));
if ($appEnv === 'production' || $appEnv === 'prod') {
    fwrite(STDERR, "REFUSED: seed_sample_catalog.php cannot run when APP_ENV=production.\n");
    exit(1);
}

$args = $argv ?? [];
if (!in_array('--confirm-sample', $args, true)) {
    fwrite(STDERR, "Usage: php scripts/seed_sample_catalog.php --confirm-sample\n");
    fwrite(STDERR, "Pass --confirm-sample to confirm seeding temporary replaceable sample titles.\n");
    exit(1);
}

$repoRoot = dirname(__DIR__);
require_once $repoRoot . '/videos/configuration.php';
require_once $repoRoot . '/plugin/CustomPlatform/Objects/VideoMeta.php';

CustomPlatformVideoMeta::ensureTables();

$videosDir = rtrim((string) ($global['systemRootPath'] ?? $repoRoot . '/'), '/\\') . DIRECTORY_SEPARATOR . 'videos';

// Resolve local admin user ID
$adminId = 1;
$uRes = sqlDAL::readSql('SELECT id FROM users ORDER BY isAdmin DESC, id ASC LIMIT 1', '', [], true);
if ($uRes) {
    $uRow = sqlDAL::fetchAssoc($uRes);
    if (is_array($uRow) && !empty($uRow['id'])) {
        $adminId = (int) $uRow['id'];
    }
    sqlDAL::close($uRes);
}

// Resolve category map (clean_name => id)
$categoryMap = [];
$cRes = sqlDAL::readSql('SELECT id, name, clean_name FROM categories', '', [], true);
if ($cRes) {
    while ($cRow = sqlDAL::fetchAssoc($cRes)) {
        $categoryMap[strtolower((string) $cRow['clean_name'])] = (int) $cRow['id'];
        $categoryMap[strtolower((string) $cRow['name'])] = (int) $cRow['id'];
    }
    sqlDAL::close($cRes);
}
$resolveCategory = static function (string $key) use ($categoryMap): int {
    $k = strtolower(trim($key));
    return $categoryMap[$k] ?? ($categoryMap['agasobanuye'] ?? 1);
};

$ffmpegBin = '';
foreach (['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg'] as $candidate) {
    if (is_executable($candidate)) {
        $ffmpegBin = $candidate;
        break;
    }
}

$generateLocalMedia = static function (string $targetDir, string $filename, string $colorHex) use ($ffmpegBin): bool {
    if (!is_dir($targetDir)) {
        @mkdir($targetDir, 0775, true);
    }

    $mp4Path = $targetDir . DIRECTORY_SEPARATOR . $filename . '.mp4';
    $m3u8Path = $targetDir . DIRECTORY_SEPARATOR . 'index.m3u8';

    if ($ffmpegBin !== '' && (!file_exists($m3u8Path) || !file_exists($mp4Path))) {
        // Generate a crisp 10-second dark-cinema local test MP4 + silent AAC audio
        $mp4Args = [
            $ffmpegBin, '-y', '-loglevel', 'error',
            '-f', 'lavfi', '-i', "color=c={$colorHex}:s=640x360:d=10:r=24",
            '-f', 'lavfi', '-i', 'anullsrc=r=44100:cl=stereo',
            '-shortest',
            '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-preset', 'ultrafast', '-b:v', '450k',
            '-c:a', 'aac', '-b:a', '64k',
            '-movflags', '+faststart',
            $mp4Path,
        ];
        // CLI-only fixed ffmpeg binary + argv array (no shell invocation)
        // nosemgrep: php.lang.security.tainted-exec.tainted-exec, php.lang.security.exec-use
        $proc = proc_open($mp4Args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($proc)) {
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        }

        // Package into local HLS (index.m3u8 + seg_*.ts) so playback works while raw .mp4 stays blocked
        if (file_exists($mp4Path) && filesize($mp4Path) > 1000) {
            $hlsArgs = [
                $ffmpegBin, '-y', '-loglevel', 'error',
                '-i', $mp4Path,
                '-c', 'copy',
                '-f', 'hls',
                '-hls_time', '3',
                '-hls_list_size', '0',
                '-hls_segment_filename', $targetDir . DIRECTORY_SEPARATOR . 'seg_%03d.ts',
                $m3u8Path,
            ];
            // CLI-only fixed ffmpeg binary + argv array (no shell invocation)
            // nosemgrep: php.lang.security.tainted-exec.tainted-exec, php.lang.security.exec-use
            $proc2 = proc_open($hlsArgs, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
            if (is_resource($proc2)) {
                stream_get_contents($pipes2[1]);
                stream_get_contents($pipes2[2]);
                fclose($pipes2[1]);
                fclose($pipes2[2]);
                proc_close($proc2);
            }
        }
    }

    // Fallback: create minimal placeholder JPEG via GD if Python poster generator hasn't run yet
    $jpgPath = $targetDir . DIRECTORY_SEPARATOR . $filename . '.jpg';
    $portraitPath = $targetDir . DIRECTORY_SEPARATOR . $filename . '_portrait.jpg';
    if ((!file_exists($jpgPath) || filesize($jpgPath) < 1000) && function_exists('imagecreatetruecolor')) {
        foreach ([[$jpgPath, 1280, 720], [$portraitPath, 600, 900]] as [$dest, $w, $h]) {
            $im = imagecreatetruecolor($w, $h);
            $bg = imagecolorallocate($im, 11, 15, 23);
            $accent = imagecolorallocate($im, 228, 52, 37);
            imagefill($im, 0, 0, $bg);
            imagefilledrectangle($im, 40, $h - 140, $w - 40, $h - 132, $accent);
            imagejpeg($im, $dest, 85);
            imagedestroy($im);
        }
    }

    return file_exists($m3u8Path) || file_exists($mp4Path);
};

$samples = [
    [
        'filename' => 'qm_sample_shadow_kigali',
        'title' => 'Shadow of Kigali',
        'clean_title' => 'shadow-of-kigali',
        'description' => "An ex-intelligence courier races across East Africa to stop a covert syndicate from hijacking orbital relays before midnight.\nTranslator: Rocky",
        'category' => 'agasobanuye',
        'translator' => 'Rocky',
        'duration' => '02:08:15',
        'duration_sec' => 7695,
        'views' => 48200,
        'likes' => 4120,
        'hero' => 1,
        'suggested' => 1,
        'top10' => 1,
        'intro_start' => 1,
        'intro_end' => 6,
        'access_tier' => 'free',
        'color' => '#3B0D11',
        'cw_seconds' => 3380,
    ],
    [
        'filename' => 'qm_sample_dragon_blade_ep1',
        'title' => 'Dragon Blade Chronicles — S1:E1 The Embers Awaken',
        'clean_title' => 'dragon-blade-chronicles-s1-e1',
        'description' => "A stolen map surfaces in the northern market, drawing rival clans into a forbidden mountain valley.\nTranslator: Sankara",
        'category' => 'series',
        'translator' => 'Sankara',
        'duration' => '00:48:20',
        'duration_sec' => 2900,
        'views' => 41900,
        'likes' => 3650,
        'hero' => 0,
        'suggested' => 1,
        'top10' => 2,
        'intro_start' => 1,
        'intro_end' => 5,
        'access_tier' => 'subscriber',
        'color' => '#45230A',
        'series_name' => 'Dragon Blade Chronicles',
        'series_order' => 1,
        'cw_seconds' => 1800,
    ],
    [
        'filename' => 'qm_sample_dragon_blade_ep2',
        'title' => 'Dragon Blade Chronicles — S1:E2 Crossing the Iron Pass',
        'clean_title' => 'dragon-blade-chronicles-s1-e2',
        'description' => "Caught in an alpine storm, the travelers strike an uneasy truce with an exiled captain guarding the bridge.\nTranslator: Sankara",
        'category' => 'series',
        'translator' => 'Sankara',
        'duration' => '00:52:10',
        'duration_sec' => 3130,
        'views' => 33100,
        'likes' => 2890,
        'hero' => 0,
        'suggested' => 0,
        'top10' => null,
        'intro_start' => 1,
        'intro_end' => 5,
        'access_tier' => 'subscriber',
        'color' => '#4A1D0D',
        'series_name' => 'Dragon Blade Chronicles',
        'series_order' => 2,
    ],
    [
        'filename' => 'qm_sample_dragon_blade_ep3',
        'title' => 'Dragon Blade Chronicles — S1:E3 Citadel of Glass',
        'clean_title' => 'dragon-blade-chronicles-s1-e3',
        'description' => "Hidden loyalties inside the mountain fortress threaten to shatter the alliance before dawn.\nTranslator: Sankara",
        'category' => 'series',
        'translator' => 'Sankara',
        'duration' => '00:54:40',
        'duration_sec' => 3280,
        'views' => 29400,
        'likes' => 2610,
        'hero' => 0,
        'suggested' => 0,
        'top10' => null,
        'intro_start' => 1,
        'intro_end' => 5,
        'access_tier' => 'subscriber',
        'color' => '#3B230B',
        'series_name' => 'Dragon Blade Chronicles',
        'series_order' => 3,
    ],
    [
        'filename' => 'qm_sample_steel_horizon',
        'title' => 'Steel Horizon',
        'clean_title' => 'steel-horizon',
        'description' => "When orbital defense satellites go rogue, an elite salvage pilot leads a high-altitude rescue mission.\nTranslator: PK",
        'category' => 'action',
        'translator' => 'PK',
        'duration' => '01:56:00',
        'duration_sec' => 6960,
        'views' => 37800,
        'likes' => 3100,
        'hero' => 0,
        'suggested' => 1,
        'top10' => 3,
        'intro_start' => 2,
        'intro_end' => 6,
        'access_tier' => 'free',
        'color' => '#0C2447',
        'cw_seconds' => 4420,
    ],
    [
        'filename' => 'qm_sample_nyamirambo_trouble',
        'title' => 'Big Trouble in Nyamirambo',
        'clean_title' => 'big-trouble-in-nyamirambo',
        'description' => "Two ambitious music promoters accidentally book rival wedding bands into the same neighborhood festival.\nTranslator: Junior Giti",
        'category' => 'comedy',
        'translator' => 'Junior Giti',
        'duration' => '01:42:30',
        'duration_sec' => 6150,
        'views' => 35200,
        'likes' => 3420,
        'hero' => 0,
        'suggested' => 1,
        'top10' => 4,
        'intro_start' => 1,
        'intro_end' => 5,
        'access_tier' => 'free',
        'color' => '#083328',
    ],
    [
        'filename' => 'qm_sample_midnight_protocol',
        'title' => 'Midnight Protocol',
        'clean_title' => 'midnight-protocol',
        'description' => "A disavowed cyber analyst has six hours to uncover a mole inside a diplomatic summit.\nTranslator: Rocky",
        'category' => 'agasobanuye',
        'translator' => 'Rocky',
        'duration' => '02:01:45',
        'duration_sec' => 7305,
        'views' => 31600,
        'likes' => 2740,
        'hero' => 0,
        'suggested' => 1,
        'top10' => 5,
        'intro_start' => 2,
        'intro_end' => 7,
        'access_tier' => 'subscriber',
        'color' => '#3D0A1B',
    ],
    [
        'filename' => 'qm_sample_kigali_heist',
        'title' => 'Kigali Heist',
        'clean_title' => 'kigali-heist',
        'description' => "A retired architect assembles a sharp crew to reclaim stolen cultural artifacts from a billionaire vault.\nTranslator: Sankara",
        'category' => 'series',
        'translator' => 'Sankara',
        'duration' => '01:02:15',
        'duration_sec' => 3735,
        'views' => 28900,
        'likes' => 2550,
        'hero' => 0,
        'suggested' => 1,
        'top10' => 6,
        'intro_start' => 1,
        'intro_end' => 5,
        'access_tier' => 'subscriber',
        'color' => '#291147',
    ],
    [
        'filename' => 'qm_sample_last_samurai_kivu',
        'title' => 'Guardian of Lake Kivu',
        'clean_title' => 'guardian-of-lake-kivu',
        'description' => "A quiet martial arts master defends a lakeside town when smugglers attempt to seize the harbor.\nTranslator: PK",
        'category' => 'action',
        'translator' => 'PK',
        'duration' => '01:51:20',
        'duration_sec' => 6680,
        'views' => 26400,
        'likes' => 2290,
        'hero' => 0,
        'suggested' => 1,
        'top10' => 7,
        'intro_start' => 1,
        'intro_end' => 6,
        'access_tier' => 'subscriber',
        'color' => '#092B38',
    ],
    [
        'filename' => 'qm_sample_taxi_express',
        'title' => 'Taxi Express 250',
        'clean_title' => 'taxi-express-250',
        'description' => "A fast-talking moto rider teams up with a visiting detective for the wildest chase across Kigali's hills.\nTranslator: Junior Giti",
        'category' => 'comedy',
        'translator' => 'Junior Giti',
        'duration' => '01:36:10',
        'duration_sec' => 5770,
        'views' => 24100,
        'likes' => 2180,
        'hero' => 0,
        'suggested' => 0,
        'top10' => 8,
        'intro_start' => 1,
        'intro_end' => 5,
        'access_tier' => 'free',
        'color' => '#471C07',
    ],
    [
        'filename' => 'qm_sample_iron_convoy',
        'title' => 'Iron Convoy',
        'clean_title' => 'iron-convoy',
        'description' => "An armored medical transport crosses hostile mountain roads with rival mercenaries in pursuit.\nTranslator: Rocky",
        'category' => 'action',
        'translator' => 'Rocky',
        'duration' => '01:58:40',
        'duration_sec' => 7120,
        'views' => 21900,
        'likes' => 1950,
        'hero' => 0,
        'suggested' => 1,
        'top10' => 9,
        'intro_start' => 2,
        'intro_end' => 6,
        'access_tier' => 'subscriber',
        'color' => '#3D0F0F',
    ],
    [
        'filename' => 'qm_sample_laugh_factory',
        'title' => 'Weekend at Kimironko',
        'clean_title' => 'weekend-at-kimironko',
        'description' => "Three cousins inherit a bustling neighborhood cafe for one chaotic weekend and try to keep the secret.\nTranslator: PK",
        'category' => 'agasobanuye',
        'translator' => 'PK',
        'duration' => '01:39:05',
        'duration_sec' => 5945,
        'views' => 19800,
        'likes' => 1810,
        'hero' => 0,
        'suggested' => 0,
        'top10' => 10,
        'intro_start' => 1,
        'intro_end' => 5,
        'access_tier' => 'free',
        'color' => '#420B2B',
    ],
];

// Ensure Series playlist exists for Dragon Blade Chronicles
$seriesPlaylistId = 0;
$plCheck = sqlDAL::readSql(
    "SELECT id FROM playlists WHERE name = ? AND users_id = ? LIMIT 1",
    'si',
    ['Dragon Blade Chronicles', $adminId],
    true
);
if ($plCheck) {
    $plRow = sqlDAL::fetchAssoc($plCheck);
    if (is_array($plRow) && !empty($plRow['id'])) {
        $seriesPlaylistId = (int) $plRow['id'];
    }
    sqlDAL::close($plCheck);
}
if ($seriesPlaylistId <= 0) {
    sqlDAL::writeSql(
        "INSERT INTO playlists (name, created, modified, users_id, status, showOnTV, showOnFirstPage) VALUES (?, NOW(), NOW(), ?, 'public', 1, 1)",
        'si',
        ['Dragon Blade Chronicles', $adminId]
    );
    $plNew = sqlDAL::readSql(
        "SELECT id FROM playlists WHERE name = ? AND users_id = ? ORDER BY id DESC LIMIT 1",
        'si',
        ['Dragon Blade Chronicles', $adminId],
        true
    );
    if ($plNew) {
        $plNewRow = sqlDAL::fetchAssoc($plNew);
        if (is_array($plNewRow)) {
            $seriesPlaylistId = (int) $plNewRow['id'];
        }
        sqlDAL::close($plNew);
    }
}

$seededCount = 0;
$updatedCount = 0;
$mediaCount = 0;

foreach ($samples as $item) {
    $fn = $item['filename'];
    $targetDir = $videosDir . DIRECTORY_SEPARATOR . $fn;
    if ($generateLocalMedia($targetDir, $fn, $item['color'])) {
        $mediaCount++;
    }

    $catId = $resolveCategory($item['category']);
    $videoId = 0;
    $existingRes = sqlDAL::readSql(
        'SELECT id FROM videos WHERE filename = ? LIMIT 1',
        's',
        [$fn],
        true
    );
    if ($existingRes) {
        $exRow = sqlDAL::fetchAssoc($existingRes);
        if (is_array($exRow) && !empty($exRow['id'])) {
            $videoId = (int) $exRow['id'];
        }
        sqlDAL::close($existingRes);
    }

    $filesize = 0;
    $mp4Path = $targetDir . DIRECTORY_SEPARATOR . $fn . '.mp4';
    if (file_exists($mp4Path)) {
        $filesize = (int) filesize($mp4Path);
    }

    if ($videoId > 0) {
        sqlDAL::writeSql(
            "UPDATE videos SET title = ?, clean_title = ?, description = ?, categories_id = ?, duration = ?, duration_in_seconds = ?, views_count = ?, likes = ?, isSuggested = ?, status = 'a', can_download = 0, filesize = ?, modified = NOW() WHERE id = ?",
            'sssisiiiiii',
            [
                $item['title'],
                $item['clean_title'],
                $item['description'],
                $catId,
                $item['duration'],
                $item['duration_sec'],
                $item['views'],
                $item['likes'],
                $item['suggested'],
                $filesize,
                $videoId,
            ]
        );
        $updatedCount++;
    } else {
        sqlDAL::writeSql(
            "INSERT INTO videos (title, clean_title, description, views_count, likes, status, created, modified, users_id, categories_id, filename, duration, duration_in_seconds, type, isSuggested, can_download, can_share, filesize) "
            . "VALUES (?, ?, ?, ?, ?, 'a', NOW(), NOW(), ?, ?, ?, ?, ?, 'video', ?, 0, 1, ?)",
            'sssiiiissiii',
            [
                $item['title'],
                $item['clean_title'],
                $item['description'],
                $item['views'],
                $item['likes'],
                $adminId,
                $catId,
                $fn,
                $item['duration'],
                $item['duration_sec'],
                $item['suggested'],
                $filesize,
            ]
        );
        $idRes = sqlDAL::readSql('SELECT id FROM videos WHERE filename = ? ORDER BY id DESC LIMIT 1', 's', [$fn], true);
        if ($idRes) {
            $idRow = sqlDAL::fetchAssoc($idRes);
            if (is_array($idRow)) {
                $videoId = (int) $idRow['id'];
            }
            sqlDAL::close($idRes);
        }
        $seededCount++;
    }

    if ($videoId <= 0) {
        continue;
    }

    // Track in custom_platform_video_meta with is_sample = 1
    CustomPlatformVideoMeta::upsert($videoId, [
        'translator_name' => $item['translator'],
        'is_sample' => 1,
        'is_featured_hero' => $item['hero'],
        'top10_rank' => $item['top10'],
        'intro_start_sec' => $item['intro_start'],
        'intro_end_sec' => $item['intro_end'],
        'access_tier' => $item['access_tier'],
        'is_hidden_takedown' => 0,
    ]);

    // Link multi-episode series to playlist
    if (!empty($item['series_name']) && $seriesPlaylistId > 0) {
        $linkCheck = sqlDAL::readSql(
            'SELECT 1 FROM playlists_has_videos WHERE playlists_id = ? AND videos_id = ? LIMIT 1',
            'ii',
            [$seriesPlaylistId, $videoId],
            true
        );
        $linked = $linkCheck && sqlDAL::fetchAssoc($linkCheck);
        if ($linkCheck) {
            sqlDAL::close($linkCheck);
        }
        if (!$linked) {
            sqlDAL::writeSql(
                'INSERT INTO playlists_has_videos (playlists_id, videos_id, `order`) VALUES (?, ?, ?)',
                'iii',
                [$seriesPlaylistId, $videoId, (int) ($item['series_order'] ?? 1)]
            );
        }
    }

    // Seed Continue Watching progress entry on local admin user
    if (!empty($item['cw_seconds'])) {
        $statCheck = sqlDAL::readSql(
            'SELECT id FROM videos_statistics WHERE users_id = ? AND videos_id = ? LIMIT 1',
            'ii',
            [$adminId, $videoId],
            true
        );
        $statRow = $statCheck ? sqlDAL::fetchAssoc($statCheck) : null;
        if ($statCheck) {
            sqlDAL::close($statCheck);
        }
        if (is_array($statRow) && !empty($statRow['id'])) {
            sqlDAL::writeSql(
                'UPDATE videos_statistics SET lastVideoTime = ?, seconds_watching_video = ?, modified = NOW() WHERE id = ?',
                'iii',
                [(int) $item['cw_seconds'], (int) $item['cw_seconds'], (int) $statRow['id']]
            );
        } else {
            sqlDAL::writeSql(
                "INSERT INTO videos_statistics (`when`, ip, users_id, videos_id, created, modified, lastVideoTime, session_id, seconds_watching_video) "
                . "VALUES (NOW(), '127.0.0.1', ?, ?, NOW(), NOW(), ?, 'qm_sample_session', ?)",
                'iiii',
                [$adminId, $videoId, (int) $item['cw_seconds'], (int) $item['cw_seconds']]
            );
        }
    }
}

CustomPlatformVideoMeta::clearAVideoFileCache($videosDir);

echo "[seed_sample_catalog] Seeded={$seededCount} Updated={$updatedCount} LocalMediaReady={$mediaCount} SeriesPlaylistID={$seriesPlaylistId}\n";
echo "[seed_sample_catalog] All seeded rows are flagged is_sample=1 and can be cleanly removed via scripts/purge_sample_catalog.php or the Admin Panel.\n";
