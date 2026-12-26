<?php
declare(strict_types=1);

/**
 * Payment Webhook Endpoint (/plugin/CustomPlatform/webhook.php).
 *
 * Supports:
 * - Mulla (`x-webhook-signature` HMAC-SHA512 hex) with mandatory server-to-server order + charge verification.
 * - Flutterwave v4 (`flutterwave-signature` base64 HMAC-SHA256) & v3 (`verif-hash`) with
 *   mandatory server-to-server order + transaction verification.
 * - Custom HMAC-SHA256 (`X-Webhook-Signature` / `X-Signature-256`) & Stripe (`Stripe-Signature`)
 *   with mandatory 5-minute timestamp freshness window.
 * - Atomic per-IP rate limiting (60 req/60s) and atomic DB transaction idempotency.
 */

require_once __DIR__ . '/payments/WebhookProcessor.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

const MAX_WEBHOOK_BODY_BYTES = 1048576;

function cp_webhook_send(array $payload, int $code = 200): void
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
    cp_webhook_send(['ok' => false, 'error' => 'Method not allowed'], 405);
}

$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > MAX_WEBHOOK_BODY_BYTES) {
    cp_webhook_send(['ok' => false, 'error' => 'Payload too large'], 413);
}

$hasAnySecret = trim((string) (getenv('MULLA_WEBHOOK_SECRET') ?: '')) !== ''
    || trim((string) (getenv('PAYMENT_WEBHOOK_SECRET') ?: '')) !== ''
    || trim((string) (getenv('FLW_SECRET_HASH') ?: '')) !== '';
if (!$hasAnySecret) {
    cp_webhook_send(['ok' => false, 'error' => 'Webhook secret not configured'], 503);
}

$rawBody = file_get_contents('php://input', false, null, 0, MAX_WEBHOOK_BODY_BYTES + 1);
if ($rawBody === false || $rawBody === '') {
    cp_webhook_send(['ok' => false, 'error' => 'Empty payload'], 400);
}
if (strlen($rawBody) > MAX_WEBHOOK_BODY_BYTES) {
    cp_webhook_send(['ok' => false, 'error' => 'Payload too large'], 413);
}

$dbHost = getenv('DB_HOST') ?: '';
$dbPort = (int) (getenv('DB_PORT') ?: 3306);
$dbUser = getenv('DB_USER') ?: '';
$dbPass = getenv('DB_PASS') ?: '';
$dbName = getenv('DB_NAME') ?: '';

if ($dbHost === '' || $dbUser === '' || $dbName === '') {
    cp_webhook_send(['ok' => false, 'error' => 'Database environment not configured'], 503);
}

try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $mysqli = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
    $mysqli->set_charset('utf8mb4');

    $result = CustomPlatformWebhookProcessor::handleWebhook($rawBody, $_SERVER, $mysqli);
    $mysqli->close();
    cp_webhook_send($result['payload'], (int) $result['http_code']);
} catch (Throwable $e) {
    if (isset($mysqli) && $mysqli instanceof mysqli) {
        try {
            $mysqli->close();
        } catch (Throwable $_) {
            // ignore close error
        }
    }
    error_log('CustomPlatform webhook error: ' . $e->getMessage());
    cp_webhook_send(['ok' => false, 'error' => 'Internal server error'], 500);
}
