<?php
declare(strict_types=1);

/**
 * Shared DB helper for CustomPlatform video metadata, user subscription expiries,
 * and safe 1-click sample catalog cleanup.
 *
 * Strictly uses parameterized sqlDAL prepared statements (zero raw SQL interpolation).
 */
class CustomPlatformVideoMeta
{
    public const ACCESS_FREE = 'free';
    public const ACCESS_SUBSCRIBER = 'subscriber';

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
                KEY `idx_cp_meta_takedown` (`is_hidden_takedown`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        sqlDAL::writeSql(
            "CREATE TABLE IF NOT EXISTS `custom_platform_user_subscriptions` (
                `users_id` INT(11) NOT NULL,
                `expires_at` DATETIME DEFAULT NULL,
                `notes` VARCHAR(255) DEFAULT NULL,
                `updated_by` INT(11) DEFAULT NULL,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`users_id`),
                KEY `idx_cp_sub_expires` (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        sqlDAL::writeSql(
            "CREATE TABLE IF NOT EXISTS `custom_platform_webhook_events` (
                `event_id` VARCHAR(128) NOT NULL,
                `event_type` VARCHAR(64) NOT NULL,
                `processed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`event_id`),
                KEY `idx_cp_webhook_processed` (`processed_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        self::$tablesEnsured = true;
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
     * Checks whether a media file exists strictly inside $videosDir/<safeKey>/<safeFile>
     * using basename() + regex allowlist + realpath() containment.
     */
    public static function safeMediaFileExists(string $videosDir, string $mediaKey, string $relativeFile): bool
    {
        $safeKey = self::sanitizeMediaKey($mediaKey);
        $safeFile = basename(trim($relativeFile));
        if ($safeKey === '' || $safeFile === '' || !preg_match('/^[a-zA-Z0-9_.-]{1,120}$/', $safeFile)) {
            return false;
        }
        $rootReal = realpath($videosDir);
        if ($rootReal === false) {
            return false;
        }
        $candidate = realpath($rootReal . DIRECTORY_SEPARATOR . $safeKey . DIRECTORY_SEPARATOR . $safeFile);
        return $candidate !== false
            && str_starts_with($candidate, $rootReal . DIRECTORY_SEPARATOR)
            && is_file($candidate);
    }

    public static function isSubscriptionExpired(int $userId): bool
    {
        if ($userId <= 0 || !class_exists('sqlDAL')) {
            return false;
        }
        self::ensureTables();
        $res = sqlDAL::readSql(
            'SELECT expires_at FROM custom_platform_user_subscriptions WHERE users_id = ? LIMIT 1',
            'i',
            [$userId],
            true
        );
        $row = $res ? sqlDAL::fetchAssoc($res) : null;
        if ($res) {
            sqlDAL::close($res);
        }
        if (!is_array($row) || empty($row['expires_at'])) {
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
