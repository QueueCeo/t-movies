<?php
declare(strict_types=1);

/**
 * HMAC-SHA256 Verified Subscription Webhook Endpoint.
 *
 * Security & Integrity Guarantees:
 * - Rate-limited per client IP via atomic DB counter (60 req / 60s -> HTTP 429).
 * - Fails closed (HTTP 503) if PAYMENT_WEBHOOK_SECRET is unset; HTTP 401 on invalid HMAC.
 * - Mandatory 5-minute timestamp freshness window across ALL signature schemes (missing or stale -> HTTP 401).
 * - Single atomic DB transaction: inserts event_id FIRST into custom_platform_webhook_events
 *   (duplicate PK 1062 -> HTTP 200 idempotent no-op, zero race condition).
 * - On grant: updates Active Subscribers group AND sets custom_platform_user_subscriptions
 *   status='active' & expires_at = DATE_ADD(GREATEST(COALESCE(expires_at, NOW()), NOW()), INTERVAL ? DAY).
 * - On revoke/refund/chargeback: sets status='revoked', expires_at=NOW(), removes from Active Subscribers.
 * - Never logs raw secrets, signatures, tokens, or account PII.
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

const MAX_WEBHOOK_BODY_BYTES = 1048576; // 1 MB hard cap against unauthenticated OOM DoS
const MAX_WEBHOOK_AGE_SECONDS = 300;    // Mandatory 5-minute replay freshness window
const WEBHOOK_RATE_LIMIT_MAX = 60;      // Max 60 requests / 60s per client IP
const WEBHOOK_RATE_LIMIT_WINDOW = 60;

function cp_webhook_json(array $payload, int $code = 200): void
{
    http_response_code($code);
    $json = json_encode($payload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
    // Safe JSON API response: Content-Type is application/json with X-Content-Type-Options: nosniff and JSON_HEX_* escaping.
    // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
    echo $json === false ? '{"ok":false,"error":"Encoding error"}' : $json;
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    cp_webhook_json(['ok' => false, 'error' => 'Method not allowed'], 405);
}

$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > MAX_WEBHOOK_BODY_BYTES) {
    cp_webhook_json(['ok' => false, 'error' => 'Payload too large'], 413);
}

$secret = getenv('PAYMENT_WEBHOOK_SECRET');
if ($secret === false || trim($secret) === '') {
    cp_webhook_json(['ok' => false, 'error' => 'Webhook secret not configured'], 503);
}
$secret = trim($secret);

$rawBody = file_get_contents('php://input', false, null, 0, MAX_WEBHOOK_BODY_BYTES + 1);
if ($rawBody === false || $rawBody === '') {
    cp_webhook_json(['ok' => false, 'error' => 'Empty payload'], 400);
}
if (strlen($rawBody) > MAX_WEBHOOK_BODY_BYTES) {
    cp_webhook_json(['ok' => false, 'error' => 'Payload too large'], 413);
}

/**
 * Verifies HMAC-SHA256 signature AND extracts the provider name + timestamp.
 *
 * @return array{valid:bool,provider:string,timestamp:?int}
 */
