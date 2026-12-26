<?php
declare(strict_types=1);

/**
 * CLI-Only Mulla Webhook Registration & Egress IP Inspection Helper.
 *
 * Usage:
 *   php scripts/register_mulla_webhook.php --list
 *   php scripts/register_mulla_webhook.php --url=https://yourdomain.com/plugin/CustomPlatform/webhook.php
 *
 * Security:
 * - CLI-only (HTTP access returns 403).
 * - Reads MULLA_API_SECRET and MULLA_BASE_URL strictly from environment variables.
 * - NEVER writes any returned webhook secret into Git or repository files.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "CLI access only.\n";
    exit(1);
}

require_once dirname(__DIR__) . '/plugin/CustomPlatform/payments/MullaGateway.php';

$gateway = new MullaGateway();
if ($gateway->isProductionSandboxMismatch()) {
    fwrite(STDERR, "ERROR: MULLA_API_SECRET starts with sk_test_ while APP_ENV=production. Use a sk_live_ key in production.\n");
    exit(1);
}
if (!$gateway->isConfigured()) {
    fwrite(STDERR, "ERROR: MULLA_API_SECRET is missing or invalid. Export it in your shell or server deploy/.env first.\n");
    exit(1);
}

$args = array_slice($argv ?? [], 1);
$listMode = in_array('--list', $args, true);
$targetUrl = '';
foreach ($args as $arg) {
    if (str_starts_with($arg, '--url=')) {
        $targetUrl = trim(substr($arg, 6));
    }
}

if (!$listMode && $targetUrl === '') {
    echo "Usage:\n";
    echo "  php scripts/register_mulla_webhook.php --list\n";
    echo "  php scripts/register_mulla_webhook.php --url=https://yourdomain.com/plugin/CustomPlatform/webhook.php\n";
    exit(1);
}

if ($listMode) {
    $res = $gateway->listWebhooks();
    if (!$res['ok']) {
        fwrite(STDERR, "ERROR: GET /gateway/v1/webhooks failed (HTTP {$res['status']}).\n");
        exit(1);
    }
    $data = is_array($res['json']['data'] ?? null) ? $res['json']['data'] : $res['json'];
    $egressIps = $data['egress_ips'] ?? $res['json']['egress_ips'] ?? [];
    echo "[mulla] Host: {$gateway->getBaseUrlHost()} (key mode: {$gateway->getKeyMode()})\n";
    if (is_array($egressIps) && !empty($egressIps)) {
        echo '[mulla] Egress IPs (optional MULLA_ALLOWED_IPS): ' . implode(',', array_map('strval', $egressIps)) . "\n";
    }
    $webhooks = $data['webhooks'] ?? (is_array($data) ? $data : []);
    echo '[mulla] Webhooks response summary: ' . json_encode($webhooks, JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

if (!MullaGateway::isValidHttpsUrl($targetUrl)) {
    fwrite(STDERR, "ERROR: --url must be a valid https:// URL.\n");
    exit(1);
}

$res = $gateway->registerWebhook($targetUrl, ['charge.success', 'charge.failed']);
if (!$res['ok']) {
    fwrite(STDERR, "ERROR: POST /gateway/v1/webhooks failed (HTTP {$res['status']}).\n");
    exit(1);
}

$data = is_array($res['json']['data'] ?? null) ? $res['json']['data'] : $res['json'];
$returnedSecret = trim((string) ($data['secret'] ?? $data['webhook_secret'] ?? ''));

echo "[mulla] Webhook registered successfully for {$targetUrl}\n";
echo "[mulla] IMPORTANT: Save the returned signing secret directly into server deploy/.env as MULLA_WEBHOOK_SECRET=...\n";
echo "[mulla] NEVER commit deploy/.env or paste secrets into Git.\n";
if ($returnedSecret !== '') {
    echo "[mulla] Secret returned once (copy into server deploy/.env now): {$returnedSecret}\n";
} else {
    echo "[mulla] Response: " . json_encode($data, JSON_UNESCAPED_SLASHES) . "\n";
}
exit(0);
