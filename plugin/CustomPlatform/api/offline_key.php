<?php
declare(strict_types=1);

/**
 * In-App Encrypted Offline Download Key Endpoint (/plugin/CustomPlatform/api/offline_key.php).
 *
 * Issues a per-(user, video) AES-256-GCM key + offline_expires_at for IndexedDB vault encryption.
 * Never exposes raw .mp4 downloads — playback stays strictly inside the Queue Movies PWA.
 */

require_once dirname(__DIR__, 3) . '/videos/configuration.php';
require_once dirname(__DIR__) . '/config/plans.php';
require_once dirname(__DIR__) . '/Objects/VideoMeta.php';
require_once dirname(__DIR__) . '/CustomPlatform.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, no-cache, must-revalidate');

if (function_exists('enforceRateLimit')) {
    enforceRateLimit('custom_platform_offline_key', 30, 60);
}

function cp_ok_send(array $payload, int $code = 200): void
{
    http_response_code($code);
    $json = json_encode($payload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
    // Safe JSON API response with nosniff + JSON_HEX_* escaping
    // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
    echo $json === false ? '{"ok":false}' : $json;
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    cp_ok_send(['ok' => false, 'error' => 'Method not allowed'], 405);
}

if (!class_exists('User') || !User::isLogged()) {
    cp_ok_send(['ok' => false, 'code' => 'LOGIN_REQUIRED', 'error' => 'Sign in to save titles for offline viewing'], 401);
}

if (!function_exists('isGlobalTokenValid') || !isGlobalTokenValid()) {
    cp_ok_send(['ok' => false, 'error' => 'Invalid or missing CSRF token'], 403);
}

$userId = (int) User::getId();
$isAdmin = User::isAdmin();
CustomPlatformVideoMeta::ensureTables();

$action = strtolower(trim((string) ($_POST['action'] ?? 'issue')));
if ($action === 'revoke_all') {
    sqlDAL::writeSql('DELETE FROM custom_platform_offline_keys WHERE users_id = ?', 'i', [$userId]);
    cp_ok_send(['ok' => true, 'revoked' => true], 200);
}

$videoId = (int) ($_POST['videos_id'] ?? 0);
if ($videoId <= 0) {
    cp_ok_send(['ok' => false, 'error' => 'Invalid video ID'], 400);
}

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

if (!is_array($vRow) || (!$isAdmin && ((string) ($vRow['status'] ?? '') !== 'a' || !empty($vRow['is_hidden_takedown'])))) {
    cp_ok_send(['ok' => false, 'error' => 'Title not available for offline saving'], 404);
}

$tier = CustomPlatformVideoMeta::normalizeAccessTier($vRow['access_tier'] ?? null);
$maxDays = CustomPlatformPlans::offlineMaxDays();
$maxExpTs = time() + ($maxDays * 86400);

if ($tier === CustomPlatformVideoMeta::ACCESS_PREMIUM && !$isAdmin) {
    $cp = new CustomPlatform();
    if ($cp->userCanWatchVideo($userId, $videoId) === -1) {
        cp_ok_send(['ok' => false, 'code' => 'SUBSCRIPTION_REQUIRED', 'error' => 'An active pass is required to save PREMIUM titles offline'], 403);
    }
    $sub = CustomPlatformVideoMeta::getUserSubscription($userId);
    if (is_array($sub) && !empty($sub['expires_at'])) {
        $subExpTs = strtotime((string) $sub['expires_at']);
        if ($subExpTs !== false && $subExpTs > time()) {
            $maxExpTs = min($maxExpTs, $subExpTs);
        }
    }
}

$sysRoot = rtrim((string) ($global['systemRootPath'] ?? dirname(__DIR__, 3) . '/'), '/\\') . DIRECTORY_SEPARATOR;
$videosDir = $sysRoot . 'videos';
$rootUrl = rtrim((string) ($global['webSiteRootURL'] ?? '/'), '/') . '/';
$fn = CustomPlatformVideoMeta::sanitizeMediaKey((string) ($vRow['filename'] ?? ''));
$entryPlaylist = $fn !== '' ? CustomPlatformVideoMeta::resolveVideoEntryPlaylist($videosDir, $fn) : '';
if ($entryPlaylist === '') {
    cp_ok_send(['ok' => false, 'error' => 'HLS stream not yet ready for offline saving'], 409);
}

// Fetch or generate per-(user, video) 256-bit AES-GCM key
$existingRes = sqlDAL::readSql(
    'SELECT key_b64 FROM custom_platform_offline_keys WHERE users_id = ? AND videos_id = ? LIMIT 1',
    'ii',
    [$userId, $videoId],
    true
);
$existingRow = $existingRes ? sqlDAL::fetchAssoc($existingRes) : null;
if ($existingRes) {
    sqlDAL::close($existingRes);
}

$keyB64 = (is_array($existingRow) && !empty($existingRow['key_b64']))
    ? (string) $existingRow['key_b64']
    : base64_encode(random_bytes(32));

$expiresAtStr = date('Y-m-d H:i:s', $maxExpTs);

sqlDAL::writeSql(
    'INSERT INTO custom_platform_offline_keys (users_id, videos_id, key_b64, expires_at, created_at) '
    . 'VALUES (?, ?, ?, ?, NOW()) '
    . 'ON DUPLICATE KEY UPDATE key_b64 = VALUES(key_b64), expires_at = VALUES(expires_at)',
    'iiss',
    [$userId, $videoId, $keyB64, $expiresAtStr]
);

$deviceId = CustomPlatformVideoMeta::resolveDeviceId(true);
$signedStream = CustomPlatformVideoMeta::buildSignedStreamUrl(
    $rootUrl,
    $videoId,
    $userId,
    $entryPlaylist,
    7200,
    $tier === CustomPlatformVideoMeta::ACCESS_PREMIUM ? $deviceId : ''
);

cp_ok_send([
    'ok' => true,
    'videos_id' => $videoId,
    'user_id' => $userId,
    'access_tier' => $tier,
    'key_b64' => $keyB64,
    'offline_expires_at' => $expiresAtStr,
    'offline_expires_ms' => $maxExpTs * 1000,
    'stream_url' => $signedStream,
    'max_titles' => CustomPlatformPlans::offlineMaxTitles(),
], 200);
