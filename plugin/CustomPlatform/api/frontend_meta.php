<?php
declare(strict_types=1);

/**
 * Read-Only JSON Metadata Endpoint for the Netflix "More Info" Modal.
 *
 * Security Guardrails:
 * - Strictly GET, rate-limited (180 req/60s), parameterized sqlDAL queries only
 * - Strips HTML tags, excludes hidden takedown videos for non-admins
 * - NEVER returns videoUrl unless $canPlayNow === true; emits short-lived HMAC-signed stream.php URLs only
 */

require_once dirname(__DIR__, 3) . '/videos/configuration.php';
require_once dirname(__DIR__) . '/config/plans.php';
require_once dirname(__DIR__) . '/Objects/VideoMeta.php';
require_once dirname(__DIR__) . '/CustomPlatform.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

if (function_exists('enforceRateLimit')) {
    enforceRateLimit('custom_platform_meta', 180, 60);
}

function cp_frontend_meta_send_json(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    $encoded = json_encode(
        $payload,
        JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES
    );
    // Safe JSON API response: Content-Type is application/json with X-Content-Type-Options: nosniff and JSON_HEX_* escaping.
    // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
    echo $encoded === false ? '{"ok":false,"error":"Encoding error"}' : $encoded;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    cp_frontend_meta_send_json(['ok' => false, 'error' => 'Method not allowed'], 405);
    exit;
}

$videoId = filter_input(INPUT_GET, 'videos_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!is_int($videoId) || $videoId <= 0) {
    cp_frontend_meta_send_json(['ok' => false, 'error' => 'Invalid videos_id parameter'], 400);
    exit;
}