$verifySignature = static function (string $payload, string $secretKey): array {
    $expectedHex = hash_hmac('sha256', $payload, $secretKey);

    // 1. Standard hex HMAC-SHA256 header (optional "sha256=" prefix)
    $sigHeader = $_SERVER['HTTP_X_WEBHOOK_SIGNATURE']
        ?? $_SERVER['HTTP_X_SIGNATURE_256']
        ?? $_SERVER['HTTP_X_FLW_SIGNATURE']
        ?? '';
    if (is_string($sigHeader) && trim($sigHeader) !== '') {
        $provider = !empty($_SERVER['HTTP_X_FLW_SIGNATURE']) ? 'flutterwave' : 'mobile_money';
        $tsHeader = trim((string) ($_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] ?? ''));
        $ts = ($tsHeader !== '' && ctype_digit($tsHeader)) ? (int) $tsHeader : null;
        $candidate = strtolower(trim($sigHeader));
        if (str_starts_with($candidate, 'sha256=')) {
            $candidate = substr($candidate, 7);
        }
        // Accept signature over either raw payload or "<timestamp>.<payload>"
        $valid = hash_equals($expectedHex, $candidate);
        if (!$valid && $ts !== null) {
            $tsSigned = hash_hmac('sha256', $ts . '.' . $payload, $secretKey);
            $valid = hash_equals($tsSigned, $candidate);
        }
        return ['valid' => $valid, 'provider' => $provider, 'timestamp' => $ts];
    }

    // 2. Flutterwave v4 base64 HMAC-SHA256 header
    $flwV4 = $_SERVER['HTTP_FLUTTERWAVE_SIGNATURE'] ?? '';
    if (is_string($flwV4) && trim($flwV4) !== '') {
        $tsHeader = trim((string) ($_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] ?? ''));
        $ts = ($tsHeader !== '' && ctype_digit($tsHeader)) ? (int) $tsHeader : null;
        $expectedB64 = base64_encode(hash_hmac('sha256', $payload, $secretKey, true));
        return [
            'valid' => hash_equals($expectedB64, trim($flwV4)),
            'provider' => 'flutterwave',
            'timestamp' => $ts,
        ];
    }

    // 3. Stripe-Signature header format: "t=<timestamp>,v1=<hmac_sha256>"
    $stripeHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
    if (is_string($stripeHeader) && trim($stripeHeader) !== '') {
        $timestamp = null;
        $v1Signatures = [];
        foreach (explode(',', $stripeHeader) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2) {
                continue;
            }
            if ($kv[0] === 't' && ctype_digit($kv[1])) {
                $timestamp = (int) $kv[1];
            } elseif ($kv[0] === 'v1') {
                $v1Signatures[] = strtolower($kv[1]);
            }
        }
        if ($timestamp !== null) {
            $stripeExpected = hash_hmac('sha256', $timestamp . '.' . $payload, $secretKey);
            foreach ($v1Signatures as $sig) {
                if (hash_equals($stripeExpected, $sig)) {
                    return ['valid' => true, 'provider' => 'stripe', 'timestamp' => $timestamp];
                }
            }
        }
        return ['valid' => false, 'provider' => 'stripe', 'timestamp' => $timestamp];
    }

    return ['valid' => false, 'provider' => 'unknown', 'timestamp' => null];
};

$dbHost = getenv('DB_HOST') ?: '';
$dbPort = (int) (getenv('DB_PORT') ?: 3306);
$dbUser = getenv('DB_USER') ?: '';
$dbPass = getenv('DB_PASS') ?: '';
$dbName = getenv('DB_NAME') ?: '';

if ($dbHost === '' || $dbUser === '' || $dbName === '') {
    cp_webhook_json(['ok' => false, 'error' => 'Database environment not configured'], 503);
}

$sigResult = $verifySignature($rawBody, $secret);
$clientIp = trim((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));

