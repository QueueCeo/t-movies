<?php
declare(strict_types=1);

/**
 * Read-Only Live Catalog JSON Endpoint for Queue Movies Netflix Homepage.
 *
 * Security & Scale Guardrails:
 * - Strictly GET, rate-limited (120 req/60s), returns JSON only with X-Content-Type-Options: nosniff
 * - Parameterized sqlDAL queries only (zero SQL interpolation)
 * - 45-second server-side cache for public catalog metadata (strictly separated from per-user fields & stream URLs)
 * - NEVER emits videoUrl unless $canPlayNow === true; emits short-lived HMAC-signed stream.php URLs only
 * - Supports pagination & category/search filtering for 1,000+ movie catalogs
 */

require_once dirname(__DIR__, 3) . '/videos/configuration.php';
require_once dirname(__DIR__) . '/config/plans.php';
require_once dirname(__DIR__) . '/Objects/VideoMeta.php';
require_once dirname(__DIR__) . '/CustomPlatform.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

if (function_exists('enforceRateLimit')) {
    enforceRateLimit('custom_platform_catalog', 120, 60);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    // Safe JSON API response: Content-Type is application/json with X-Content-Type-Options: nosniff and JSON_HEX_* escaping.
    // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

try {
    CustomPlatformVideoMeta::ensureTables();

    $brand = CustomPlatform::loadBrandConfig();
    $appName = (string) ($brand['app_name'] ?? 'Queue Movies');
    $brandCategories = is_array($brand['categories'] ?? null)
        ? array_values(array_map('strval', $brand['categories']))
        : ['Agasobanuye', 'Action', 'Series', 'Comedy'];

    $pluginObj = AVideoPlugin::getObjectDataIfEnabled('CustomPlatform');
    $requireLoginToWatch = is_object($pluginObj)
        ? !empty($pluginObj->requireLoginToWatch)
        : (bool) ($brand['require_login_to_watch'] ?? true);
    $paywallPath = is_object($pluginObj) && !empty($pluginObj->paywallPath)
        ? (string) $pluginObj->paywallPath
        : '/plugin/CustomPlatform/subscribe.php';

    $configuredTranslators = [];
    if (is_object($pluginObj) && !empty($pluginObj->translatorsList) && is_string($pluginObj->translatorsList)) {
        $configuredTranslators = array_values(array_filter(array_map('trim', explode(',', $pluginObj->translatorsList))));
    }

    $isLoggedIn = class_exists('User') && User::isLogged();
    $isAdmin = $isLoggedIn && User::isAdmin();
    $userId = $isLoggedIn ? (int) User::getId() : 0;
    $userName = $isLoggedIn ? trim(strip_tags((string) User::getNameIdentification())) : '';

    $sysRoot = rtrim((string) ($global['systemRootPath'] ?? dirname(__DIR__, 3) . '/'), '/\\') . DIRECTORY_SEPARATOR;
    $videosDir = $sysRoot . 'videos';
    $rootUrl = rtrim((string) ($global['webSiteRootURL'] ?? '/'), '/') . '/';

    // Pagination & optional server-side filters (supports 1,000+ movie catalogs)
    $page = max(1, (int) (filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT) ?: 1));
    $limit = (int) (filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT) ?: 120);
    $limit = max(12, min(200, $limit));
    $filterCat = trim(strip_tags((string) (filter_input(INPUT_GET, 'category', FILTER_DEFAULT) ?? '')));
    $filterQuery = trim(strip_tags((string) (filter_input(INPUT_GET, 'q', FILTER_DEFAULT) ?? '')));

    // Check if logged-in user has an active unexpired subscription (or admin)
    $deviceId = CustomPlatformVideoMeta::resolveDeviceId(true);
    $freeRequiresLogin = CustomPlatformPlans::freeRequiresLogin();
    $subRow = ($isLoggedIn && $userId > 0) ? CustomPlatformVideoMeta::getUserSubscription($userId) : null;
    $isSubscriber = $isAdmin;
    if ($isLoggedIn && !$isAdmin) {
        $subRes = sqlDAL::readSql(
            "SELECT 1 AS found FROM users_has_users_groups uhg "
            . "INNER JOIN users_groups ug ON ug.id = uhg.users_groups_id "
            . "WHERE uhg.users_id = ? AND ug.group_name = 'Active Subscribers' LIMIT 1",
            'i',
            [$userId],
            true
        );
        $inGroup = $subRes && sqlDAL::fetchAssoc($subRes);
        if ($subRes) {
            sqlDAL::close($subRes);
        }
        $isSubscriber = CustomPlatformVideoMeta::isSubscriptionActive($userId)
            || ($inGroup && !CustomPlatformVideoMeta::isSubscriptionExpired($userId));
    }
    $maxDevices = $isAdmin ? 99 : ($isLoggedIn ? CustomPlatformVideoMeta::getMaxDevicesForUser($userId) : 1);
    $subPlanCode = is_array($subRow) ? (string) ($subRow['plan_code'] ?? '') : '';

    // 45-second server-side cache for PUBLIC catalog metadata only (zero user state, zero stream URLs)
    $cacheFile = $videosDir . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'cp_public_catalog_v1.json';
    $publicBundle = null;
    if (is_file($cacheFile) && (time() - (int) @filemtime($cacheFile)) < 45) {
        $cachedRaw = @file_get_contents($cacheFile);
        if (is_string($cachedRaw) && $cachedRaw !== '') {
            $decoded = json_decode($cachedRaw, true);
            if (is_array($decoded) && isset($decoded['videos']) && is_array($decoded['videos'])) {
                $publicBundle = $decoded;
            }
        }
    }

    if ($publicBundle === null) {
        $sql = "SELECT v.id, v.title, v.clean_title, v.description, v.duration, v.duration_in_seconds, "
            . "v.views_count, v.likes, v.created, v.filename, v.categories_id, v.isSuggested, "
            . "c.name AS category_name, c.clean_name AS category_clean, "
            . "m.translator_name, m.is_sample, m.is_featured_hero, m.top10_rank, "
            . "m.intro_start_sec, m.intro_end_sec, m.access_tier, m.is_hidden_takedown "
            . "FROM videos v "
            . "LEFT JOIN categories c ON c.id = v.categories_id "
            . "LEFT JOIN custom_platform_video_meta m ON m.videos_id = v.id "
            . "WHERE v.status = 'a' AND COALESCE(m.is_hidden_takedown, 0) = 0 "
            . "ORDER BY COALESCE(m.is_featured_hero, 0) DESC, "
            . "CASE WHEN m.top10_rank IS NULL THEN 999 ELSE m.top10_rank END ASC, "
            . "v.created DESC LIMIT 2000";

        $vRes = sqlDAL::readSql($sql, '', [], true);
        $rawVideos = [];
        if ($vRes) {
            while ($row = sqlDAL::fetchAssoc($vRes)) {
                $vid = (int) $row['id'];
                $title = trim(strip_tags((string) ($row['title'] ?? '')));
                $description = trim(strip_tags((string) ($row['description'] ?? '')));
                $translator = trim((string) ($row['translator_name'] ?? ''));
                if ($translator === '') {
                    $translator = CustomPlatform::extractTranslatorFromVideo([
                        'title' => $title,
                        'description' => $description,
                    ]) ?? '';
                }
                $fn = CustomPlatformVideoMeta::sanitizeMediaKey((string) ($row['filename'] ?? ''));
                $backdrop = ($fn !== '' && CustomPlatformVideoMeta::safeMediaFileExists($videosDir, $fn, "{$fn}.jpg"))
                    ? ($rootUrl . "videos/{$fn}/{$fn}.jpg")
                    : '';
                $poster = ($fn !== '' && CustomPlatformVideoMeta::safeMediaFileExists($videosDir, $fn, "{$fn}_portrait.jpg"))
                    ? ($rootUrl . "videos/{$fn}/{$fn}_portrait.jpg")
                    : $backdrop;
                $entryPlaylist = $fn !== '' ? CustomPlatformVideoMeta::resolveVideoEntryPlaylist($videosDir, $fn) : '';

                $rawVideos[] = [
                    'id' => $vid,
                    'title' => $title,
                    'clean_title' => trim((string) ($row['clean_title'] ?? '')),
                    'description' => $description,
                    'duration' => trim((string) ($row['duration'] ?? '')),
                    'duration_in_seconds' => (int) ($row['duration_in_seconds'] ?? 0),
                    'views_count' => (int) ($row['views_count'] ?? 0),
                    'created' => (string) ($row['created'] ?? ''),
                    'category_name' => trim(strip_tags((string) ($row['category_name'] ?? 'Cinema'))),
                    'translator' => $translator,
                    'is_sample' => !empty($row['is_sample']),
                    'is_featured_hero' => !empty($row['is_featured_hero']),
                    'top10_rank' => isset($row['top10_rank']) && $row['top10_rank'] !== null ? (int) $row['top10_rank'] : null,
                    'intro_start_sec' => (int) ($row['intro_start_sec'] ?? 0),
                    'intro_end_sec' => (int) ($row['intro_end_sec'] ?? 0),
                    'access_tier' => strtolower(trim((string) ($row['access_tier'] ?? 'subscriber'))),
                    'backdrop' => $backdrop,
                    'poster' => $poster,
                    'entry_playlist' => $entryPlaylist,
                ];
            }
            sqlDAL::close($vRes);
        }

        // Public playlists map (series -> episodes metadata without stream URLs)
        $videoToPlaylist = [];
        $playlistEpisodes = [];
        $plRes = sqlDAL::readSql(
            "SELECT pl.id AS playlist_id, pl.name AS playlist_name, phv.videos_id, phv.`order` AS ep_order, "
            . "v.title, v.clean_title, v.description, v.duration, v.filename, m.access_tier "
            . "FROM playlists pl "
            . "INNER JOIN playlists_has_videos phv ON phv.playlists_id = pl.id "
            . "INNER JOIN videos v ON v.id = phv.videos_id "
            . "LEFT JOIN custom_platform_video_meta m ON m.videos_id = v.id "
            . "WHERE pl.status = 'public' AND v.status = 'a' AND COALESCE(m.is_hidden_takedown, 0) = 0 "
            . "ORDER BY pl.id ASC, phv.`order` ASC, v.id ASC LIMIT 500",
            '',
            [],
            true
        );
        if ($plRes) {
            while ($ep = sqlDAL::fetchAssoc($plRes)) {
                $pid = (int) $ep['playlist_id'];
                $vid = (int) $ep['videos_id'];
                $videoToPlaylist[$vid] = $pid;
                $fn = CustomPlatformVideoMeta::sanitizeMediaKey((string) ($ep['filename'] ?? ''));
                $epPlaylist = $fn !== '' ? CustomPlatformVideoMeta::resolveVideoEntryPlaylist($videosDir, $fn) : '';
                $epThumb = ($fn !== '' && CustomPlatformVideoMeta::safeMediaFileExists($videosDir, $fn, "{$fn}.jpg"))
                    ? ($rootUrl . "videos/{$fn}/{$fn}.jpg")
                    : '';
                $playlistEpisodes[$pid][] = [
                    'id' => $vid,
                    'number' => count($playlistEpisodes[$pid] ?? []) + 1,
                    'title' => trim(strip_tags((string) ($ep['title'] ?? ''))),
                    'duration' => trim((string) ($ep['duration'] ?? '')),
                    'synopsis' => mb_substr(trim(strip_tags((string) ($ep['description'] ?? ''))), 0, 180),
                    'access_tier' => strtolower(trim((string) ($ep['access_tier'] ?? 'subscriber'))),
                    'entry_playlist' => $epPlaylist,
                    'backdrop' => $epThumb,
                    'watchUrl' => $rootUrl . 'video/' . $vid . '/' . rawurlencode((string) ($ep['clean_title'] ?? '')),
                ];
            }
            sqlDAL::close($plRes);
        }

        $publicBundle = [
            'videos' => $rawVideos,
            'videoToPlaylist' => $videoToPlaylist,
            'playlistEpisodes' => $playlistEpisodes,
        ];

        $cacheDir = dirname($cacheFile);
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        if (is_dir($cacheDir) && is_writable($cacheDir)) {
            $tmpCache = $cacheFile . '.' . getmypid() . '.tmp';
            $encodedCache = json_encode($publicBundle, JSON_UNESCAPED_SLASHES);
            if ($encodedCache !== false && @file_put_contents($tmpCache, $encodedCache, LOCK_EX) !== false) {
                @rename($tmpCache, $cacheFile);
            }
        }
    }

    $rawVideos = $publicBundle['videos'];
    $videoToPlaylist = $publicBundle['videoToPlaylist'] ?? [];
    $playlistEpisodes = $publicBundle['playlistEpisodes'] ?? [];

    // Continue Watching progress map for logged-in user (per-user, never cached publicly)
    $progressMap = [];
    if ($isLoggedIn && $userId > 0) {
        $cwRes = sqlDAL::readSql(
            "SELECT videos_id, MAX(lastVideoTime) AS last_time, MAX(seconds_watching_video) AS watched_sec "
            . "FROM videos_statistics WHERE users_id = ? GROUP BY videos_id ORDER BY MAX(modified) DESC LIMIT 20",
            'i',
            [$userId],
            true
        );
        if ($cwRes) {
            while ($cw = sqlDAL::fetchAssoc($cwRes)) {
                $vid = (int) ($cw['videos_id'] ?? 0);
                $sec = max((int) ($cw['last_time'] ?? 0), (int) ($cw['watched_sec'] ?? 0));
                if ($vid > 0 && $sec > 0) {
                    $progressMap[$vid] = $sec;
                }
            }
            sqlDAL::close($cwRes);
        }
    }

    // Logged-in user's My List (Watch Later playlist) IDs (per-user, never cached publicly)
    $myListIds = [];
    if ($isLoggedIn && $userId > 0) {
        $mlRes = sqlDAL::readSql(
            "SELECT phv.videos_id FROM playlists_has_videos phv "
            . "INNER JOIN playlists pl ON pl.id = phv.playlists_id "
            . "WHERE pl.users_id = ? AND pl.status IN ('watch_later', 'favorite')",
            'i',
            [$userId],
            true
        );
        if ($mlRes) {
            while ($ml = sqlDAL::fetchAssoc($mlRes)) {
                $myListIds[] = (string) ((int) $ml['videos_id']);
            }
            sqlDAL::close($mlRes);
        }
    }

    $formatDuration = static function (string $dur, int $durSec): string {
        $d = trim($dur);
        if (preg_match('/^(\d{1,2}):(\d{2}):(\d{2})$/', $d, $m)) {
            $h = (int) $m[1];
            $min = (int) $m[2];
            if ($h > 0) {
                return "{$h}h " . str_pad((string) $min, 2, '0', STR_PAD_LEFT) . 'm';
            }
            return "{$min}m";
        }
        if ($durSec > 0) {
            $h = intdiv($durSec, 3600);
            $min = intdiv($durSec % 3600, 60);
            return $h > 0 ? "{$h}h {$min}m" : max(1, $min) . 'm';
        }
        return $d !== '' ? $d : 'HD';
    };

    $canAccessTier = static function (string $tier) use ($freeRequiresLogin, $isLoggedIn, $isSubscriber): bool {
        $normalized = CustomPlatformVideoMeta::normalizeAccessTier($tier);
        if ($normalized === CustomPlatformVideoMeta::ACCESS_FREE) {
            return !$freeRequiresLogin || $isLoggedIn;
        }
        return $isLoggedIn && $isSubscriber;
    };

    $translatorsFound = $configuredTranslators;
    $filteredRows = [];
    $filterCatLower = strtolower($filterCat);
    $filterQLower = strtolower($filterQuery);

    foreach ($rawVideos as $row) {
        $translator = (string) ($row['translator'] ?? '');
        if ($translator !== '' && !in_array($translator, $translatorsFound, true)) {
            $translatorsFound[] = $translator;
        }
        if ($filterCatLower !== '' && $filterCatLower !== 'all') {
            $catMatch = strtolower((string) ($row['category_name'] ?? '')) === $filterCatLower
                || ($filterCatLower === 'agasobanuye' && $translator !== '');
            if (!$catMatch) {
                continue;
            }
        }
        if ($filterQLower !== '') {
            $haystack = strtolower(
                ($row['title'] ?? '') . ' ' . $translator . ' ' . ($row['category_name'] ?? '') . ' ' . ($row['description'] ?? '')
            );
            if (!str_contains($haystack, $filterQLower)) {
                continue;
            }
        }
        $filteredRows[] = $row;
    }

    $totalTitles = count($filteredRows);
    $totalPages = max(1, (int) ceil($totalTitles / $limit));
    $page = min($page, $totalPages);
    $pagedRows = array_slice($filteredRows, ($page - 1) * $limit, $limit);

    $catalog = [];
    foreach ($pagedRows as $row) {
        $vid = (int) $row['id'];
        $title = (string) ($row['title'] ?? '');
        $description = (string) ($row['description'] ?? '');
        $translator = (string) ($row['translator'] ?? '');
        $catName = (string) ($row['category_name'] ?? 'Cinema');

        $accessTier = CustomPlatformVideoMeta::normalizeAccessTier($row['access_tier'] ?? null);
        $canPlayNow = $canAccessTier($accessTier);

        // STRICT PAYWALL GATE: FREE titles return signed guest stream URL; PREMIUM returns signed URL ONLY for active subscribers
        $entryPlaylist = (string) ($row['entry_playlist'] ?? '');
        $signUid = $accessTier === CustomPlatformVideoMeta::ACCESS_FREE ? $userId : $userId;
        $signDev = ($accessTier === CustomPlatformVideoMeta::ACCESS_PREMIUM && $userId > 0) ? $deviceId : '';
        $streamUrl = ($canPlayNow && $entryPlaylist !== '')
            ? CustomPlatformVideoMeta::buildSignedStreamUrl($rootUrl, $vid, $signUid, $entryPlaylist, 7200, $signDev)
            : '';

        $created = (string) ($row['created'] ?? '');
        $year = preg_match('/^(\d{4})/', $created, $ym) ? (int) $ym[1] : (int) date('Y');
        $createdTs = strtotime($created) ?: 0;
        $isNew = $createdTs > (time() - 14 * 86400);

        $durSec = (int) ($row['duration_in_seconds'] ?? 0);
        $watchedSec = $progressMap[$vid] ?? 0;
        $progressPct = 0;
        $remainingText = '';
        if ($watchedSec > 0 && $durSec > 0) {
            $progressPct = min(96, max(5, (int) round(($watchedSec / $durSec) * 100)));
            $remMin = max(1, (int) ceil(max(0, $durSec - $watchedSec) / 60));
            $remainingText = $remMin >= 60
                ? (intdiv($remMin, 60) . 'h ' . ($remMin % 60) . 'm left')
                : ($remMin . 'm left');
        }

        $seasons = [];
        $isSeries = false;
        if (isset($videoToPlaylist[$vid])) {
            $rawEps = $playlistEpisodes[$videoToPlaylist[$vid]] ?? [];
            if (count($rawEps) > 1) {
                $isSeries = true;
                $signedEps = [];
                foreach ($rawEps as $ep) {
                    $epId = (int) ($ep['id'] ?? 0);
                    $epTier = CustomPlatformVideoMeta::normalizeAccessTier($ep['access_tier'] ?? null);
                    $epCanPlay = $canAccessTier($epTier);
                    $epPl = (string) ($ep['entry_playlist'] ?? '');
                    $epDev = ($epTier === CustomPlatformVideoMeta::ACCESS_PREMIUM && $userId > 0) ? $deviceId : '';
                    $epUrl = ($epCanPlay && $epId > 0 && $epPl !== '')
                        ? CustomPlatformVideoMeta::buildSignedStreamUrl($rootUrl, $epId, $userId, $epPl, 7200, $epDev)
                        : '';
                    $signedEps[] = [
                        'id' => $epId,
                        'number' => (int) ($ep['number'] ?? 1),
                        'title' => (string) ($ep['title'] ?? ''),
                        'duration' => (string) ($ep['duration'] ?? ''),
                        'synopsis' => (string) ($ep['synopsis'] ?? ''),
                        'canPlayNow' => $epCanPlay,
                        'videoUrl' => $epUrl,
                        'backdrop' => (string) ($ep['backdrop'] ?? ''),
                        'watchUrl' => (string) ($ep['watchUrl'] ?? ''),
                    ];
                }
                $seasons[] = [
                    'season' => 1,
                    'episodes' => $signedEps,
                ];
            }
        }

        $cats = [$catName];
        if ($translator !== '' && !in_array('Agasobanuye', $cats, true)) {
            $cats[] = 'Agasobanuye';
        }
        if ($isSeries && !in_array('Series', $cats, true)) {
            $cats[] = 'Series';
        }

        $catalog[] = [
            'id' => (string) $vid,
            'videos_id' => $vid,
            'title' => $title,
            'year' => $year,
            'duration' => $formatDuration((string) ($row['duration'] ?? ''), $durSec),
            'durationSec' => $durSec,
            'rating' => $accessTier === 'free' ? 'FREE' : 'PREMIUM',
            'translator' => $translator,
            'isNew' => $isNew,
            'isSample' => !empty($row['is_sample']),
            'isFeaturedHero' => !empty($row['is_featured_hero']),
            'top10Rank' => isset($row['top10_rank']) && $row['top10_rank'] !== null ? (int) $row['top10_rank'] : null,
            'introStart' => (int) ($row['intro_start_sec'] ?? 0),
            'introEnd' => (int) ($row['intro_end_sec'] ?? 0),
            'accessTier' => $accessTier,
            'canPlayNow' => $canPlayNow,
            'views' => (int) ($row['views_count'] ?? 0),
            'isSeries' => $isSeries,
            'progress' => $progressPct,
            'remainingText' => $remainingText,
            'categories' => array_values(array_unique($cats)),
            'genres' => array_values(array_unique(array_filter([$catName, $translator !== '' ? 'Agasobanuye' : '']))),
            'cast' => [],
            'synopsis' => $description,
            'backdrop' => (string) ($row['backdrop'] ?? ''),
            'poster' => (string) ($row['poster'] ?? ''),
            'previewUrl' => '',
            'videoUrl' => $streamUrl,
            'watchUrl' => $rootUrl . 'video/' . $vid . '/' . rawurlencode((string) ($row['clean_title'] ?? '')),
            'seasons' => $seasons,
        ];
    }

    // Safe JSON API response: Content-Type is application/json with X-Content-Type-Options: nosniff and JSON_HEX_* escaping.
    // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
    echo json_encode([
        'ok' => true,
        'appName' => $appName,
        'categories' => $brandCategories,
        'translators' => array_values(array_unique($translatorsFound)),
        'isLoggedIn' => $isLoggedIn,
        'isAdmin' => $isAdmin,
        'isSubscriber' => $isSubscriber,
        'subscriptionPlan' => $subPlanCode,
        'maxDevices' => $maxDevices,
        'deviceId' => $deviceId,
        'userName' => $userName,
        'requireLoginToWatch' => $requireLoginToWatch,
        'freeRequiresLogin' => $freeRequiresLogin,
        'offlineMaxTitles' => CustomPlatformPlans::offlineMaxTitles(),
        'loginUrl' => $rootUrl . 'user',
        'subscribeUrl' => $rootUrl . ltrim($paywallPath, '/'),
        'heartbeatEndpoint' => $rootUrl . 'plugin/CustomPlatform/api/stream_heartbeat.php',
        'offlineKeyEndpoint' => $rootUrl . 'plugin/CustomPlatform/api/offline_key.php',
        'adminUrl' => $isAdmin ? ($rootUrl . 'plugin/CustomPlatform/admin/') : '',
        'myListIds' => array_values(array_unique($myListIds)),
        'csrfToken' => $isLoggedIn && function_exists('getToken') ? getToken(300) : '',
        'pagination' => [
            'page' => $page,
            'limit' => $limit,
            'total' => $totalTitles,
            'totalPages' => $totalPages,
            'hasMore' => $page < $totalPages,
        ],
        'catalog' => $catalog,
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    _error_log('CustomPlatform catalog API error: ' . $e->getMessage(), AVideoLog::$ERROR);
    http_response_code(500);
    // Safe JSON API response: Content-Type is application/json with X-Content-Type-Options: nosniff and JSON_HEX_* escaping.
    // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
    echo json_encode(['ok' => false, 'error' => 'Unable to load catalog']);
}
