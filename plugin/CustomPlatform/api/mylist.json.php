<?php
declare(strict_types=1);

/**
 * Authenticated My List (Watch Later) Toggle Endpoint.
 *
 * Security Guardrails:
 * - POST only, returns JSON only with X-Content-Type-Options: nosniff
 * - Requires authenticated session (HTTP 403 if guest)
 * - Validates CSRF globalToken (HTTP 403 if missing/invalid)
 * - Strictly parameterized sqlDAL queries
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

require_once dirname(__DIR__, 3) . '/videos/configuration.php';

if (function_exists('enforceRateLimit')) {
    enforceRateLimit('custom_platform_mylist', 60, 60);
}

// Auth & CSRF checks strictly BEFORE try/catch
if (!class_exists('User') || !User::isLogged()) {
    _error_log('CustomPlatform mylist.json.php unauthorized access attempt', AVideoLog::$SECURITY);
    http_response_code(403);
    echo json_encode(['error' => true, 'msg' => 'Login required']);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['error' => true, 'msg' => 'Method not allowed']);
    exit;
}

if (!function_exists('isGlobalTokenValid') || !isGlobalTokenValid()) {
    _error_log('CustomPlatform mylist.json.php invalid CSRF token by user ' . User::getId(), AVideoLog::$SECURITY);
    http_response_code(403);
    echo json_encode(['error' => true, 'msg' => 'Invalid or missing CSRF token']);
    exit;
}

$response = ['error' => false, 'inList' => false, 'msg' => ''];

try {
    $videoId = (int) filter_input(INPUT_POST, 'videos_id', FILTER_SANITIZE_NUMBER_INT);
    if ($videoId <= 0) {
        throw new Exception('Invalid video ID');
    }

    $userId = (int) User::getId();

    // Ensure user has a Watch Later playlist
    $plId = 0;
    $plRes = sqlDAL::readSql(
        "SELECT id FROM playlists WHERE users_id = ? AND status = 'watch_later' LIMIT 1",
        'i',
        [$userId],
        true
    );
    if ($plRes) {
        $plRow = sqlDAL::fetchAssoc($plRes);
        if (is_array($plRow) && !empty($plRow['id'])) {
            $plId = (int) $plRow['id'];
        }
        sqlDAL::close($plRes);
    }

    if ($plId <= 0) {
        sqlDAL::writeSql(
            "INSERT INTO playlists (name, created, modified, users_id, status, showOnTV, showOnFirstPage) VALUES ('Watch Later', NOW(), NOW(), ?, 'watch_later', 0, 0)",
            'i',
            [$userId]
        );
        $newRes = sqlDAL::readSql(
            "SELECT id FROM playlists WHERE users_id = ? AND status = 'watch_later' ORDER BY id DESC LIMIT 1",
            'i',
            [$userId],
            true
        );
        if ($newRes) {
            $newRow = sqlDAL::fetchAssoc($newRes);
            if (is_array($newRow)) {
                $plId = (int) $newRow['id'];
            }
            sqlDAL::close($newRes);
        }
    }

    if ($plId <= 0) {
        throw new Exception('Could not resolve Watch Later list');
    }

    $exRes = sqlDAL::readSql(
        'SELECT 1 AS found FROM playlists_has_videos WHERE playlists_id = ? AND videos_id = ? LIMIT 1',
        'ii',
        [$plId, $videoId],
        true
    );
    $exists = $exRes && sqlDAL::fetchAssoc($exRes);
    if ($exRes) {
        sqlDAL::close($exRes);
    }

    if ($exists) {
        sqlDAL::writeSql(
            'DELETE FROM playlists_has_videos WHERE playlists_id = ? AND videos_id = ?',
            'ii',
            [$plId, $videoId]
        );
        $response['inList'] = false;
        $response['msg'] = 'Removed from My List';
    } else {
        sqlDAL::writeSql(
            'INSERT INTO playlists_has_videos (playlists_id, videos_id, `order`) VALUES (?, ?, 0)',
            'ii',
            [$plId, $videoId]
        );
        $response['inList'] = true;
        $response['msg'] = 'Added to My List';
    }
} catch (Throwable $th) {
    _error_log('CustomPlatform mylist error: ' . $th->getMessage(), AVideoLog::$ERROR);
    $response['error'] = true;
    $response['msg'] = 'Unable to update My List';
}

$encodedResponse = json_encode($response, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
// Safe JSON API response: Content-Type is application/json with X-Content-Type-Options: nosniff and JSON_HEX_* escaping.
// nosemgrep: php.lang.security.injection.echoed-request.echoed-request
echo $encodedResponse === false ? '{"error":true,"msg":"Encoding error"}' : $encodedResponse;
