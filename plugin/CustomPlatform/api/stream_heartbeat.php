<?php
declare(strict_types=1);

/**
 * Playback Heartbeat & Simultaneous Device Slot Enforcement Endpoint
 * (/plugin/CustomPlatform/api/stream_heartbeat.php).
 *
 * Called every 30s during active playback (and with action=stop on player close).
 * Returns HTTP 200 when slot is active/refreshed or HTTP 429 DEVICE_LIMIT_REACHED when full.
 */

require_once dirname(__DIR__, 3) . '/videos/configuration.php';
require_once dirname(__DIR__) . '/config/plans.php';
require_once dirname(__DIR__) . '/Objects/VideoMeta.php';
require_once dirname(__DIR__) . '/CustomPlatform.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (function_exists('enforceRateLimit')) {
    enforceRateLimit('custom_platform_heartbeat', 120, 60);
}

function cp_hb_send(array $payload, int $code = 200): void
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
    cp_hb_send(['ok' => false, 'error' => 'Method not allowed'], 405);
}

$isLoggedIn = class_exists('User') && User::isLogged();
$userId = $isLoggedIn ? (int) User::getId() : 0;
$isAdmin = $isLoggedIn && User::isAdmin();

// Read JSON or form body
$raw = file_get_contents('php://input', false, null, 0, 8192);
$body = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
if (!is_array($body)) {
    $body = $_POST;
}

$videoId = (int) ($body['videos_id'] ?? 0);
$action = strtolower(trim((string) ($body['action'] ?? 'ping')));
$rawDev = trim((string) ($body['device_id'] ?? ''));
$deviceId = preg_match('/^[a-zA-Z0-9_-]{16,64}$/', $rawDev)
    ? $rawDev
    : CustomPlatformVideoMeta::resolveDeviceId(true);

if (!$isLoggedIn || $userId <= 0) {
    // FREE guest playback doesn't consume a subscriber slot
    if ($videoId > 0) {
        $meta = CustomPlatformVideoMeta::getByVideoId($videoId);
        if (is_array($meta) && CustomPlatformVideoMeta::normalizeAccessTier($meta['access_tier'] ?? null) === CustomPlatformVideoMeta::ACCESS_FREE) {
            cp_hb_send(['ok' => true, 'tier' => 'free', 'device_id' => $deviceId], 200);
        }
    }
    cp_hb_send(['ok' => false, 'error' => 'Authentication required'], 401);
}

CustomPlatformVideoMeta::ensureTables();

if ($action === 'stop') {
    CustomPlatformVideoMeta::disconnectDevice($userId, $deviceId);
    cp_hb_send(['ok' => true, 'stopped' => true, 'device_id' => $deviceId], 200);
}

if ($isAdmin) {
    cp_hb_send(['ok' => true, 'max_devices' => 99, 'active_count' => 1, 'device_id' => $deviceId], 200);
}

if ($videoId > 0) {
    $meta = CustomPlatformVideoMeta::getByVideoId($videoId);
    if (is_array($meta) && CustomPlatformVideoMeta::normalizeAccessTier($meta['access_tier'] ?? null) === CustomPlatformVideoMeta::ACCESS_FREE) {
        cp_hb_send(['ok' => true, 'tier' => 'free', 'device_id' => $deviceId], 200);
    }
}

$cp = new CustomPlatform();
if ($videoId > 0 && $cp->userCanWatchVideo($userId, $videoId) === -1) {
    cp_hb_send(['ok' => false, 'code' => 'SUBSCRIPTION_REQUIRED', 'error' => 'Active subscription required'], 403);
}

$maxDevices = CustomPlatformVideoMeta::getMaxDevicesForUser($userId);
$deviceLabel = CustomPlatformVideoMeta::parseDeviceLabel();
$slot = CustomPlatformVideoMeta::claimOrRefreshDeviceSlot($userId, $deviceId, $deviceLabel, $videoId, $maxDevices);

if (!$slot['allowed']) {
    cp_hb_send([
        'ok' => false,
        'code' => 'DEVICE_LIMIT_REACHED',
        'max_devices' => (int) $slot['max_devices'],
        'active_count' => (int) $slot['active_count'],
        'active_devices' => array_map(
            static fn(array $d): string => (string) ($d['device_label'] ?? 'Device'),
            $slot['devices']
        ),
    ], 429);
}

cp_hb_send([
    'ok' => true,
    'device_id' => $deviceId,
    'max_devices' => (int) $slot['max_devices'],
    'active_count' => (int) $slot['active_count'],
], 200);
