<?php
declare(strict_types=1);

/**
 * Shared DB, media path, HLS signing, simultaneous-device enforcement,
 * offline-key vault, and encoding-queue helper for CustomPlatform.
 *
 * Strictly uses parameterized sqlDAL prepared statements (zero raw SQL interpolation).
 */
class CustomPlatformVideoMeta
{
    public const ACCESS_FREE = 'free';
    public const ACCESS_PREMIUM = 'premium';
    public const ACCESS_SUBSCRIBER = 'premium'; // Legacy alias normalized to 'premium'
    public const MAX_STREAM_TTL_SEC = 7200;     // 2 hours max
    public const DEVICE_STALE_SECONDS = 120;    // 2 minutes inactivity releases slot

    private static bool $tablesEnsured = false;

    public static function normalizeAccessTier(?string $raw): string
    {
        $val = strtolower(trim((string) $raw));
        return $val === self::ACCESS_FREE ? self::ACCESS_FREE : self::ACCESS_PREMIUM;
    }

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
                `access_tier` VARCHAR(20) NOT NULL DEFAULT 'premium',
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
                `plan_code` VARCHAR(32) DEFAULT NULL,
                `max_devices` INT(11) NOT NULL DEFAULT 1,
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
            "CREATE TABLE IF NOT EXISTS `custom_platform_orders` (
                `tx_ref` VARCHAR(128) NOT NULL,
                `users_id` INT(11) NOT NULL,
                `plan_code` VARCHAR(32) NOT NULL,
                `expected_amount` INT(11) NOT NULL,
                `currency` VARCHAR(8) NOT NULL DEFAULT 'RWF',
                `provider` VARCHAR(32) NOT NULL DEFAULT 'mulla',
                `provider_tx_id` VARCHAR(128) DEFAULT NULL,
                `provider_reference` VARCHAR(128) DEFAULT NULL,
                `checkout_id` VARCHAR(128) DEFAULT NULL,
                `idempotency_key` VARCHAR(64) DEFAULT NULL,
                `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
                `expires_at` DATETIME DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `paid_at` DATETIME DEFAULT NULL,
                PRIMARY KEY (`tx_ref`),
                KEY `idx_cp_orders_user` (`users_id`, `created_at`),
                KEY `idx_cp_orders_status` (`status`),
                KEY `idx_cp_orders_provider_tx` (`provider_tx_id`),
                KEY `idx_cp_orders_provider_ref` (`provider_reference`)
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
            "CREATE TABLE IF NOT EXISTS `custom_platform_active_streams` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `users_id` INT(11) NOT NULL,
                `device_id` VARCHAR(64) NOT NULL,
                `device_label` VARCHAR(80) NOT NULL DEFAULT 'Web Browser',
                `videos_id` INT(11) NOT NULL DEFAULT 0,
                `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `last_seen` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_cp_stream_user_device` (`users_id`, `device_id`),
                KEY `idx_cp_stream_user_seen` (`users_id`, `last_seen`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        sqlDAL::writeSql(
            "CREATE TABLE IF NOT EXISTS `custom_platform_offline_keys` (
                `users_id` INT(11) NOT NULL,
                `videos_id` INT(11) NOT NULL,
                `key_b64` VARCHAR(64) NOT NULL,
                `expires_at` DATETIME NOT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`users_id`, `videos_id`),
                KEY `idx_cp_offline_exp` (`expires_at`)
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
        self::ensureColumnExists('custom_platform_user_subscriptions', 'status');
        self::ensureColumnExists('custom_platform_user_subscriptions', 'plan_code');
        self::ensureColumnExists('custom_platform_user_subscriptions', 'max_devices');
        self::ensureColumnExists('custom_platform_webhook_events', 'provider');
        self::ensureColumnExists('custom_platform_orders', 'provider_reference');
        self::ensureColumnExists('custom_platform_orders', 'checkout_id');
        self::ensureColumnExists('custom_platform_orders', 'idempotency_key');
        self::ensureColumnExists('custom_platform_orders', 'expires_at');
        self::ensureColumnExists('custom_platform_orders', 'fee_amount');
        self::ensureColumnExists('custom_platform_orders', 'additional_fee');
        self::ensureColumnExists('custom_platform_orders', 'net_amount');
        self::ensureIndexExists('custom_platform_video_meta', 'idx_cp_meta_takedown_hero_rank');
        self::ensureIndexExists('custom_platform_user_subscriptions', 'idx_cp_sub_status_expires');
        self::ensureIndexExists('videos', 'idx_videos_status_created');
        self::ensureIndexExists('videos_statistics', 'idx_vs_users_modified');

        self::$tablesEnsured = true;
    }

    private static function ensureColumnExists(string $table, string $column): void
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
        if ((int) ($row['cnt'] ?? 0) > 0) {
            return;
        }
        if ($table === 'custom_platform_user_subscriptions' && $column === 'status') {
            sqlDAL::writeSql("ALTER TABLE `custom_platform_user_subscriptions` ADD COLUMN `status` VARCHAR(20) NOT NULL DEFAULT 'active' AFTER `users_id`");
        } elseif ($table === 'custom_platform_user_subscriptions' && $column === 'plan_code') {
            sqlDAL::writeSql("ALTER TABLE `custom_platform_user_subscriptions` ADD COLUMN `plan_code` VARCHAR(32) DEFAULT NULL AFTER `users_id`");
        } elseif ($table === 'custom_platform_user_subscriptions' && $column === 'max_devices') {
            sqlDAL::writeSql("ALTER TABLE `custom_platform_user_subscriptions` ADD COLUMN `max_devices` INT(11) NOT NULL DEFAULT 1 AFTER `plan_code`");
        } elseif ($table === 'custom_platform_webhook_events' && $column === 'provider') {
            sqlDAL::writeSql("ALTER TABLE `custom_platform_webhook_events` ADD COLUMN `provider` VARCHAR(64) NOT NULL DEFAULT 'webhook' AFTER `event_id`");
        } elseif ($table === 'custom_platform_orders' && $column === 'provider_reference') {
            sqlDAL::writeSql("ALTER TABLE `custom_platform_orders` ADD COLUMN `provider_reference` VARCHAR(128) DEFAULT NULL AFTER `provider_tx_id`");
        } elseif ($table === 'custom_platform_orders' && $column === 'checkout_id') {
            sqlDAL::writeSql("ALTER TABLE `custom_platform_orders` ADD COLUMN `checkout_id` VARCHAR(128) DEFAULT NULL AFTER `provider_reference`");
        } elseif ($table === 'custom_platform_orders' && $column === 'idempotency_key') {
            sqlDAL::writeSql("ALTER TABLE `custom_platform_orders` ADD COLUMN `idempotency_key` VARCHAR(64) DEFAULT NULL AFTER `checkout_id`");
        } elseif ($table === 'custom_platform_orders' && $column === 'expires_at') {
            sqlDAL::writeSql("ALTER TABLE `custom_platform_orders` ADD COLUMN `expires_at` DATETIME DEFAULT NULL AFTER `status`");
        } elseif ($table === 'custom_platform_orders' && $column === 'fee_amount') {
            sqlDAL::writeSql("ALTER TABLE `custom_platform_orders` ADD COLUMN `fee_amount` DECIMAL(12,2) DEFAULT NULL AFTER `expected_amount`");
        } elseif ($table === 'custom_platform_orders' && $column === 'additional_fee') {
            sqlDAL::writeSql("ALTER TABLE `custom_platform_orders` ADD COLUMN `additional_fee` DECIMAL(12,2) DEFAULT NULL AFTER `fee_amount`");
        } elseif ($table === 'custom_platform_orders' && $column === 'net_amount') {
            sqlDAL::writeSql("ALTER TABLE `custom_platform_orders` ADD COLUMN `net_amount` DECIMAL(12,2) DEFAULT NULL AFTER `additional_fee`");
        }
    }

    private static function ensureIndexExists(string $table, string $indexName): void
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
        if (!is_array($row)) {
            return null;
        }
        $row['access_tier'] = self::normalizeAccessTier($row['access_tier'] ?? null);
        return $row;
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

        $accessTier = array_key_exists('access_tier', $fields)
            ? self::normalizeAccessTier((string) $fields['access_tier'])
            : self::normalizeAccessTier($existing['access_tier'] ?? self::ACCESS_PREMIUM);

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

    public static function sanitizeMediaKey(string $raw): string
    {
        $clean = basename(trim($raw));
        if ($clean === '' || !preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $clean)) {
            return '';
        }
        return $clean;
    }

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

    public static function safeMediaFileExists(string $videosDir, string $mediaKey, string $relativeFile): bool
    {
        return self::resolveSafeMediaPath($videosDir, $mediaKey, $relativeFile) !== '';
    }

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
     * Resolves a validated device UUID from header, query/POST param, or HttpOnly cookie
     * (generating and setting an HttpOnly cookie on web requests when absent).
     */
    public static function resolveDeviceId(bool $createCookie = true): string
    {
        $candidates = [
            $_SERVER['HTTP_X_QM_DEVICE_ID'] ?? '',
            $_GET['d'] ?? '',
            $_POST['device_id'] ?? '',
            $_COOKIE['qm_device_id'] ?? '',
        ];
        foreach ($candidates as $cand) {
            if (is_string($cand)) {
                $clean = trim($cand);
                if (preg_match('/^[a-zA-Z0-9_-]{16,64}$/', $clean)) {
                    return $clean;
                }
            }
        }
        $generated = bin2hex(random_bytes(16));
        if ($createCookie && PHP_SAPI !== 'cli' && !headers_sent()) {
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
            setcookie('qm_device_id', $generated, [
                'expires' => time() + 365 * 86400,
                'path' => '/',
                'secure' => $isHttps,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            $_COOKIE['qm_device_id'] = $generated;
        }
        return $generated;
    }

    public static function parseDeviceLabel(?string $userAgent = null): string
    {
        $ua = (string) ($userAgent ?? ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $browser = 'Browser';
        if (stripos($ua, 'Edg/') !== false) {
            $browser = 'Edge';
        } elseif (stripos($ua, 'Firefox/') !== false) {
            $browser = 'Firefox';
        } elseif (stripos($ua, 'Chrome/') !== false || stripos($ua, 'CriOS/') !== false) {
            $browser = 'Chrome';
        } elseif (stripos($ua, 'Safari/') !== false) {
            $browser = 'Safari';
        } elseif (stripos($ua, 'AndroidTV') !== false || stripos($ua, 'SMART-TV') !== false) {
            $browser = 'Smart TV';
        }

        $os = 'Device';
        if (stripos($ua, 'iPhone') !== false) {
            $os = 'iPhone';
        } elseif (stripos($ua, 'iPad') !== false) {
            $os = 'iPad';
        } elseif (stripos($ua, 'Android') !== false) {
            $os = 'Android';
        } elseif (stripos($ua, 'Windows') !== false) {
            $os = 'Windows';
        } elseif (stripos($ua, 'Macintosh') !== false || stripos($ua, 'Mac OS') !== false) {
            $os = 'macOS';
        } elseif (stripos($ua, 'Linux') !== false) {
            $os = 'Linux';
        }
        return substr($browser . ' on ' . $os, 0, 80);
    }

    /**
     * Computes User-Agent binding hash so shared links fail on external apps (e.g. VLC)
     * while surviving seamless mobile Wi-Fi <-> 4G IP handoffs without breaking playback.
     */
    public static function getClientBindingHash(): string
    {
        $key = self::deriveStreamSigningKey();
        if ($key === '') {
            return '';
        }
        $ua = strtolower(trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')));
        return substr(hash_hmac('sha256', 'ua|' . $ua, $key), 0, 16);
    }

    /**
     * Signs a short-lived HLS stream token (max TTL 2 hours) bound to video, user, device, and UA hash.
     *
     * @return array{exp:int,u:int,d:string,sig:string}
     */
    public static function mintStreamToken(int $videoId, int $userId, string $relPath, int $ttlSec = 7200, string $deviceId = ''): array
    {
        $key = self::deriveStreamSigningKey();
        $safeRel = self::sanitizeRelativeMediaPath($relPath);
        $safeDev = preg_match('/^[a-zA-Z0-9_-]{16,64}$/', $deviceId) ? $deviceId : '';
        if ($key === '' || $videoId <= 0 || $safeRel === '') {
            return ['exp' => 0, 'u' => 0, 'd' => '', 'sig' => ''];
        }
        $ttl = max(60, min(self::MAX_STREAM_TTL_SEC, $ttlSec));
        $exp = time() + $ttl;
        $bind = self::getClientBindingHash();
        $payload = "{$videoId}|{$userId}|{$safeDev}|{$safeRel}|{$exp}|{$bind}";
        $sig = hash_hmac('sha256', $payload, $key);
        return ['exp' => $exp, 'u' => $userId, 'd' => $safeDev, 'sig' => $sig];
    }

    public static function verifyStreamToken(int $videoId, int $userId, string $relPath, int $exp, string $sig, string $deviceId = ''): bool
    {
        $key = self::deriveStreamSigningKey();
        $safeRel = self::sanitizeRelativeMediaPath($relPath);
        $safeDev = preg_match('/^[a-zA-Z0-9_-]{16,64}$/', $deviceId) ? $deviceId : '';
        if ($key === '' || $videoId <= 0 || $safeRel === '' || $exp <= 0 || !preg_match('/^[a-f0-9]{64}$/', $sig)) {
            return false;
        }
        $now = time();
        if ($exp < $now || $exp > ($now + self::MAX_STREAM_TTL_SEC + 60)) {
            return false;
        }
        $bind = self::getClientBindingHash();
        $expected = hash_hmac('sha256', "{$videoId}|{$userId}|{$safeDev}|{$safeRel}|{$exp}|{$bind}", $key);
        return hash_equals($expected, $sig);
    }

    public static function buildSignedStreamUrl(
        string $rootUrl,
        int $videoId,
        int $userId,
        string $relPath,
        int $ttlSec = 7200,
        string $deviceId = ''
    ): string {
        $tok = self::mintStreamToken($videoId, $userId, $relPath, $ttlSec, $deviceId);
        if ($tok['sig'] === '') {
            return '';
        }
        $base = rtrim($rootUrl, '/') . '/plugin/CustomPlatform/stream.php';
        $url = $base
            . '?v=' . $videoId
            . '&f=' . rawurlencode($relPath)
            . '&u=' . $userId
            . '&exp=' . $tok['exp']
            . '&sig=' . $tok['sig'];
        if ($tok['d'] !== '') {
            $url .= '&d=' . rawurlencode($tok['d']);
        }
        return $url;
    }

    public static function getUserSubscription(int $userId): ?array
    {
        if ($userId <= 0 || !class_exists('sqlDAL')) {
            return null;
        }
        self::ensureTables();
        $res = sqlDAL::readSql(
            'SELECT users_id, plan_code, max_devices, status, expires_at, notes FROM custom_platform_user_subscriptions WHERE users_id = ? LIMIT 1',
            'i',
            [$userId],
            true
        );
        $row = $res ? sqlDAL::fetchAssoc($res) : null;
        if ($res) {
            sqlDAL::close($res);
        }
        return is_array($row) ? $row : null;
    }

    public static function isSubscriptionActive(int $userId): bool
    {
        if ($userId <= 0 || !class_exists('sqlDAL')) {
            return false;
        }
        $sub = self::getUserSubscription($userId);
        if (!is_array($sub)) {
            return false;
        }
        if (strtolower((string) ($sub['status'] ?? '')) !== 'active') {
            return false;
        }
        if (empty($sub['expires_at'])) {
            return false;
        }
        $ts = strtotime((string) $sub['expires_at']);
        return $ts !== false && $ts >= time();
    }

    public static function isSubscriptionExpired(int $userId): bool
    {
        if ($userId <= 0 || !class_exists('sqlDAL')) {
            return false;
        }
        $sub = self::getUserSubscription($userId);
        if (!is_array($sub)) {
            return false;
        }
        if (strtolower((string) ($sub['status'] ?? 'active')) === 'revoked') {
            return true;
        }
        if (empty($sub['expires_at'])) {
            return false;
        }
        $ts = strtotime((string) $sub['expires_at']);
        return $ts !== false && $ts < time();
    }

    public static function getMaxDevicesForUser(int $userId): int
    {
        $sub = self::getUserSubscription($userId);
        if (is_array($sub) && !empty($sub['max_devices'])) {
            return max(1, min(10, (int) $sub['max_devices']));
        }
        if (is_array($sub) && !empty($sub['plan_code']) && class_exists('CustomPlatformPlans')) {
            $plan = CustomPlatformPlans::get((string) $sub['plan_code']);
            if (is_array($plan)) {
                return (int) $plan['max_devices'];
            }
        }
        return 1;
    }

    /**
     * Simultaneous-device enforcement (stale threshold = 120s).
     *
     * @return array{allowed:bool,max_devices:int,active_count:int,devices:array}
     */
    public static function claimOrRefreshDeviceSlot(
        int $userId,
        string $deviceId,
        string $deviceLabel,
        int $videoId,
        int $maxDevices
    ): array {
        self::ensureTables();
        $staleSec = self::DEVICE_STALE_SECONDS;
        $limit = max(1, $maxDevices);

        // Prune stale inactive slots (> 2 minutes since last heartbeat/segment)
        sqlDAL::writeSql(
            'DELETE FROM custom_platform_active_streams WHERE users_id = ? AND last_seen < DATE_SUB(NOW(), INTERVAL ? SECOND)',
            'ii',
            [$userId, $staleSec]
        );

        $active = self::listActiveDevices($userId);
        $alreadyRegistered = false;
        foreach ($active as $row) {
            if (($row['device_id'] ?? '') === $deviceId) {
                $alreadyRegistered = true;
                break;
            }
        }

        if ($alreadyRegistered) {
            sqlDAL::writeSql(
                'UPDATE custom_platform_active_streams SET videos_id = ?, device_label = ?, last_seen = NOW() WHERE users_id = ? AND device_id = ?',
                'isis',
                [$videoId, substr($deviceLabel, 0, 80), $userId, $deviceId]
            );
            return [
                'allowed' => true,
                'max_devices' => $limit,
                'active_count' => count($active),
                'devices' => self::listActiveDevices($userId),
            ];
        }

        if (count($active) >= $limit) {
            return [
                'allowed' => false,
                'max_devices' => $limit,
                'active_count' => count($active),
                'devices' => $active,
            ];
        }

        sqlDAL::writeSql(
            'INSERT INTO custom_platform_active_streams (users_id, device_id, device_label, videos_id, started_at, last_seen) '
            . 'VALUES (?, ?, ?, ?, NOW(), NOW()) '
            . 'ON DUPLICATE KEY UPDATE videos_id = VALUES(videos_id), device_label = VALUES(device_label), last_seen = NOW()',
            'issi',
            [$userId, $deviceId, substr($deviceLabel, 0, 80), $videoId]
        );

        $updated = self::listActiveDevices($userId);
        return [
            'allowed' => true,
            'max_devices' => $limit,
            'active_count' => count($updated),
            'devices' => $updated,
        ];
    }

    public static function listActiveDevices(int $userId): array
    {
        if ($userId <= 0 || !class_exists('sqlDAL')) {
            return [];
        }
        self::ensureTables();
        $staleSec = self::DEVICE_STALE_SECONDS;
        $res = sqlDAL::readSql(
            'SELECT device_id, device_label, videos_id, started_at, last_seen '
            . 'FROM custom_platform_active_streams '
            . 'WHERE users_id = ? AND last_seen >= DATE_SUB(NOW(), INTERVAL ? SECOND) '
            . 'ORDER BY last_seen DESC',
            'ii',
            [$userId, $staleSec],
            true
        );
        $rows = [];
        if ($res) {
            while ($r = sqlDAL::fetchAssoc($res)) {
                $rows[] = [
                    'device_id' => (string) ($r['device_id'] ?? ''),
                    'device_label' => trim(strip_tags((string) ($r['device_label'] ?? 'Device'))),
                    'videos_id' => (int) ($r['videos_id'] ?? 0),
                    'started_at' => (string) ($r['started_at'] ?? ''),
                    'last_seen' => (string) ($r['last_seen'] ?? ''),
                ];
            }
            sqlDAL::close($res);
        }
        return $rows;
    }

    public static function disconnectDevice(int $userId, string $deviceId): bool
    {
        if ($userId <= 0 || !preg_match('/^[a-zA-Z0-9_-]{16,64}$/', $deviceId) || !class_exists('sqlDAL')) {
            return false;
        }
        self::ensureTables();
        return (bool) sqlDAL::writeSql(
            'DELETE FROM custom_platform_active_streams WHERE users_id = ? AND device_id = ?',
            'is',
            [$userId, $deviceId]
        );
    }

    public static function clearAllUserStreams(int $userId): void
    {
        if ($userId <= 0 || !class_exists('sqlDAL')) {
            return;
        }
        self::ensureTables();
        sqlDAL::writeSql('DELETE FROM custom_platform_active_streams WHERE users_id = ?', 'i', [$userId]);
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
                sqlDAL::writeSql('DELETE FROM custom_platform_offline_keys WHERE videos_id = ?', 'i', [$vid]);
                sqlDAL::writeSql('DELETE FROM custom_platform_video_meta WHERE videos_id = ? AND is_sample = 1', 'i', [$vid]);
                sqlDAL::writeSql('DELETE FROM videos WHERE id = ?', 'i', [$vid]);
                $deletedVideos++;
            }

            if ($videosRootReal !== false && $filename !== '' && preg_match('/^qm_sample_[a-z0-9_]+$/', $filename)) {
                $deletedFiles += self::safeDeleteMediaDirectory($videosRootDir, $filename);
            }
        }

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

    /**
     * Safely deletes a single video media directory and all nested HLS subdirectories
     * (e.g. 720p/, 480p/) strictly inside $videosRootDir without following symlinks.
     */
    public static function safeDeleteMediaDirectory(string $videosRootDir, string $mediaKey): int
    {
        $safeKey = self::sanitizeMediaKey($mediaKey);
        if ($safeKey === '' || strlen($safeKey) < 3) {
            return 0;
        }
        $videosReal = realpath($videosRootDir);
        if ($videosReal === false || !is_dir($videosReal)) {
            return 0;
        }
        $candidate = $videosReal . DIRECTORY_SEPARATOR . $safeKey;
        if (is_link($candidate)) {
            // Unlink a top-level symlink itself without recursing into its target
            // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
            return @unlink($candidate) ? 1 : 0;
        }
        $dirPath = realpath($candidate);
        $prefix = rtrim($videosReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if ($dirPath === false || !str_starts_with($dirPath, $prefix) || !is_dir($dirPath)) {
            return 0;
        }

        $removed = 0;
        $dirIter = new RecursiveDirectoryIterator($dirPath, FilesystemIterator::SKIP_DOTS);
        $iter = new RecursiveIteratorIterator($dirIter, RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iter as $item) {
            $path = $item->getPathname();
            if (is_link($path)) {
                // Never follow symlinks outside $videosReal; unlink the symlink itself
                // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
                if (@unlink($path)) {
                    $removed++;
                }
                continue;
            }
            $realItem = realpath($path);
            if ($realItem === false || !str_starts_with($realItem, $dirPath . DIRECTORY_SEPARATOR)) {
                continue;
            }
            if ($item->isDir()) {
                // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
                @rmdir($realItem);
            } else {
                // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
                if (@unlink($realItem)) {
                    $removed++;
                }
            }
        }
        // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
        @rmdir($dirPath);
        return $removed;
    }
}
