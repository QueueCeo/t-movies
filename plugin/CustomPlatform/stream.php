<?php
declare(strict_types=1);

/**
 * Authenticated, HMAC-Signed & Simultaneous-Device-Enforced HLS Playback Endpoint.
 *
 * - FREE titles (access_tier='free', not hidden takedown): allow unauthenticated guests
 *   with a short-lived signed token (user_id=0, bound to videos_id + UA hash, <= 2h TTL).
 * - PREMIUM titles: require active authenticated pass (or Admin) + enforce simultaneous
 *   device slots (1 for Daily/Weekly, 2 for Monthly -> HTTP 429 DEVICE_LIMIT_REACHED).
 * - Rewrites all child .m3u8 and .ts URIs inside playlists with signed tokens carrying device_id.
 * - Uses Apache mod_xsendfile for zero-copy segment delivery (falls back to 64 KiB chunked streaming).
 */

require_once dirname(__DIR__, 2) . '/videos/configuration.php';
require_once __DIR__ . '/config/plans.php';
require_once __DIR__ . '/Objects/VideoMeta.php';
require_once __DIR__ . '/CustomPlatform.php';

header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

if (function_exists('enforceRateLimit')) {
    enforceRateLimit('custom_platform_stream', 600, 60);
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'GET' && $method !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

$videoId = filter_input(INPUT_GET, 'v', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$rawRel = filter_input(INPUT_GET, 'f', FILTER_DEFAULT);
$relPath = is_string($rawRel) ? CustomPlatformVideoMeta::sanitizeRelativeMediaPath($rawRel) : '';

if (!is_int($videoId) || $videoId <= 0 || $relPath === '') {
    http_response_code(403);
    exit;
}

$ext = strtolower((string) pathinfo($relPath, PATHINFO_EXTENSION));
if ($ext !== 'm3u8' && $ext !== 'ts') {
    http_response_code(403);
    exit;
}

CustomPlatformVideoMeta::ensureTables();

$rawSig = filter_input(INPUT_GET, 'sig', FILTER_DEFAULT);
$rawExp = filter_input(INPUT_GET, 'exp', FILTER_VALIDATE_INT);
$rawTokenUid = filter_input(INPUT_GET, 'u', FILTER_VALIDATE_INT);
$rawTokenDev = filter_input(INPUT_GET, 'd', FILTER_DEFAULT);
$tokenDeviceId = (is_string($rawTokenDev) && preg_match('/^[a-zA-Z0-9_-]{16,64}$/', trim($rawTokenDev)))
    ? trim($rawTokenDev)
    : '';

$sessionLoggedIn = class_exists('User') && User::isLogged();
$sessionUserId = $sessionLoggedIn ? (int) User::getId() : 0;
$sessionIsAdmin = $sessionLoggedIn && User::isAdmin();

// Load video & access tier first so FREE vs PREMIUM rules apply cleanly
$vRes = sqlDAL::readSql(
    'SELECT v.id, v.filename, v.status, m.access_tier, m.is_hidden_takedown '
    . 'FROM videos v LEFT JOIN custom_platform_video_meta m ON m.videos_id = v.id '
    . 'WHERE v.id = ? LIMIT 1',
    'i',
    [$videoId],
    true
);
$vRow = $vRes ? sqlDAL::fetchAssoc($vRes) : null;
if ($vRes) {
    sqlDAL::close($vRes);
}

if (!is_array($vRow)) {
    http_response_code(404);
    exit;
}

$accessTier = CustomPlatformVideoMeta::normalizeAccessTier($vRow['access_tier'] ?? null);
$effectiveUserId = 0;
$hasTokenParams = is_string($rawSig) && trim($rawSig) !== '';

if ($hasTokenParams) {
    $tokExp = is_int($rawExp) ? $rawExp : 0;
    $tokUid = is_int($rawTokenUid) && $rawTokenUid >= 0 ? $rawTokenUid : -1;
    if ($tokUid < 0 || !CustomPlatformVideoMeta::verifyStreamToken($videoId, $tokUid, $relPath, $tokExp, strtolower(trim($rawSig)), $tokenDeviceId)) {
        _error_log(
            'CustomPlatform stream.php rejected invalid/expired token for video ' . $videoId . ' from ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
            AVideoLog::$SECURITY
        );
        http_response_code(403);
        exit;
    }
    $effectiveUserId = $tokUid;
} else {
    // Allow direct playlist bootstrap only if logged in OR title is FREE with free_requires_login=false
    if ($ext !== 'm3u8') {
        http_response_code(403);
        exit;
    }
    if ($sessionLoggedIn) {
        $effectiveUserId = $sessionUserId;
    } elseif ($accessTier === CustomPlatformVideoMeta::ACCESS_FREE && !CustomPlatformPlans::freeRequiresLogin()) {
        $effectiveUserId = 0;
    } else {
        http_response_code(403);
        exit;
    }
}

$isEffectiveAdmin = $sessionIsAdmin
    || ($effectiveUserId > 0 && class_exists('User') && method_exists('User', 'isAdmin') && User::isAdmin($effectiveUserId));

if (!$isEffectiveAdmin && ((string) ($vRow['status'] ?? '') !== 'a' || !empty($vRow['is_hidden_takedown']))) {
    http_response_code(403);
    exit;
}

$cp = new CustomPlatform();
$accessDecision = $cp->userCanWatchVideo($effectiveUserId, $videoId);
if ($accessDecision === -1) {
    _error_log(
        'CustomPlatform stream.php denied unauthorized playback for video ' . $videoId . ' user ' . $effectiveUserId,
        AVideoLog::$SECURITY
    );
    http_response_code(403);
    exit;
}

// Enforce Simultaneous Device Limit for non-admin PREMIUM streams
$activeDeviceId = $tokenDeviceId !== '' ? $tokenDeviceId : CustomPlatformVideoMeta::resolveDeviceId(true);
if ($accessTier === CustomPlatformVideoMeta::ACCESS_PREMIUM && !$isEffectiveAdmin && $effectiveUserId > 0) {
    $maxDevices = CustomPlatformVideoMeta::getMaxDevicesForUser($effectiveUserId);
    $deviceLabel = CustomPlatformVideoMeta::parseDeviceLabel();
    $slot = CustomPlatformVideoMeta::claimOrRefreshDeviceSlot(
        $effectiveUserId,
        $activeDeviceId,
        $deviceLabel,
        $videoId,
        $maxDevices
    );
    if (!$slot['allowed']) {
        http_response_code(429);
        header('Content-Type: application/json; charset=utf-8');
        header('X-QM-Error: DEVICE_LIMIT_REACHED');
        $limitPayload = json_encode([
            'ok' => false,
            'code' => 'DEVICE_LIMIT_REACHED',
            'max_devices' => (int) $slot['max_devices'],
            'active_count' => (int) $slot['active_count'],
            'active_devices' => array_map(
                static fn(array $d): string => (string) ($d['device_label'] ?? 'Device'),
                $slot['devices']
            ),
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
        // Safe JSON error response with nosniff + JSON_HEX_* escaping
        // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
        echo $limitPayload === false ? '{"ok":false,"code":"DEVICE_LIMIT_REACHED"}' : $limitPayload;
        exit;
    }
}

$mediaKey = CustomPlatformVideoMeta::sanitizeMediaKey((string) ($vRow['filename'] ?? ''));
$sysRoot = rtrim((string) ($global['systemRootPath'] ?? dirname(__DIR__, 2) . '/'), '/\\') . DIRECTORY_SEPARATOR;
$videosDir = $sysRoot . 'videos';
$resolvedPath = CustomPlatformVideoMeta::resolveSafeMediaPath($videosDir, $mediaKey, $relPath);

if ($resolvedPath === '') {
    http_response_code(404);
    exit;
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$rootUrl = rtrim((string) ($global['webSiteRootURL'] ?? '/'), '/') . '/';
$signDevParam = ($accessTier === CustomPlatformVideoMeta::ACCESS_PREMIUM && $effectiveUserId > 0) ? $activeDeviceId : '';

if ($ext === 'm3u8') {
    header('Content-Type: application/vnd.apple.mpegurl; charset=utf-8');
    header('Cache-Control: private, no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    if ($method === 'HEAD') {
        exit;
    }

    // $resolvedPath is strictly canonicalized via realpath() inside videos/<safeMediaKey>/
    // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
    $lines = @file($resolvedPath, FILE_IGNORE_NEW_LINES);
    if (!is_array($lines)) {
        http_response_code(500);
        exit;
    }

    $parentSubdir = str_contains($relPath, '/') ? dirname($relPath) : '';
    $rewritten = [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            if (str_starts_with($trimmed, '#') && preg_match('/URI="([^"]+)"/', $line, $um)) {
                $targetUri = $um[1];
                if (!str_starts_with($targetUri, 'http://') && !str_starts_with($targetUri, 'https://')) {
                    $childRel = $parentSubdir !== '' ? ($parentSubdir . '/' . ltrim($targetUri, '/')) : ltrim($targetUri, '/');
                    $childRel = CustomPlatformVideoMeta::sanitizeRelativeMediaPath($childRel);
                    if ($childRel !== '') {
                        $signedChild = CustomPlatformVideoMeta::buildSignedStreamUrl($rootUrl, $videoId, $effectiveUserId, $childRel, 7200, $signDevParam);
                        $line = str_replace('URI="' . $targetUri . '"', 'URI="' . $signedChild . '"', $line);
                    }
                }
            }
            $rewritten[] = $line;
            continue;
        }

        $childRel = $parentSubdir !== '' ? ($parentSubdir . '/' . ltrim($trimmed, '/')) : ltrim($trimmed, '/');
        $childRel = CustomPlatformVideoMeta::sanitizeRelativeMediaPath($childRel);
        if ($childRel === '') {
            continue;
        }
        $rewritten[] = CustomPlatformVideoMeta::buildSignedStreamUrl($rootUrl, $videoId, $effectiveUserId, $childRel, 7200, $signDevParam);
    }

    $body = implode("\n", $rewritten) . "\n";
    header('Content-Length: ' . strlen($body));
    // Rewritten HLS playlist containing only validated local playlist directives and server-signed stream.php URLs
    // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
    echo $body;
    exit;
}

// Serve .ts segment via zero-copy mod_xsendfile when enabled, else 64 KiB chunked streaming
header('Content-Type: video/mp2t');
header('Cache-Control: private, max-age=300');
header('Accept-Ranges: bytes');

// nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
$fileSize = @filesize($resolvedPath);
if ($fileSize === false || $fileSize < 0) {
    http_response_code(404);
    exit;
}

if (function_exists('apache_get_modules') && in_array('mod_xsendfile', apache_get_modules(), true)) {
    header('X-Sendfile: ' . $resolvedPath);
    exit;
}

$start = 0;
$end = $fileSize - 1;
$statusCode = 200;

if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', (string) $_SERVER['HTTP_RANGE'], $rm)) {
    $rStart = $rm[1] !== '' ? (int) $rm[1] : 0;
    $rEnd = $rm[2] !== '' ? (int) $rm[2] : $end;
    if ($rStart >= 0 && $rStart <= $rEnd && $rEnd < $fileSize) {
        $start = $rStart;
        $end = $rEnd;
        $statusCode = 206;
        header("Content-Range: bytes {$start}-{$end}/{$fileSize}");
    } else {
        http_response_code(416);
        header("Content-Range: bytes */{$fileSize}");
        exit;
    }
}

$length = ($end - $start) + 1;
http_response_code($statusCode);
header('Content-Length: ' . $length);

if ($method === 'HEAD') {
    exit;
}

// nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
$fh = @fopen($resolvedPath, 'rb');
if ($fh === false) {
    http_response_code(500);
    exit;
}
if ($start > 0) {
    fseek($fh, $start);
}
$remaining = $length;
while ($remaining > 0 && !feof($fh) && connection_status() === CONNECTION_NORMAL) {
    $chunk = fread($fh, (int) min(65536, $remaining));
    if ($chunk === false || $chunk === '') {
        break;
    }
    // Raw binary MPEG-TS video segment bytes from canonicalized videos/ storage
    // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
    echo $chunk;
    $remaining -= strlen($chunk);
    if (ob_get_level() > 0) {
        @ob_flush();
    }
    flush();
}
fclose($fh);
