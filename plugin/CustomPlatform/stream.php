<?php
declare(strict_types=1);

/**
 * Authenticated & HMAC-Signed HLS Playback Endpoint (/plugin/CustomPlatform/stream.php).
 *
 * Closes the direct static /videos/*.m3u8 & /videos/*.ts paywall bypass:
 * - Direct static access to /videos/*.(m3u8|ts|mp4) is blocked with HTTP 403 by Apache/Caddy.
 * - Every playlist (.m3u8) and media segment (.ts) is authorized here via:
 *     (a) Active logged-in session + CustomPlatform::userCanWatchVideo(), OR
 *     (b) Short-lived HMAC-SHA256 token (<= 2h) bound to videos_id + user_id + client UA/subnet,
 *         re-checked against live takedown & subscription status so revocations take effect immediately.
 * - Rewrites all child playlist and .ts segment URIs inside .m3u8 files to carry fresh signed tokens.
 * - Validates canonical realpath() strictly inside the configured videos/<filename>/ directory.
 */

require_once dirname(__DIR__, 2) . '/videos/configuration.php';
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

$sessionLoggedIn = class_exists('User') && User::isLogged();
$sessionUserId = $sessionLoggedIn ? (int) User::getId() : 0;
$sessionIsAdmin = $sessionLoggedIn && User::isAdmin();

$effectiveUserId = 0;
$hasTokenParams = is_string($rawSig) && trim($rawSig) !== '';

if ($hasTokenParams) {
    $tokExp = is_int($rawExp) ? $rawExp : 0;
    $tokUid = is_int($rawTokenUid) && $rawTokenUid >= 0 ? $rawTokenUid : -1;
    if ($tokUid < 0 || !CustomPlatformVideoMeta::verifyStreamToken($videoId, $tokUid, $relPath, $tokExp, strtolower(trim($rawSig)))) {
        _error_log(
            'CustomPlatform stream.php rejected invalid/expired token for video ' . $videoId . ' from ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
            AVideoLog::$SECURITY
        );
        http_response_code(403);
        exit;
    }
    $effectiveUserId = $tokUid;
} else {
    // Allow direct session-authenticated access only for master/index playlist bootstrap; segments require signed token
    if (!$sessionLoggedIn || $ext !== 'm3u8') {
        http_response_code(403);
        exit;
    }
    $effectiveUserId = $sessionUserId;
}

// Re-verify live video status, takedown state, and subscription/paywall eligibility on every request
$vRes = sqlDAL::readSql(
    'SELECT v.id, v.filename, v.status, m.is_hidden_takedown '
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

$isEffectiveAdmin = $sessionIsAdmin
    || ($effectiveUserId > 0 && class_exists('User') && method_exists('User', 'isAdmin') && User::isAdmin($effectiveUserId));

if (!is_array($vRow)) {
    http_response_code(404);
    exit;
}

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

$mediaKey = CustomPlatformVideoMeta::sanitizeMediaKey((string) ($vRow['filename'] ?? ''));
$sysRoot = rtrim((string) ($global['systemRootPath'] ?? dirname(__DIR__, 2) . '/'), '/\\') . DIRECTORY_SEPARATOR;
$videosDir = $sysRoot . 'videos';
$resolvedPath = CustomPlatformVideoMeta::resolveSafeMediaPath($videosDir, $mediaKey, $relPath);

if ($resolvedPath === '') {
    http_response_code(404);
    exit;
}

// Release PHP session lock immediately so parallel HLS segment requests never serialize
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$rootUrl = rtrim((string) ($global['webSiteRootURL'] ?? '/'), '/') . '/';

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
            // Rewrite URI="..." attributes inside EXT-X-MEDIA / EXT-X-KEY if present
            if (str_starts_with($trimmed, '#') && preg_match('/URI="([^"]+)"/', $line, $um)) {
                $targetUri = $um[1];
                if (!str_starts_with($targetUri, 'http://') && !str_starts_with($targetUri, 'https://')) {
                    $childRel = $parentSubdir !== '' ? ($parentSubdir . '/' . ltrim($targetUri, '/')) : ltrim($targetUri, '/');
                    $childRel = CustomPlatformVideoMeta::sanitizeRelativeMediaPath($childRel);
                    if ($childRel !== '') {
                        $signedChild = CustomPlatformVideoMeta::buildSignedStreamUrl($rootUrl, $videoId, $effectiveUserId, $childRel);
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
        $rewritten[] = CustomPlatformVideoMeta::buildSignedStreamUrl($rootUrl, $videoId, $effectiveUserId, $childRel);
    }

    $body = implode("\n", $rewritten) . "\n";
    header('Content-Length: ' . strlen($body));
    // Rewritten HLS playlist containing only validated local playlist directives and server-signed stream.php URLs
    // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
    echo $body;
    exit;
}

// Serve .ts segment with short private caching and streamed I/O (or X-Sendfile if enabled)
header('Content-Type: video/mp2t');
header('Cache-Control: private, max-age=300');
header('Accept-Ranges: bytes');

// $resolvedPath is strictly canonicalized via realpath() inside videos/<safeMediaKey>/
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

// Stream segment in 64 KiB chunks so PHP memory stays flat under high concurrency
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
