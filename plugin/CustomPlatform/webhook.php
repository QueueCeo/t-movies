<?php
declare(strict_types=1);

/**
 * HMAC-SHA256 Verified Subscription Webhook Endpoint.
 *
 * Assigns or revokes the "Active Subscribers" AVideo User Group automatically
 * upon verified payment notifications from Mobile Money, Flutterwave, or Stripe.
 *
 * Required environment variable: PAYMENT_WEBHOOK_SECRET
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

const MAX_WEBHOOK_BODY_BYTES = 1048576; // 1 MB hard cap against unauthenticated OOM DoS
const MAX_WEBHOOK_AGE_SECONDS = 300;    // 5-minute replay freshness window

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > MAX_WEBHOOK_BODY_BYTES) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => 'Payload too large']);
    exit;
}

$secret = getenv('PAYMENT_WEBHOOK_SECRET');
if ($secret === false || trim($secret) === '') {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Webhook secret not configured']);
    exit;
}
$secret = trim($secret);

$rawBody = file_get_contents('php://input', false, null, 0, MAX_WEBHOOK_BODY_BYTES + 1);
if ($rawBody === false || $rawBody === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Empty payload']);
    exit;
}
if (strlen($rawBody) > MAX_WEBHOOK_BODY_BYTES) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => 'Payload too large']);
    exit;
}

/**
 * Verifies HMAC-SHA256 signature from Mobile Money, Flutterwave, or Stripe headers.
 */
$verifySignature = static function (string $payload, string $secretKey): bool {
    $expectedHex = hash_hmac('sha256', $payload, $secretKey);

    // 1. Standard hex HMAC-SHA256 header (optional "sha256=" prefix) with 5-minute replay window
    $sigHeader = $_SERVER['HTTP_X_WEBHOOK_SIGNATURE']
        ?? $_SERVER['HTTP_X_SIGNATURE_256']
        ?? $_SERVER['HTTP_X_FLW_SIGNATURE']
        ?? '';
    if (is_string($sigHeader) && trim($sigHeader) !== '') {
        $tsHeader = $_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] ?? '';
        if (is_string($tsHeader) && trim($tsHeader) !== '') {
            if (!ctype_digit(trim($tsHeader)) || abs(time() - (int) trim($tsHeader)) > MAX_WEBHOOK_AGE_SECONDS) {
                return false;
            }
        }
        $candidate = strtolower(trim($sigHeader));
        if (str_starts_with($candidate, 'sha256=')) {
            $candidate = substr($candidate, 7);
        }
        return hash_equals($expectedHex, $candidate);
    }

    // 2. Flutterwave v4 base64 HMAC-SHA256 header
    $flwV4 = $_SERVER['HTTP_FLUTTERWAVE_SIGNATURE'] ?? '';
    if (is_string($flwV4) && trim($flwV4) !== '') {
        $expectedB64 = base64_encode(hash_hmac('sha256', $payload, $secretKey, true));
        return hash_equals($expectedB64, trim($flwV4));
    }

    // 3. Stripe-Signature header format: "t=<timestamp>,v1=<hmac_sha256>" with 5-min replay window
    $stripeHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
    if (is_string($stripeHeader) && trim($stripeHeader) !== '') {
        $timestamp = null;
        $v1Signatures = [];
        foreach (explode(',', $stripeHeader) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2) {
                continue;
            }
            if ($kv[0] === 't') {
                $timestamp = $kv[1];
            } elseif ($kv[0] === 'v1') {
                $v1Signatures[] = strtolower($kv[1]);
            }
        }
        if ($timestamp !== null && ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= 300) {
            $signedPayload = $timestamp . '.' . $payload;
            $stripeExpected = hash_hmac('sha256', $signedPayload, $secretKey);
            foreach ($v1Signatures as $sig) {
                if (hash_equals($stripeExpected, $sig)) {
                    return true;
                }
            }
        }
        return false;
    }

    return false;
};

if (!$verifySignature($rawBody, $secret)) {
    error_log('CustomPlatform webhook rejected: invalid HMAC signature from ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Invalid HMAC-SHA256 signature']);
    exit;
}

$event = json_decode($rawBody, true);
if (!is_array($event)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid JSON body']);
    exit;
}

