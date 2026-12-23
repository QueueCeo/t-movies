<?php
declare(strict_types=1);

/**
 * Shared DB, media path, HLS signing, and encoding-queue helper for CustomPlatform.
 *
 * Strictly uses parameterized sqlDAL prepared statements (zero raw SQL interpolation).
 */
class CustomPlatformVideoMeta
{
    public const ACCESS_FREE = 'free';
    public const ACCESS_SUBSCRIBER = 'subscriber';
    public const MAX_STREAM_TTL_SEC = 7200; // 2 hours max

    private static bool $tablesEnsured = false;

    public static function ensureTables(): void
    {
        if (self::$tablesEnsured || !class_exists('sqlDAL')) {
            return;
        }

        sqlDAL::writeSql(
            "CREATE TABLE IF NOT EXISTS `custom_platform_video_meta` (
                `videos_id` INT(11) NOT NULL,
                `translator_name` VARCHAR(80) DEFAULT NULL,
                `is_sample` TINYINT(1) NOT NULL DEFAULT 0,
                `is_featured_hero` TINYINT(1) NOT NULL DEFAULT 0,
                `top10_rank` INT(11) DEFAULT NULL,
                `intro_start_sec` INT(11) NOT NULL DEFAULT 0,
                `intro_end_sec` INT(11) NOT NULL DEFAULT 0,
                `access_tier` VARCHAR(20) NOT NULL DEFAULT 'subscriber',
                `is_hidden_takedown` TINYINT(1) NOT NULL DEFAULT 0,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`videos_id`),
                KEY `idx_cp_meta_sample` (`is_sample`),
                KEY `idx_cp_meta_hero` (`is_featured_hero`),
                KEY `idx_cp_meta_top10` (`top10_rank`),
                KEY `idx_cp_meta_takedown` (`is_hidden_takedown`),
                KEY `idx_cp_meta_takedown_hero_rank` (`is_hidden_takedown`, `is_featured_hero`, `top10_rank`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        sqlDAL::writeSql(
            "CREATE TABLE IF NOT EXISTS `custom_platform_user_subscriptions` (
                `users_id` INT(11) NOT NULL,
                `status` VARCHAR(20) NOT NULL DEFAULT 'active',
                `expires_at` DATETIME DEFAULT NULL,
                `notes` VARCHAR(255) DEFAULT NULL,
                `updated_by` INT(11) DEFAULT NULL,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`users_id`),
                KEY `idx_cp_sub_expires` (`expires_at`),
                KEY `idx_cp_sub_status_expires` (`status`, `expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        sqlDAL::writeSql(
            "CREATE TABLE IF NOT EXISTS `custom_platform_webhook_events` (
                `event_id` VARCHAR(128) NOT NULL,
                `provider` VARCHAR(64) NOT NULL DEFAULT 'webhook',
                `event_type` VARCHAR(64) NOT NULL,
                `processed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`event_id`),
                KEY `idx_cp_webhook_processed` (`processed_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        sqlDAL::writeSql(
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

        // Idempotent in-place column & scale-index migrations for upgraded databases
        self::ensureColumnExists('custom_platform_user_subscriptions', 'status', "VARCHAR(20) NOT NULL DEFAULT 'active' AFTER `users_id`");
        self::ensureColumnExists('custom_platform_webhook_events', 'provider', "VARCHAR(64) NOT NULL DEFAULT 'webhook' AFTER `event_id`");
        self::ensureIndexExists('custom_platform_video_meta', 'idx_cp_meta_takedown_hero_rank', '(`is_hidden_takedown`, `is_featured_hero`, `top10_rank`)');
        self::ensureIndexExists('custom_platform_user_subscriptions', 'idx_cp_sub_status_expires', '(`status`, `expires_at`)');
        self::ensureIndexExists('videos', 'idx_videos_status_created', '(`status`, `created`)');
        self::ensureIndexExists('videos_statistics', 'idx_vs_users_modified', '(`users_id`, `modified`)');

        self::$tablesEnsured = true;
    }

    private static function ensureColumnExists(string $table, string $column, string $definition): void
    {
        $res = sqlDAL::readSql(
            'SELECT COUNT(*) AS cnt FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            'ss',
            [$table, $column],
            true
        );
        $row = $res ? sqlDAL::fetchAssoc($res) : null;
        if ($res) {
            sqlDAL::close($res);
        }
        if ((int) ($row['cnt'] ?? 0) === 0) {
            if ($table === 'custom_platform_user_subscriptions' && $column === 'status') {
                sqlDAL::writeSql("ALTER TABLE `custom_platform_user_subscriptions` ADD COLUMN `status` VARCHAR(20) NOT NULL DEFAULT 'active' AFTER `users_id`");
            } elseif ($table === 'custom_platform_webhook_events' && $column === 'provider') {
                sqlDAL::writeSql("ALTER TABLE `custom_platform_webhook_events` ADD COLUMN `provider` VARCHAR(64) NOT NULL DEFAULT 'webhook' AFTER `event_id`");
            }
        }
    }

    private static function ensureIndexExists(string $table, string $indexName, string $columnsSql): void
    {
        $tRes = sqlDAL::readSql(
            'SELECT COUNT(*) AS cnt FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            's',
            [$table],
            true
        );
        $tRow = $tRes ? sqlDAL::fetchAssoc($tRes) : null;
        if ($tRes) {
            sqlDAL::close($tRes);
        }
        if ((int) ($tRow['cnt'] ?? 0) === 0) {
            return;
        }

        $res = sqlDAL::readSql(
            'SELECT COUNT(*) AS cnt FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
            'ss',
            [$table, $indexName],
            true
        );
        $row = $res ? sqlDAL::fetchAssoc($res) : null;
        if ($res) {
            sqlDAL::close($res);
        }
        if ((int) ($row['cnt'] ?? 0) > 0) {
            return;
        }

        // Strictly static allowlisted DDL statements (zero dynamic SQL interpolation)
        if ($table === 'custom_platform_video_meta' && $indexName === 'idx_cp_meta_takedown_hero_rank') {
            sqlDAL::writeSql('CREATE INDEX `idx_cp_meta_takedown_hero_rank` ON `custom_platform_video_meta` (`is_hidden_takedown`, `is_featured_hero`, `top10_rank`)');
        } elseif ($table === 'custom_platform_user_subscriptions' && $indexName === 'idx_cp_sub_status_expires') {
            sqlDAL::writeSql('CREATE INDEX `idx_cp_sub_status_expires` ON `custom_platform_user_subscriptions` (`status`, `expires_at`)');
        } elseif ($table === 'videos' && $indexName === 'idx_videos_status_created') {
            sqlDAL::writeSql('CREATE INDEX `idx_videos_status_created` ON `videos` (`status`, `created`)');
        } elseif ($table === 'videos_statistics' && $indexName === 'idx_vs_users_modified') {
            sqlDAL::writeSql('CREATE INDEX `idx_vs_users_modified` ON `videos_statistics` (`users_id`, `modified`)');
        }
    }

    public static function getByVideoId(int $videoId, bool $refresh = false): ?array
    {
        if ($videoId <= 0 || !class_exists('sqlDAL')) {
            return null;
        }
        self::ensureTables();
        $res = sqlDAL::readSql(
            'SELECT videos_id, translator_name, is_sample, is_featured_hero, top10_rank, '
            . 'intro_start_sec, intro_end_sec, access_tier, is_hidden_takedown, updated_at '
            . 'FROM custom_platform_video_meta WHERE videos_id = ? LIMIT 1',
            'i',
            [$videoId],
            $refresh
        );
        $row = $res ? sqlDAL::fetchAssoc($res) : null;
        if ($res) {
            sqlDAL::close($res);
        }
        return is_array($row) ? $row : null;
    }

    public static function upsert(int $videoId, array $fields): bool
    {
        if ($videoId <= 0 || !class_exists('sqlDAL')) {
            return false;
        }
        self::ensureTables();

        $existing = self::getByVideoId($videoId, true) ?? [];
        $translator = array_key_exists('translator_name', $fields)
            ? self::cleanTranslator($fields['translator_name'])
            : ($existing['translator_name'] ?? null);
        $isSample = array_key_exists('is_sample', $fields)
            ? ((int) !empty($fields['is_sample']))
            : (int) ($existing['is_sample'] ?? 0);
        $isHero = array_key_exists('is_featured_hero', $fields)
            ? ((int) !empty($fields['is_featured_hero']))
            : (int) ($existing['is_featured_hero'] ?? 0);

        $top10 = array_key_exists('top10_rank', $fields)
            ? self::cleanTop10Rank($fields['top10_rank'])
            : (isset($existing['top10_rank']) && $existing['top10_rank'] !== null ? (int) $existing['top10_rank'] : null);

        $introStart = array_key_exists('intro_start_sec', $fields)
            ? max(0, (int) $fields['intro_start_sec'])
            : (int) ($existing['intro_start_sec'] ?? 0);
        $introEnd = array_key_exists('intro_end_sec', $fields)
            ? max(0, (int) $fields['intro_end_sec'])
            : (int) ($existing['intro_end_sec'] ?? 0);

        $tierRaw = array_key_exists('access_tier', $fields)
            ? strtolower(trim((string) $fields['access_tier']))
            : strtolower((string) ($existing['access_tier'] ?? self::ACCESS_SUBSCRIBER));
        $accessTier = in_array($tierRaw, [self::ACCESS_FREE, self::ACCESS_SUBSCRIBER], true)
            ? $tierRaw
            : self::ACCESS_SUBSCRIBER;

        $isHidden = array_key_exists('is_hidden_takedown', $fields)
            ? ((int) !empty($fields['is_hidden_takedown']))
            : (int) ($existing['is_hidden_takedown'] ?? 0);

        if ($isHero === 1) {
            sqlDAL::writeSql('UPDATE custom_platform_video_meta SET is_featured_hero = 0 WHERE videos_id <> ?', 'i', [$videoId]);
        }

        if ($top10 !== null) {
            sqlDAL::writeSql(
                'UPDATE custom_platform_video_meta SET top10_rank = NULL WHERE top10_rank = ? AND videos_id <> ?',
                'ii',
                [$top10, $videoId]
            );
        }

        $sql = 'INSERT INTO custom_platform_video_meta '
            . '(videos_id, translator_name, is_sample, is_featured_hero, top10_rank, intro_start_sec, intro_end_sec, access_tier, is_hidden_takedown, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW()) '
            . 'ON DUPLICATE KEY UPDATE '
            . 'translator_name = VALUES(translator_name), '
            . 'is_sample = VALUES(is_sample), '
            . 'is_featured_hero = VALUES(is_featured_hero), '
            . 'top10_rank = VALUES(top10_rank), '
            . 'intro_start_sec = VALUES(intro_start_sec), '
            . 'intro_end_sec = VALUES(intro_end_sec), '
            . 'access_tier = VALUES(access_tier), '
            . 'is_hidden_takedown = VALUES(is_hidden_takedown), '
            . 'updated_at = NOW()';

        return (bool) sqlDAL::writeSql(
            $sql,
            'isiiiiisi',
            [$videoId, $translator, $isSample, $isHero, $top10, $introStart, $introEnd, $accessTier, $isHidden]
        );
    }

    public static function cleanTranslator($value): ?string
    {
        if ($value === null) {
            return null;
        }
        $clean = trim(strip_tags((string) $value));
        if ($clean === '') {
            return null;
        }
        return mb_substr($clean, 0, 80);
    }

    public static function cleanTop10Rank($value): ?int
    {
        if ($value === null || $value === '' || $value === '0' || $value === 0) {
            return null;
        }
        $rank = (int) $value;
        return ($rank >= 1 && $rank <= 10) ? $rank : null;
    }

    /**
     * Strictly validates a video media directory key (alphanumeric, underscore, hyphen only)
     * so untrusted path traversal or PHP stream wrappers (http://, phar://) can never reach filesystem calls.
     */
    public static function sanitizeMediaKey(string $raw): string
    {
        $clean = basename(trim($raw));
        if ($clean === '' || !preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $clean)) {
            return '';
        }
        return $clean;
    }

    /**
     * Validates a relative HLS/media file path inside a single video directory
     * (allows top-level files like "master.m3u8" or 1-level rendition files like "720p/seg_0001.ts").
     */
    public static function sanitizeRelativeMediaPath(string $raw): string
    {
        $normalized = str_replace('\\', '/', trim($raw));
        $normalized = ltrim($normalized, '/');
        if ($normalized === '' || str_contains($normalized, '..') || str_contains($normalized, "\0")) {
            return '';
        }
        if (!preg_match('/^(?:[a-zA-Z0-9_-]{1,32}\/)?[a-zA-Z0-9_.-]{1,120}$/', $normalized)) {
            return '';
        }
        return $normalized;
    }

    /**
     * Checks whether a media file exists strictly inside $videosDir/<safeKey>/<safeRelativePath>
     * using regex allowlist + realpath() containment.
     */
    public static function safeMediaFileExists(string $videosDir, string $mediaKey, string $relativeFile): bool
    {
        return self::resolveSafeMediaPath($videosDir, $mediaKey, $relativeFile) !== '';
    }

    /**
     * Resolves an existing file strictly inside $videosDir/<safeKey>/<safeRelativePath>,
     * returning the canonical realpath or '' if invalid/missing.
     */
    public static function resolveSafeMediaPath(string $videosDir, string $mediaKey, string $relativeFile): string
    {
        $safeKey = self::sanitizeMediaKey($mediaKey);
        $safeRel = self::sanitizeRelativeMediaPath($relativeFile);
        if ($safeKey === '' || $safeRel === '') {
            return '';
        }
        $rootReal = realpath($videosDir);
        if ($rootReal === false) {
            return '';
        }
        $mediaDirReal = realpath($rootReal . DIRECTORY_SEPARATOR . $safeKey);
        if ($mediaDirReal === false || !str_starts_with($mediaDirReal, $rootReal . DIRECTORY_SEPARATOR) || !is_dir($mediaDirReal)) {
            return '';
        }
        $candidate = realpath($mediaDirReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $safeRel));
        if ($candidate === false || !str_starts_with($candidate, $mediaDirReal . DIRECTORY_SEPARATOR) || !is_file($candidate)) {
            return '';
        }
        return $candidate;
    }

    /**
     * Returns the preferred HLS entry playlist ('master.m3u8' for multi-bitrate ABR, else 'index.m3u8'), or ''.
     */
    public static function resolveVideoEntryPlaylist(string $videosDir, string $mediaKey): string
    {
        if (self::safeMediaFileExists($videosDir, $mediaKey, 'master.m3u8')) {
            return 'master.m3u8';
        }
        if (self::safeMediaFileExists($videosDir, $mediaKey, 'index.m3u8')) {
            return 'index.m3u8';
        }
        return '';
    }

    /**
     * Derives a dedicated HMAC signing key for short-lived HLS playback tokens
     * strictly from AVIDEO_SALT / $global['salt'] (never reuses the raw salt directly).
     */
    public static function deriveStreamSigningKey(): string
    {
        global $global;
        $salt = '';
        $envSalt = getenv('AVIDEO_SALT');
        if (is_string($envSalt) && trim($envSalt) !== '') {
            $salt = trim($envSalt);
        } elseif (!empty($global['salt']) && is_string($global['salt'])) {
            $salt = trim($global['salt']);
        }
        if ($salt === '') {
            return '';
        }
        return hash_hmac('sha256', 'custom_platform_hls_stream_v1', $salt);
    }

    /**
     * Computes a compact client binding hash (User-Agent + IPv4 /24 or IPv6 /48 prefix)
     * to prevent casual sharing of tokenized .m3u8/.ts URLs across devices/networks.
     */
    public static function getClientBindingHash(): string
    {
        $key = self::deriveStreamSigningKey();
        if ($key === '') {
            return '';
        }
        $ua = strtolower(trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')));
        $ip = function_exists('getRealIpAddr')
            ? trim((string) getRealIpAddr())
            : trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));

        $ipBucket = 'unknown';
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ip);
            $ipBucket = $parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.0/24';
        } elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = @inet_pton($ip);
            $ipBucket = $packed !== false ? bin2hex(substr($packed, 0, 6)) . '::/48' : $ip;
        }

        return substr(hash_hmac('sha256', $ua . '|' . $ipBucket, $key), 0, 16);
    }

    /**
     * Signs a short-lived HLS stream token (max TTL 2 hours).
     *
     * @return array{exp:int,u:int,sig:string}
     */
    public static function mintStreamToken(int $videoId, int $userId, string $relPath, int $ttlSec = 7200): array
    {
        $key = self::deriveStreamSigningKey();
        $safeRel = self::sanitizeRelativeMediaPath($relPath);
        if ($key === '' || $videoId <= 0 || $safeRel === '') {
            return ['exp' => 0, 'u' => 0, 'sig' => ''];
        }
        $ttl = max(60, min(self::MAX_STREAM_TTL_SEC, $ttlSec));
        $exp = time() + $ttl;
        $bind = self::getClientBindingHash();
        $payload = "{$videoId}|{$userId}|{$safeRel}|{$exp}|{$bind}";
        $sig = hash_hmac('sha256', $payload, $key);
        return ['exp' => $exp, 'u' => $userId, 'sig' => $sig];
    }

    /**
     * Verifies a signed HLS stream token in constant time.
     */
    public static function verifyStreamToken(int $videoId, int $userId, string $relPath, int $exp, string $sig): bool
    {
        $key = self::deriveStreamSigningKey();
        $safeRel = self::sanitizeRelativeMediaPath($relPath);
        if ($key === '' || $videoId <= 0 || $safeRel === '' || $exp <= 0 || !preg_match('/^[a-f0-9]{64}$/', $sig)) {
            return false;
        }
        $now = time();
        if ($exp < $now || $exp > ($now + self::MAX_STREAM_TTL_SEC + 60)) {
            return false;
        }
        $bind = self::getClientBindingHash();
        $expected = hash_hmac('sha256', "{$videoId}|{$userId}|{$safeRel}|{$exp}|{$bind}", $key);
        return hash_equals($expected, $sig);
    }

    /**
     * Builds a signed stream.php playback URL for an authorized viewer.
     */
    public static function buildSignedStreamUrl(
        string $rootUrl,
        int $videoId,
        int $userId,
        string $relPath,
        int $ttlSec = 7200
    ): string {
        $tok = self::mintStreamToken($videoId, $userId, $relPath, $ttlSec);
        if ($tok['sig'] === '') {
            return '';
        }
        $base = rtrim($rootUrl, '/') . '/plugin/CustomPlatform/stream.php';
        return $base
            . '?v=' . $videoId
            . '&f=' . rawurlencode($relPath)
            . '&u=' . $userId
            . '&exp=' . $tok['exp']
            . '&sig=' . $tok['sig'];
    }

    public static function enqueueEncodeJob(int $videoId, string $filename, string $sourceRelPath): int
    {
        if ($videoId <= 0 || !class_exists('sqlDAL')) {
            return 0;
        }
        self::ensureTables();
        $safeKey = self::sanitizeMediaKey($filename);
        if ($safeKey === '') {
            return 0;
        }
        // Cancel any older pending queued job for the same video before inserting a fresh one
        sqlDAL::writeSql(
            "UPDATE custom_platform_encode_jobs SET status = 'superseded', finished_at = NOW() WHERE videos_id = ? AND status = 'queued'",
            'i',
            [$videoId]
        );
        sqlDAL::writeSql(
            "INSERT INTO custom_platform_encode_jobs (videos_id, filename, source_path, status, created_at) VALUES (?, ?, ?, 'queued', NOW())",
            'iss',
            [$videoId, $safeKey, $sourceRelPath]
        );
        $res = sqlDAL::readSql(
            'SELECT id FROM custom_platform_encode_jobs WHERE videos_id = ? ORDER BY id DESC LIMIT 1',
            'i',
            [$videoId],
            true
        );
        $row = $res ? sqlDAL::fetchAssoc($res) : null;
        if ($res) {
            sqlDAL::close($res);
        }
        return is_array($row) ? (int) ($row['id'] ?? 0) : 0;
    }

    /**
     * Returns latest encode job status map keyed by videos_id.
     *
     * @return array<int, array{status:string,error_msg:string}>
     */
    public static function getLatestEncodeStatusMap(): array
    {
        if (!class_exists('sqlDAL')) {
            return [];
        }
        self::ensureTables();
        $res = sqlDAL::readSql(
            'SELECT j.videos_id, j.status, j.error_msg '
            . 'FROM custom_platform_encode_jobs j '
            . 'INNER JOIN (SELECT videos_id, MAX(id) AS max_id FROM custom_platform_encode_jobs GROUP BY videos_id) latest '
            . 'ON latest.max_id = j.id',
            '',
            [],
            true
        );
        $map = [];
        if ($res) {
            while ($row = sqlDAL::fetchAssoc($res)) {
                $map[(int) $row['videos_id']] = [
                    'status' => trim((string) ($row['status'] ?? '')),
                    'error_msg' => trim((string) ($row['error_msg'] ?? '')),
                ];
            }
            sqlDAL::close($res);
        }
        return $map;
    }

    public static function isSubscriptionExpired(int $userId): bool
    {
        if ($userId <= 0 || !class_exists('sqlDAL')) {
            return false;
        }
        self::ensureTables();
        $res = sqlDAL::readSql(
            'SELECT status, expires_at FROM custom_platform_user_subscriptions WHERE users_id = ? LIMIT 1',
            'i',
            [$userId],
            true
        );
        $row = $res ? sqlDAL::fetchAssoc($res) : null;
        if ($res) {
            sqlDAL::close($res);
        }
        if (!is_array($row)) {
            return false;
        }
        if (strtolower((string) ($row['status'] ?? 'active')) === 'revoked') {
            return true;
        }
        if (empty($row['expires_at'])) {
            return false;
        }
        $ts = strtotime((string) $row['expires_at']);
        return $ts !== false && $ts < time();
    }

    /**
     * Safely deletes ONLY videos marked is_sample = 1 in custom_platform_video_meta
     * along with their generated sample media folders, stats, playlist links, and empty sample playlists.
     * Leaves real uploaded videos (is_sample = 0 or untracked) 100% untouched.
     *
     * @return array{deleted_videos:int, deleted_files:int, deleted_playlists:int}
     */
    public static function purgeSampleVideos(string $videosRootDir): array
    {
        self::ensureTables();
        $deletedVideos = 0;
        $deletedFiles = 0;
        $deletedPlaylists = 0;

        $res = sqlDAL::readSql(
            'SELECT m.videos_id, v.filename '
            . 'FROM custom_platform_video_meta m '
            . 'LEFT JOIN videos v ON v.id = m.videos_id '
            . 'WHERE m.is_sample = 1',
            '',
            [],
            true
        );

        $sampleRows = [];
        if ($res) {
            while ($row = sqlDAL::fetchAssoc($res)) {
                $sampleRows[] = $row;
            }
            sqlDAL::close($res);
        }

        if (empty($sampleRows)) {
            return [
                'deleted_videos' => 0,
                'deleted_files' => 0,
                'deleted_playlists' => 0,
            ];
        }

        $videosRootReal = realpath($videosRootDir);
        $candidatePlaylists = [];

        foreach ($sampleRows as $row) {
            $vid = (int) ($row['videos_id'] ?? 0);
            $filename = trim((string) ($row['filename'] ?? ''));

            if ($vid > 0) {
                $plRes = sqlDAL::readSql(
                    'SELECT playlists_id FROM playlists_has_videos WHERE videos_id = ?',
                    'i',
                    [$vid],
                    true
                );
                if ($plRes) {
                    while ($plRow = sqlDAL::fetchAssoc($plRes)) {
                        $candidatePlaylists[(int) $plRow['playlists_id']] = true;
                    }
                    sqlDAL::close($plRes);
                }

                sqlDAL::writeSql('DELETE FROM playlists_has_videos WHERE videos_id = ?', 'i', [$vid]);
                sqlDAL::writeSql('DELETE FROM videos_statistics WHERE videos_id = ?', 'i', [$vid]);
                sqlDAL::writeSql('DELETE FROM custom_platform_encode_jobs WHERE videos_id = ?', 'i', [$vid]);
                sqlDAL::writeSql('DELETE FROM custom_platform_video_meta WHERE videos_id = ? AND is_sample = 1', 'i', [$vid]);
                sqlDAL::writeSql('DELETE FROM videos WHERE id = ?', 'i', [$vid]);
                $deletedVideos++;
            }

            // Strictly validate filename before removing local sample media folder
            if ($videosRootReal !== false && $filename !== '' && preg_match('/^qm_sample_[a-z0-9_]+$/', $filename)) {
                $targetDir = $videosRootReal . DIRECTORY_SEPARATOR . $filename;
                $resolved = realpath($targetDir);
                if ($resolved !== false && str_starts_with($resolved, $videosRootReal . DIRECTORY_SEPARATOR) && is_dir($resolved)) {
                    $deletedFiles += self::removeDirectoryContents($resolved);
                    @rmdir($resolved);
                }
            }
        }

        // Remove any sample playlists that are now completely empty
        foreach (array_keys($candidatePlaylists) as $playlistId) {
            if ($playlistId <= 0) {
                continue;
            }
            $cntRes = sqlDAL::readSql(
                'SELECT COUNT(*) AS cnt FROM playlists_has_videos WHERE playlists_id = ?',
                'i',
                [$playlistId],
                true
            );
            $cntRow = $cntRes ? sqlDAL::fetchAssoc($cntRes) : null;
            if ($cntRes) {
                sqlDAL::close($cntRes);
            }
            if ((int) ($cntRow['cnt'] ?? 1) === 0) {
                sqlDAL::writeSql('DELETE FROM playlists WHERE id = ?', 'i', [$playlistId]);
                $deletedPlaylists++;
            }
        }

        self::clearAVideoFileCache($videosRootDir);

        return [
            'deleted_videos' => $deletedVideos,
            'deleted_files' => $deletedFiles,
            'deleted_playlists' => $deletedPlaylists,
        ];
    }

    public static function clearAVideoFileCache(string $videosRootDir): void
    {
        $cacheDir = rtrim($videosRootDir, '/\\') . DIRECTORY_SEPARATOR . 'cache';
        if (!is_dir($cacheDir)) {
            return;
        }
        $items = @scandir($cacheDir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..' || $item === '.gitkeep') {
                continue;
            }
            $full = $cacheDir . DIRECTORY_SEPARATOR . $item;
            if (is_file($full)) {
                @unlink($full);
            }
        }
    }

    private static function removeDirectoryContents(string $dir): int
    {
        $removed = 0;
        $entries = @scandir($dir);
        if (!is_array($entries)) {
            return 0;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $removed += self::removeDirectoryContents($path);
                @rmdir($path);
            } elseif (is_file($path)) {
                if (@unlink($path)) {
                    $removed++;
                }
            }
        }
        return $removed;
    }
}