try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $mysqli = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
    $mysqli->set_charset('utf8mb4');

    // Enforce atomic per-IP rate limit (60 req / 60s) using AVideo's rate_limits table (created if absent)
    $mysqli->query(
        'CREATE TABLE IF NOT EXISTS rate_limits ('
        . 'ratelimit_key BINARY(32) NOT NULL PRIMARY KEY, '
        . 'attempts INT NOT NULL DEFAULT 1, '
        . 'expires_at DATETIME NOT NULL, '
        . 'KEY rate_limits_expires_at (expires_at)'
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    $rlKey = hash('sha256', 'ratelimit_custom_platform_webhook_' . $clientIp, true);
    $rlStmt = $mysqli->prepare(
        'INSERT INTO rate_limits (ratelimit_key, attempts, expires_at) '
        . 'VALUES (?, LAST_INSERT_ID(1), DATE_ADD(NOW(), INTERVAL ? SECOND)) '
        . 'ON DUPLICATE KEY UPDATE '
        . 'attempts = IF(expires_at > NOW(), LAST_INSERT_ID(attempts + 1), LAST_INSERT_ID(1)), '
        . 'expires_at = IF(expires_at > NOW(), expires_at, DATE_ADD(NOW(), INTERVAL ? SECOND))'
    );
    $rlWin = WEBHOOK_RATE_LIMIT_WINDOW;
    $rlStmt->bind_param('sii', $rlKey, $rlWin, $rlWin);
    $rlStmt->execute();
    $rlAttempts = (int) $mysqli->insert_id;
    $rlStmt->close();

    if ($rlAttempts > WEBHOOK_RATE_LIMIT_MAX) {
        $mysqli->close();
        error_log('CustomPlatform webhook rate-limited client IP ' . $clientIp);
        cp_webhook_json(['ok' => false, 'error' => 'Too many requests'], 429);
    }

    if (!$sigResult['valid']) {
        $mysqli->close();
        error_log('CustomPlatform webhook rejected: invalid HMAC signature from ' . $clientIp);
        cp_webhook_json(['ok' => false, 'error' => 'Invalid HMAC-SHA256 signature'], 401);
    }

    $event = json_decode($rawBody, true);
    if (!is_array($event)) {
        $mysqli->close();
        cp_webhook_json(['ok' => false, 'error' => 'Invalid JSON body'], 400);
    }

    // Mandatory 5-minute timestamp freshness check across ALL signature schemes
    $effectiveTs = $sigResult['timestamp'];
    if ($effectiveTs === null) {
        $payloadTs = $event['timestamp'] ?? $event['created'] ?? null;
        if (is_int($payloadTs)) {
            $effectiveTs = $payloadTs;
        } elseif (is_string($payloadTs) && ctype_digit(trim($payloadTs))) {
            $effectiveTs = (int) trim($payloadTs);
        }
    }
    if ($effectiveTs === null || abs(time() - $effectiveTs) > MAX_WEBHOOK_AGE_SECONDS) {
        $mysqli->close();
        error_log('CustomPlatform webhook rejected: missing or stale timestamp from ' . $clientIp);
        cp_webhook_json(['ok' => false, 'error' => 'Missing or stale webhook timestamp'], 401);
    }

    // Require explicit event/type field (never grant based on bare status alone)
    $eventType = strtolower(trim((string) ($event['event'] ?? $event['type'] ?? '')));

    $activateEvents = [
        'subscription.active',
        'subscription.renewed',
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
        'charge.dispute.created',
        'payment.refunded',
        'payment.chargeback',
        'momo.failed',
    ];

    $dataObj = is_array($event['data'] ?? null) ? $event['data'] : [];
    $innerObj = is_array($dataObj['object'] ?? null) ? $dataObj['object'] : $dataObj;

    $action = null;
    if (in_array($eventType, $activateEvents, true)) {
        $nestedStatus = strtolower(trim((string) ($innerObj['status'] ?? $innerObj['payment_status'] ?? '')));
        if ($nestedStatus !== '' && !in_array($nestedStatus, ['successful', 'succeeded', 'paid', 'complete', 'completed', 'active'], true)) {
            $mysqli->close();
            cp_webhook_json(['ok' => true, 'ignored' => true, 'reason' => 'non-successful payment status'], 202);
        }
        $action = 'grant';
    } elseif (in_array($eventType, $revokeEvents, true)) {
        $action = 'revoke';
    }

    if ($action === null) {
        $mysqli->close();
        cp_webhook_json(['ok' => true, 'ignored' => true, 'reason' => 'unhandled event type'], 202);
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
        $mysqli->close();
        cp_webhook_json(['ok' => false, 'error' => 'Payload missing user_id or email'], 422);
    }

    // Validated duration_days allowlist (1..366, default 30)
    $rawDays = $event['duration_days'] ?? $metaObj['duration_days'] ?? $innerObj['duration_days'] ?? 30;
    $durationDays = (is_int($rawDays) || (is_string($rawDays) && ctype_digit(trim($rawDays))))
        ? (int) $rawDays
        : 30;
    if ($durationDays < 1 || $durationDays > 366) {
        $durationDays = 30;
    }

    // Ensure idempotency & subscription tables exist (DDL before starting transaction)
    $mysqli->query(
        "CREATE TABLE IF NOT EXISTS custom_platform_webhook_events ("
        . "event_id VARCHAR(128) NOT NULL PRIMARY KEY, "
        . "provider VARCHAR(64) NOT NULL DEFAULT 'webhook', "
        . "event_type VARCHAR(64) NOT NULL, "
        . "processed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, "
        . "KEY idx_cp_webhook_processed (processed_at)"
        . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    $mysqli->query(
        "CREATE TABLE IF NOT EXISTS custom_platform_user_subscriptions ("
        . "users_id INT(11) NOT NULL PRIMARY KEY, "
        . "status VARCHAR(20) NOT NULL DEFAULT 'active', "
        . "expires_at DATETIME DEFAULT NULL, "
        . "notes VARCHAR(255) DEFAULT NULL, "
        . "updated_by INT(11) DEFAULT NULL, "
        . "updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, "
        . "KEY idx_cp_sub_expires (expires_at), "
        . "KEY idx_cp_sub_status_expires (status, expires_at)"
        . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    // Ensure upgraded columns exist before transaction
    $colChk1 = $mysqli->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'custom_platform_webhook_events' AND COLUMN_NAME = 'provider'");
    if ($colChk1 && (int) ($colChk1->fetch_row()[0] ?? 0) === 0) {
        $mysqli->query("ALTER TABLE custom_platform_webhook_events ADD COLUMN provider VARCHAR(64) NOT NULL DEFAULT 'webhook' AFTER event_id");
    }
    $colChk2 = $mysqli->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'custom_platform_user_subscriptions' AND COLUMN_NAME = 'status'");
    if ($colChk2 && (int) ($colChk2->fetch_row()[0] ?? 0) === 0) {
        $mysqli->query("ALTER TABLE custom_platform_user_subscriptions ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'active' AFTER users_id");
    }

    $rawEventId = (string) (
        $event['event_id']
        ?? $event['id']
        ?? $innerObj['tx_ref']
        ?? $innerObj['id']
        ?? hash('sha256', $rawBody)
    );
    $eventId = substr(trim($rawEventId), 0, 128);
    $providerName = substr($sigResult['provider'], 0, 64);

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
            cp_webhook_json(['ok' => false, 'error' => 'Ambiguous email match; supply user_id'], 409);
        }
        $userFound = count($matches) === 1;
        $resolvedUserId = $userFound ? (int) $matches[0]['id'] : null;
    }

    if (!$userFound || $resolvedUserId === null) {
        $mysqli->close();
        cp_webhook_json(['ok' => false, 'error' => 'Active subscriber user not found'], 404);
    }

    // Begin single atomic transaction: claim event_id FIRST (PK insert) to eliminate duplicate race conditions
    $mysqli->begin_transaction();

    try {
        $idemIns = $mysqli->prepare(
            'INSERT INTO custom_platform_webhook_events (event_id, provider, event_type, processed_at) VALUES (?, ?, ?, NOW())'
        );
        $idemIns->bind_param('sss', $eventId, $providerName, $eventType);
        $idemIns->execute();
        $idemIns->close();
    } catch (mysqli_sql_exception $dupEx) {
        if ((int) $dupEx->getCode() === 1062) {
            $mysqli->rollback();
            $mysqli->close();
            cp_webhook_json(['ok' => true, 'duplicate' => true], 200);
        }
        throw $dupEx;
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

    $expiresAtOut = null;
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

        // Extend atomically from GREATEST(COALESCE(expires_at, NOW()), NOW()) + duration_days
        $noteText = substr("Webhook grant ({$providerName}: {$eventType}, +{$durationDays}d)", 0, 255);
        $subUpsert = $mysqli->prepare(
            "INSERT INTO custom_platform_user_subscriptions (users_id, status, expires_at, notes, updated_by, updated_at) "
            . "VALUES (?, 'active', DATE_ADD(NOW(), INTERVAL ? DAY), ?, NULL, NOW()) "
            . "ON DUPLICATE KEY UPDATE "
            . "status = 'active', "
            . "expires_at = DATE_ADD(GREATEST(COALESCE(expires_at, NOW()), NOW()), INTERVAL ? DAY), "
            . "notes = VALUES(notes), "
            . "updated_at = NOW()"
        );
        $subUpsert->bind_param('iisi', $resolvedUserId, $durationDays, $noteText, $durationDays);
        $subUpsert->execute();
        $subUpsert->close();
    } else {
        $del = $mysqli->prepare(
            'DELETE FROM users_has_users_groups WHERE users_id = ? AND users_groups_id = ?'
        );
        $del->bind_param('ii', $resolvedUserId, $groupId);
        $del->execute();
        $del->close();

        $noteText = substr("Webhook revoke ({$providerName}: {$eventType})", 0, 255);
        $subRevoke = $mysqli->prepare(
            "INSERT INTO custom_platform_user_subscriptions (users_id, status, expires_at, notes, updated_by, updated_at) "
            . "VALUES (?, 'revoked', NOW(), ?, NULL, NOW()) "
            . "ON DUPLICATE KEY UPDATE "
            . "status = 'revoked', "
            . "expires_at = NOW(), "
            . "notes = VALUES(notes), "
            . "updated_at = NOW()"
        );
        $subRevoke->bind_param('is', $resolvedUserId, $noteText);
        $subRevoke->execute();
        $subRevoke->close();
    }

    $expRead = $mysqli->prepare('SELECT status, expires_at FROM custom_platform_user_subscriptions WHERE users_id = ? LIMIT 1');
    $expRead->bind_param('i', $resolvedUserId);
    $expRead->execute();
    $subStatusOut = null;
    $expRead->bind_result($subStatusOut, $expiresAtOut);
    $expRead->fetch();
    $expRead->close();

    $mysqli->commit();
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

    cp_webhook_json([
        'ok' => true,
        'action' => $action,
        'user_id' => (int) $resolvedUserId,
        'group' => $groupName,
        'subscription_status' => (string) ($subStatusOut ?? ''),
        'expires_at' => (string) ($expiresAtOut ?? ''),
    ], 200);
} catch (Throwable $e) {
    if (isset($mysqli) && $mysqli instanceof mysqli) {
        try {
            $mysqli->rollback();
        } catch (Throwable $_) {
            // ignore rollback error
        }
        try {
            $mysqli->close();
        } catch (Throwable $_) {
            // ignore close error
        }
    }
    error_log('CustomPlatform webhook error: ' . $e->getMessage());
    cp_webhook_json(['ok' => false, 'error' => 'Internal server error'], 500);
}
