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
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$secret = getenv('PAYMENT_WEBHOOK_SECRET');
if ($secret === false || trim($secret) === '') {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Webhook secret not configured']);
    exit;
}
$secret = trim($secret);

$rawBody = file_get_contents('php://input');
if ($rawBody === false || $rawBody === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Empty payload']);
    exit;
}

/**
 * Verifies HMAC-SHA256 signature from generic, Mobile Money, Flutterwave, or Stripe headers.
 */
$verifySignature = static function (string $payload, string $secretKey): bool {
    $expectedHex = hash_hmac('sha256', $payload, $secretKey);

    // 1. Standard X-Webhook-Signature / X-Signature-256 (optional "sha256=" prefix)
    $sigHeader = $_SERVER['HTTP_X_WEBHOOK_SIGNATURE']
        ?? $_SERVER['HTTP_X_SIGNATURE_256']
        ?? $_SERVER['HTTP_X_FLW_SIGNATURE']
        ?? '';
    if (is_string($sigHeader) && trim($sigHeader) !== '') {
        $candidate = strtolower(trim($sigHeader));
        if (str_starts_with($candidate, 'sha256=')) {
            $candidate = substr($candidate, 7);
        }
        return hash_equals($expectedHex, $candidate);
    }

    // 2. Stripe-Signature header format: "t=<timestamp>,v1=<hmac_sha256>"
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

// Normalize event type across Mobile Money, Flutterwave, and Stripe payloads
$eventType = strtolower(trim((string) (
    $event['event']
    ?? $event['type']
    ?? $event['status']
    ?? ''
)));

$activateEvents = [
    'subscription.active',
    'payment.succeeded',
    'charge.completed',
    'charge.succeeded',
    'checkout.session.completed',
    'invoice.paid',
    'momo.paid',
    'successful',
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
    'revoked',
];

$action = null;
if (in_array($eventType, $activateEvents, true)) {
    $action = 'grant';
} elseif (in_array($eventType, $revokeEvents, true)) {
    $action = 'revoke';
}

if ($action === null) {
    http_response_code(202);
    echo json_encode(['ok' => true, 'ignored' => true, 'event' => $eventType]);
    exit;
}

// Resolve user identifier (user_id or email) from flat or nested provider payload
$dataObj = is_array($event['data'] ?? null) ? $event['data'] : [];
$innerObj = is_array($dataObj['object'] ?? null) ? $dataObj['object'] : $dataObj;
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

// Load database connection strictly via AVideo configuration or environment variables
$dbHost = getenv('DB_HOST') ?: '';
$dbPort = (int) (getenv('DB_PORT') ?: 3306);
$dbUser = getenv('DB_USER') ?: '';
$dbPass = getenv('DB_PASS') ?: '';
$dbName = getenv('DB_NAME') ?: '';

if ($dbHost === '' || $dbUser === '' || $dbName === '') {
    $configFile = dirname(__DIR__, 2) . '/videos/configuration.php';
    if (is_readable($configFile)) {
        require_once $configFile;
        $dbHost = (string) ($mysqlHost ?? $dbHost);
        $dbPort = (int) ($mysqlPort ?? $dbPort);
        $dbUser = (string) ($mysqlUser ?? $dbUser);
        $dbPass = (string) ($mysqlPass ?? $dbPass);
        $dbName = (string) ($mysqlDatabase ?? $dbName);
    }
}

try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $mysqli = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
    $mysqli->set_charset('utf8mb4');

    // Look up user
    if ($userId > 0) {
        $uStmt = $mysqli->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
        $uStmt->bind_param('i', $userId);
    } else {
        $uStmt = $mysqli->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $uStmt->bind_param('s', $email);
    }
    $uStmt->execute();
    $resolvedUserId = null;
    $uStmt->bind_result($resolvedUserId);
    $userFound = $uStmt->fetch();
    $uStmt->close();

    if (!$userFound || $resolvedUserId === null) {
        $mysqli->close();
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Subscriber user not found']);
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

    $mysqli->close();

    http_response_code(200);
    echo json_encode([
        'ok' => true,
        'action' => $action,
        'user_id' => (int) $resolvedUserId,
        'group' => $groupName,
    ]);
} catch (Throwable $e) {
    error_log('CustomPlatform webhook error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Internal server error']);
}