// Require explicit event/type field (never grant based on bare status alone)
$eventType = strtolower(trim((string) ($event['event'] ?? $event['type'] ?? '')));

$activateEvents = [
    'subscription.active',
    'payment.succeeded',
    'charge.completed',
    'charge.succeeded',
    'checkout.session.completed',
    'invoice.paid',
    'momo.paid',
];

$revokeEvents = [
    'subscription.cancelled',
    'subscription.canceled',
    'subscription.expired',
    'subscription.revoked',
    'customer.subscription.deleted',
    'invoice.payment_failed',
    'charge.refunded',
    'momo.failed',
];

$dataObj = is_array($event['data'] ?? null) ? $event['data'] : [];
$innerObj = is_array($dataObj['object'] ?? null) ? $dataObj['object'] : $dataObj;

$action = null;
if (in_array($eventType, $activateEvents, true)) {
    // Verify nested payment status is not failed/cancelled when provided
    $nestedStatus = strtolower(trim((string) ($innerObj['status'] ?? $innerObj['payment_status'] ?? '')));
    if ($nestedStatus !== '' && !in_array($nestedStatus, ['successful', 'succeeded', 'paid', 'complete', 'completed', 'active'], true)) {
        http_response_code(202);
        echo json_encode(['ok' => true, 'ignored' => true, 'reason' => 'non-successful payment status']);
        exit;
    }
    $action = 'grant';
} elseif (in_array($eventType, $revokeEvents, true)) {
    $action = 'revoke';
}

if ($action === null) {
    http_response_code(202);
    echo json_encode(['ok' => true, 'ignored' => true, 'reason' => 'unhandled event type']);
    exit;
}

$customerObj = is_array($innerObj['customer'] ?? null) ? $innerObj['customer'] : [];
$metaObj = is_array($innerObj['metadata'] ?? null) ? $innerObj['metadata'] : [];

$userId = (int) ($event['user_id'] ?? $metaObj['user_id'] ?? $innerObj['user_id'] ?? 0);
$email = trim((string) (
    $event['email']
    ?? $metaObj['email']
    ?? $customerObj['email']
    ?? $innerObj['customer_email']
    ?? ''
));

if ($userId <= 0 && $email === '') {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Payload missing user_id or email']);
    exit;
}

$dbHost = getenv('DB_HOST') ?: '';
$dbPort = (int) (getenv('DB_PORT') ?: 3306);
$dbUser = getenv('DB_USER') ?: '';
$dbPass = getenv('DB_PASS') ?: '';
$dbName = getenv('DB_NAME') ?: '';

if ($dbHost === '' || $dbUser === '' || $dbName === '') {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Database environment not configured']);
    exit;
}