try {
    CustomPlatformVideoMeta::ensureTables();

    $isLoggedIn = class_exists('User') && User::isLogged();
    $isAdmin = $isLoggedIn && User::isAdmin();
    $userId = $isLoggedIn ? (int) User::getId() : 0;

    $sysRoot = rtrim((string) ($global['systemRootPath'] ?? dirname(__DIR__, 3) . '/'), '/\\') . DIRECTORY_SEPARATOR;
    $videosDir = $sysRoot . 'videos';
    $rootUrl = rtrim((string) ($global['webSiteRootURL'] ?? '/'), '/') . '/';

    $cpPlugin = new CustomPlatform();

    $sql = "SELECT v.id, v.title, v.clean_title, v.description, v.duration, v.duration_in_seconds, "
        . "v.created, v.categories_id, v.filename, c.name AS category_name, "
        . "m.translator_name, m.is_sample, m.is_featured_hero, m.top10_rank, "
        . "m.intro_start_sec, m.intro_end_sec, m.access_tier, m.is_hidden_takedown "
        . "FROM videos v "
        . "LEFT JOIN categories c ON c.id = v.categories_id "
        . "LEFT JOIN custom_platform_video_meta m ON m.videos_id = v.id "
        . "WHERE v.id = ? AND v.status = 'a' LIMIT 1";

    $res = sqlDAL::readSql($sql, 'i', [$videoId], true);
    $row = $res ? sqlDAL::fetchAssoc($res) : null;
    if ($res) {
        sqlDAL::close($res);
    }

    if (!is_array($row) || (!$isAdmin && !empty($row['is_hidden_takedown']))) {
        cp_frontend_meta_send_json(['ok' => false, 'error' => 'Video not found'], 404);
        exit;
    }

    $title = trim(strip_tags((string) ($row['title'] ?? '')));
    $description = trim(strip_tags((string) ($row['description'] ?? '')));
    $translator = trim((string) ($row['translator_name'] ?? ''));
    if ($translator === '') {
        $translator = CustomPlatform::extractTranslatorFromVideo([
            'title' => $title,
            'description' => $description,
        ]) ?? '';
    }

    $categoryId = (int) ($row['categories_id'] ?? 0);
    $categoryName = trim(strip_tags((string) ($row['category_name'] ?? 'Cinema')));
    $created = (string) ($row['created'] ?? '');
    $year = preg_match('/^(\d{4})/', $created, $ym) ? (int) $ym[1] : (int) date('Y');
    $duration = trim((string) ($row['duration'] ?? ''));
    $cleanTitle = trim((string) ($row['clean_title'] ?? ''));
    $fn = CustomPlatformVideoMeta::sanitizeMediaKey((string) ($row['filename'] ?? ''));

    $deviceId = CustomPlatformVideoMeta::resolveDeviceId(true);
    $accessTier = CustomPlatformVideoMeta::normalizeAccessTier($row['access_tier'] ?? null);
    $canPlayNow = $cpPlugin->userCanWatchVideo($userId, $videoId) !== -1;

    $backdrop = ($fn !== '' && CustomPlatformVideoMeta::safeMediaFileExists($videosDir, $fn, "{$fn}.jpg"))
        ? ($rootUrl . "videos/{$fn}/{$fn}.jpg")
        : '';
    $poster = ($fn !== '' && CustomPlatformVideoMeta::safeMediaFileExists($videosDir, $fn, "{$fn}_portrait.jpg"))
        ? ($rootUrl . "videos/{$fn}/{$fn}_portrait.jpg")
        : $backdrop;
    $entryPlaylist = $fn !== '' ? CustomPlatformVideoMeta::resolveVideoEntryPlaylist($videosDir, $fn) : '';
    $signDev = ($accessTier === CustomPlatformVideoMeta::ACCESS_PREMIUM && $userId > 0) ? $deviceId : '';
    $streamUrl = ($canPlayNow && $entryPlaylist !== '')
        ? CustomPlatformVideoMeta::buildSignedStreamUrl($rootUrl, $videoId, $userId, $entryPlaylist, 7200, $signDev)
        : '';

    // Related titles from same category (strictly excludes hidden takedowns & never leaks videoUrl to unauthorized callers)
    $related = [];
    if ($categoryId > 0) {
        $relRes = sqlDAL::readSql(
            "SELECT v.id, v.title, v.clean_title, v.description, v.duration, v.created, v.filename, m.translator_name "
            . "FROM videos v LEFT JOIN custom_platform_video_meta m ON m.videos_id = v.id "
            . "WHERE v.categories_id = ? AND v.id <> ? AND v.status = 'a' AND COALESCE(m.is_hidden_takedown, 0) = 0 "
            . "ORDER BY v.created DESC LIMIT 6",
            'ii',
            [$categoryId, $videoId],
            true
        );
        if ($relRes) {
            while ($r = sqlDAL::fetchAssoc($relRes)) {
                $rId = (int) $r['id'];
                $rTitle = trim(strip_tags((string) ($r['title'] ?? '')));
                $rDesc = trim(strip_tags((string) ($r['description'] ?? '')));
                $rTrans = trim((string) ($r['translator_name'] ?? ''));
                if ($rTrans === '') {
                    $rTrans = CustomPlatform::extractTranslatorFromVideo(['title' => $rTitle, 'description' => $rDesc]) ?? '';
                }
                $rFn = CustomPlatformVideoMeta::sanitizeMediaKey((string) ($r['filename'] ?? ''));
                $rCanPlay = $cpPlugin->userCanWatchVideo($userId, $rId) !== -1;
                $rBackdrop = ($rFn !== '' && CustomPlatformVideoMeta::safeMediaFileExists($videosDir, $rFn, "{$rFn}.jpg"))
                    ? ($rootUrl . "videos/{$rFn}/{$rFn}.jpg")
                    : '';
                $rEntry = $rFn !== '' ? CustomPlatformVideoMeta::resolveVideoEntryPlaylist($videosDir, $rFn) : '';
                $rStream = ($rCanPlay && $rEntry !== '')
                    ? CustomPlatformVideoMeta::buildSignedStreamUrl($rootUrl, $rId, $userId, $rEntry)
                    : '';
                $rYear = preg_match('/^(\d{4})/', (string) ($r['created'] ?? ''), $rym) ? (int) $rym[1] : $year;
                $related[] = [
                    'id' => (string) $rId,
                    'videos_id' => $rId,
                    'title' => $rTitle,
                    'year' => $rYear,
                    'duration' => trim((string) ($r['duration'] ?? '')),
                    'translator' => $rTrans,
                    'canPlayNow' => $rCanPlay,
                    'backdrop' => $rBackdrop,
                    'videoUrl' => $rStream,
                    'watchUrl' => $rootUrl . 'video/' . $rId . '/' . rawurlencode((string) ($r['clean_title'] ?? '')),
                ];
            }
            sqlDAL::close($relRes);
        }
    }

    // Playlist episodes if this video belongs to a Series playlist
    $seasons = [];
    $plRes = sqlDAL::readSql(
        "SELECT pl.id, pl.name FROM playlists_has_videos phv "
        . "INNER JOIN playlists pl ON pl.id = phv.playlists_id "
        . "WHERE phv.videos_id = ? AND pl.status = 'public' LIMIT 1",
        'i',
        [$videoId],
        true
    );
    $plRow = $plRes ? sqlDAL::fetchAssoc($plRes) : null;
    if ($plRes) {
        sqlDAL::close($plRes);
    }
    if (is_array($plRow) && !empty($plRow['id'])) {
        $playlistId = (int) $plRow['id'];
        $epRes = sqlDAL::readSql(
            "SELECT v.id, v.title, v.clean_title, v.description, v.duration, v.filename "
            . "FROM playlists_has_videos phv "
            . "INNER JOIN videos v ON v.id = phv.videos_id "
            . "LEFT JOIN custom_platform_video_meta m ON m.videos_id = v.id "
            . "WHERE phv.playlists_id = ? AND v.status = 'a' AND COALESCE(m.is_hidden_takedown, 0) = 0 "
            . "ORDER BY phv.`order` ASC, v.id ASC LIMIT 30",
            'i',
            [$playlistId],
            true
        );
        $episodes = [];
        $num = 1;
        if ($epRes) {
            while ($ep = sqlDAL::fetchAssoc($epRes)) {
                $epId = (int) $ep['id'];
                $epFn = CustomPlatformVideoMeta::sanitizeMediaKey((string) ($ep['filename'] ?? ''));
                $epCanPlay = $cpPlugin->userCanWatchVideo($userId, $epId) !== -1;
                $epEntry = $epFn !== '' ? CustomPlatformVideoMeta::resolveVideoEntryPlaylist($videosDir, $epFn) : '';
                $epStream = ($epCanPlay && $epEntry !== '')
                    ? CustomPlatformVideoMeta::buildSignedStreamUrl($rootUrl, $epId, $userId, $epEntry)
                    : '';
                $epThumb = ($epFn !== '' && CustomPlatformVideoMeta::safeMediaFileExists($videosDir, $epFn, "{$epFn}.jpg"))
                    ? ($rootUrl . "videos/{$epFn}/{$epFn}.jpg")
                    : '';
                $episodes[] = [
                    'id' => $epId,
                    'number' => $num++,
                    'title' => trim(strip_tags((string) ($ep['title'] ?? ''))),
                    'duration' => trim((string) ($ep['duration'] ?? '')),
                    'synopsis' => mb_substr(trim(strip_tags((string) ($ep['description'] ?? ''))), 0, 180),
                    'canPlayNow' => $epCanPlay,
                    'backdrop' => $epThumb,
                    'videoUrl' => $epStream,
                    'watchUrl' => $rootUrl . 'video/' . $epId . '/' . rawurlencode((string) ($ep['clean_title'] ?? '')),
                ];
            }
            sqlDAL::close($epRes);
        }
        if (!empty($episodes)) {
            $seasons[] = [
                'season' => 1,
                'episodes' => $episodes,
            ];
        }
    }

    cp_frontend_meta_send_json([
        'ok' => true,
        'video' => [
            'id' => (string) ((int) $row['id']),
            'videos_id' => (int) $row['id'],
            'title' => $title,
            'year' => $year,
            'duration' => $duration,
            'synopsis' => $description,
            'translator' => $translator,
            'introStart' => (int) ($row['intro_start_sec'] ?? 0),
            'introEnd' => (int) ($row['intro_end_sec'] ?? 0),
            'accessTier' => $accessTier,
            'canPlayNow' => $canPlayNow,
            'isSample' => !empty($row['is_sample']),
            'top10Rank' => isset($row['top10_rank']) && $row['top10_rank'] !== null ? (int) $row['top10_rank'] : null,
            'genres' => array_values(array_filter([$categoryName, $translator !== '' ? 'Agasobanuye' : ''])),
            'cast' => [],
            'backdrop' => $backdrop,
            'poster' => $poster,
            'videoUrl' => $streamUrl,
            'watchUrl' => $rootUrl . 'video/' . (int) $row['id'] . '/' . rawurlencode($cleanTitle),
            'seasons' => $seasons,
            'related' => $related,
        ],
    ], 200);
} catch (Throwable $e) {
    _error_log('CustomPlatform frontend_meta error: ' . $e->getMessage(), AVideoLog::$ERROR);
    cp_frontend_meta_send_json(['ok' => false, 'error' => 'Unable to load metadata'], 500);
}