try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $mysqli = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
    $mysqli->set_charset('utf8mb4');

    // Enforce timestamp freshness if provided in JSON payload
    $payloadTs = $event['timestamp'] ?? $event['created'] ?? null;
    if (is_int($payloadTs) || (is_string($payloadTs) && ctype_digit($payloadTs))) {
        if (abs(time() - (int) $payloadTs) > MAX_WEBHOOK_AGE_SECONDS) {
            $mysqli->close();
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Stale webhook timestamp']);
            exit;
        }
    }

    // Persistent idempotency table so duplicate webhook retries never double-extend subscriptions
    $mysqli->query(
        'CREATE TABLE IF NOT EXISTS custom_platform_webhook_events ('
        . 'event_id VARCHAR(128) NOT NULL PRIMARY KEY, '
        . 'event_type VARCHAR(64) NOT NULL, '
        . 'processed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );

    $rawEventId = (string) (
        $event['event_id']
        ?? $event['id']
        ?? $innerObj['tx_ref']
        ?? $innerObj['id']
        ?? hash('sha256', $rawBody)
    );
    $eventId = substr(trim($rawEventId), 0, 128);

    $idemCheck = $mysqli->prepare('SELECT 1 FROM custom_platform_webhook_events WHERE event_id = ? LIMIT 1');
    $idemCheck->bind_param('s', $eventId);
    $idemCheck->execute();
    $idemCheck->store_result();
    $alreadyProcessed = $idemCheck->num_rows > 0;
    $idemCheck->close();

    if ($alreadyProcessed) {
        $mysqli->close();
        http_response_code(200);
        echo json_encode(['ok' => true, 'duplicate' => true]);
        exit;
    }

    // Resolve active user strictly (reject ambiguous multi-row email matches)
    if ($userId > 0) {
        $uStmt = $mysqli->prepare("SELECT id FROM users WHERE id = ? AND status = 'a' LIMIT 1");
        $uStmt->bind_param('i', $userId);
        $uStmt->execute();
        $resolvedUserId = null;
        $uStmt->bind_result($resolvedUserId);
        $userFound = $uStmt->fetch();
        $uStmt->close();
    } else {
        $uStmt = $mysqli->prepare("SELECT id FROM users WHERE email = ? AND status = 'a' LIMIT 2");
        $uStmt->bind_param('s', $email);
        $uStmt->execute();
        $uResult = $uStmt->get_result();
        $matches = $uResult ? $uResult->fetch_all(MYSQLI_ASSOC) : [];
        $uStmt->close();
        if (count($matches) > 1) {
            $mysqli->close();
            http_response_code(409);
            echo json_encode(['ok' => false, 'error' => 'Ambiguous email match; supply user_id']);
            exit;
        }
        $userFound = count($matches) === 1;
        $resolvedUserId = $userFound ? (int) $matches[0]['id'] : null;
    }

    if (!$userFound || $resolvedUserId === null) {
        $mysqli->close();
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Active subscriber user not found']);
        exit;
    }

    // Ensure "Active Subscribers" user group exists
    $groupName = 'Active Subscribers';
    $gStmt = $mysqli->prepare('SELECT id FROM users_groups WHERE group_name = ? LIMIT 1');
    $gStmt->bind_param('s', $groupName);
    $gStmt->execute();
    $groupId = null;
    $gStmt->bind_result($groupId);
    $groupFound = $gStmt->fetch();
    $gStmt->close();

    if (!$groupFound || $groupId === null) {
        $createGrp = $mysqli->prepare('INSERT INTO users_groups (group_name, created, modified) VALUES (?, NOW(), NOW())');
        $createGrp->bind_param('s', $groupName);
        $createGrp->execute();
        $groupId = (int) $createGrp->insert_id;
        $createGrp->close();
    }

    if ($action === 'grant') {
        $check = $mysqli->prepare(
            'SELECT 1 FROM users_has_users_groups WHERE users_id = ? AND users_groups_id = ? LIMIT 1'
        );
        $check->bind_param('ii', $resolvedUserId, $groupId);
        $check->execute();
        $check->store_result();
        $alreadyMember = $check->num_rows > 0;
        $check->close();

        if (!$alreadyMember) {
            $ins = $mysqli->prepare(
                'INSERT INTO users_has_users_groups (users_id, users_groups_id) VALUES (?, ?)'
            );
            $ins->bind_param('ii', $resolvedUserId, $groupId);
            $ins->execute();
            $ins->close();
        }
    } else {
        $del = $mysqli->prepare(
            'DELETE FROM users_has_users_groups WHERE users_id = ? AND users_groups_id = ?'
        );
        $del->bind_param('ii', $resolvedUserId, $groupId);
        $del->execute();
        $del->close();
    }

    $idemIns = $mysqli->prepare(
        'INSERT IGNORE INTO custom_platform_webhook_events (event_id, event_type, processed_at) VALUES (?, ?, NOW())'
    );
    $idemIns->bind_param('ss', $eventId, $eventType);
    $idemIns->execute();
    $idemIns->close();

    $mysqli->close();

    // Clear stale AVideo file cache so access change takes effect immediately
    $cacheDir = dirname(__DIR__, 2) . '/videos/cache';
    if (is_dir($cacheDir)) {
        foreach (scandir($cacheDir) ?: [] as $item) {
            if ($item !== '.' && $item !== '..' && $item !== '.gitkeep') {
                $p = $cacheDir . '/' . $item;
                if (is_file($p)) {
                    @unlink($p);
                }
            }
        }
    }

    http_response_code(200);
    // Safe JSON API response: Content-Type is application/json with X-Content-Type-Options: nosniff and JSON_HEX_* escaping.
    // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
    echo json_encode([
        'ok' => true,
        'action' => $action,
        'user_id' => (int) $resolvedUserId,
        'group' => $groupName,
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    error_log('CustomPlatform webhook error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Internal server error']);
}
