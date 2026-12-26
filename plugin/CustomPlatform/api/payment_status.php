<?php
declare(strict_types=1);

/**
 * Authenticated Pending Payment Status Polling Endpoint (/plugin/CustomPlatform/api/payment_status.php).
 *
 * Strictly scoped to the logged-in user's own pending order (WHERE users_id = ? AND tx_ref = ?).
 * Calls MullaGateway/PaymentGateway::verifyTransaction() server-side via the shared atomic
 * fulfillment helper so localhost & delayed-webhook flows confirm smoothly without double-granting.
 */

require_once dirname(__DIR__, 3) . '/videos/configuration.php';
require_once dirname(__DIR__) . '/config/plans.php';
require_once dirname(__DIR__) . '/Objects/VideoMeta.php';
require_once dirname(__DIR__) . '/payments/PaymentGatewayFactory.php';
require_once dirname(__DIR__) . '/payments/WebhookProcessor.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, no-cache, must-revalidate');

if (function_exists('enforceRateLimit')) {
    enforceRateLimit('custom_platform_pay_status', 60, 60);
}

function cp_ps_send(array $payload, int $code = 200): void
{
    http_response_code($code);
    $json = json_encode($payload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
    // Safe JSON API response with nosniff + JSON_HEX_* escaping
    // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
    echo $json === false ? '{"ok":false}' : $json;
    exit;
}

if (!class_exists('User') || !User::isLogged()) {
    cp_ps_send(['ok' => false, 'error' => 'Sign in required'], 401);
}

$userId = (int) User::getId();
$txRef = trim((string) (filter_input(INPUT_GET, 'tx_ref', FILTER_DEFAULT) ?? ''));
if ($txRef === '' || preg_match('/^[a-zA-Z0-9_-]{6,128}$/', $txRef) !== 1) {
    cp_ps_send(['ok' => false, 'error' => 'Invalid order reference'], 400);
}

CustomPlatformVideoMeta::ensureTables();

$res = sqlDAL::readSql(
    'SELECT tx_ref, users_id, plan_code, expected_amount, fee_amount, additional_fee, net_amount, currency, provider, provider_tx_id, provider_reference, status, expires_at, created_at '
    . 'FROM custom_platform_orders WHERE users_id = ? AND tx_ref = ? LIMIT 1',
    'is',
    [$userId, $txRef],
    true
);
$order = $res ? sqlDAL::fetchAssoc($res) : null;
if ($res) {
    sqlDAL::close($res);
}

if (!is_array($order)) {
    cp_ps_send(['ok' => false, 'error' => 'Order not found'], 404);
}

$planCode = strtolower(trim((string) ($order['plan_code'] ?? '')));
$planObj = CustomPlatformPlans::get($planCode);
$planName = is_array($planObj) ? (string) ($planObj['name'] ?? ucfirst($planCode) . ' Pass') : 'Subscription Pass';
$maxDevices = is_array($planObj) ? (int) ($planObj['max_devices'] ?? 1) : 1;
$orderBaseAmount = (int) ($order['expected_amount'] ?? ($planObj['price'] ?? 0));
$orderCurrency = strtoupper(trim((string) ($order['currency'] ?? 'RWF'))) ?: 'RWF';
$previewPricing = MullaGateway::calculateDisplayPricing($orderBaseAmount, $orderCurrency);

$buildOrderPricing = static function (array $ordRow, bool $emitLogs) use ($orderBaseAmount, $orderCurrency, $previewPricing, $txRef): array {
    return MullaGateway::reconcileChargeAmounts(
        $orderBaseAmount,
        MullaGateway::parseNullableFloat($ordRow['fee_amount'] ?? null),
        MullaGateway::parseNullableFloat($ordRow['additional_fee'] ?? null),
        MullaGateway::parseNullableFloat($ordRow['net_amount'] ?? null),
        $previewPricing,
        $txRef,
        $orderCurrency,
        $emitLogs
    );
};

$currentStatus = strtolower(trim((string) ($order['status'] ?? 'pending')));
if ($currentStatus === 'paid') {
    cp_ps_send([
        'ok' => true,
        'status' => 'paid',
        'active' => true,
        'plan_code' => $planCode,
        'plan_name' => $planName,
        'max_devices' => $maxDevices,
        'pricing' => $buildOrderPricing($order, false),
        'expires_in_sec' => 0,
    ], 200);
}

// Compute remaining validity against the 10-minute Mulla checkout/charge window
$expiresTs = !empty($order['expires_at'])
    ? strtotime((string) $order['expires_at'])
    : (strtotime((string) ($order['created_at'] ?? 'now')) + 600);
$remainingSec = max(0, (int) ($expiresTs !== false ? ($expiresTs - time()) : 0));

if (in_array($currentStatus, ['failed', 'revoked', 'expired', 'cancelled'], true)) {
    cp_ps_send([
        'ok' => true,
        'status' => $currentStatus,
        'active' => false,
        'plan_code' => $planCode,
        'plan_name' => $planName,
        'pricing' => $buildOrderPricing($order, false),
        'expires_in_sec' => 0,
    ], 200);
}

if ($remainingSec <= 0) {
    sqlDAL::writeSql(
        "UPDATE custom_platform_orders SET status = 'expired' WHERE users_id = ? AND tx_ref = ? AND status = 'pending'",
        'is',
        [$userId, $txRef]
    );
    cp_ps_send([
        'ok' => true,
        'status' => 'expired',
        'active' => false,
        'expires_in_sec' => 0,
    ], 200);
}

$providerCode = strtolower(trim((string) ($order['provider'] ?? PaymentGatewayFactory::activeProviderCode())));
$gateway = PaymentGatewayFactory::create(null, $providerCode);
if (!$gateway->isConfigured()) {
    cp_ps_send([
        'ok' => true,
        'status' => 'pending',
        'active' => false,
        'expires_in_sec' => $remainingSec,
    ], 200);
}

$dbHost = getenv('DB_HOST') ?: '';
$dbPort = (int) (getenv('DB_PORT') ?: 3306);
$dbUser = getenv('DB_USER') ?: '';
$dbPass = getenv('DB_PASS') ?: '';
$dbName = getenv('DB_NAME') ?: '';

if ($dbHost === '' || $dbUser === '' || $dbName === '') {
    cp_ps_send(['ok' => false, 'error' => 'Database configuration unavailable'], 503);
}

try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $mysqli = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
    $mysqli->set_charset('utf8mb4');
    $providerTxId = trim((string) ($order['provider_tx_id'] ?? ''));
    $verifyRes = CustomPlatformWebhookProcessor::verifyAndFulfillOrder(
        $mysqli,
        $gateway,
        $txRef,
        $providerTxId !== '' ? $providerTxId : null,
        $providerCode . '_poll',
        'charge.success'
    );

    // Reload updated fee breakdown columns persisted during verifyAndFulfillOrder()
    $freshRow = $order;
    $frStmt = $mysqli->prepare('SELECT fee_amount, additional_fee, net_amount FROM custom_platform_orders WHERE users_id = ? AND tx_ref = ? LIMIT 1');
    $frStmt->bind_param('is', $userId, $txRef);
    $frStmt->execute();
    $frRes = $frStmt->get_result();
    if ($frRes && ($r = $frRes->fetch_assoc())) {
        $freshRow = array_merge($order, $r);
    }
    $frStmt->close();
    $mysqli->close();

    $reconciledPricing = $buildOrderPricing($freshRow, true);

    if ($verifyRes['http_code'] === 200 && !empty($verifyRes['payload']['ok'])) {
        if (class_exists('User') && method_exists('User', 'updateSessionInfo')) {
            try {
                User::updateSessionInfo();
            } catch (Throwable $_) {
                // Non-fatal: catalog.php & stream.php read live MariaDB subscription state directly
            }
        }
        cp_ps_send([
            'ok' => true,
            'status' => 'paid',
            'active' => true,
            'plan_code' => $planCode,
            'plan_name' => $planName,
            'max_devices' => $maxDevices,
            'pricing' => $reconciledPricing,
            'expires_in_sec' => 0,
        ], 200);
    }

    if ($verifyRes['http_code'] === 202 || !empty($verifyRes['payload']['pending'])) {
        cp_ps_send([
            'ok' => true,
            'status' => 'pending',
            'active' => false,
            'plan_code' => $planCode,
            'plan_name' => $planName,
            'pricing' => $reconciledPricing,
            'expires_in_sec' => $remainingSec,
        ], 200);
    }

    $reportedStatus = strtolower(trim((string) ($verifyRes['payload']['status'] ?? 'pending')));
    if (in_array($reportedStatus, ['failed', 'expired', 'cancelled', 'canceled'], true)) {
        cp_ps_send([
            'ok' => true,
            'status' => $reportedStatus === 'expired' ? 'expired' : 'failed',
            'active' => false,
            'plan_code' => $planCode,
            'plan_name' => $planName,
            'pricing' => $reconciledPricing,
            'expires_in_sec' => 0,
        ], 200);
    }

    cp_ps_send([
        'ok' => true,
        'status' => 'pending',
        'active' => false,
        'plan_code' => $planCode,
        'plan_name' => $planName,
        'pricing' => $reconciledPricing,
        'expires_in_sec' => $remainingSec,
    ], 200);
} catch (Throwable $e) {
    _error_log('CustomPlatform payment_status poll error: ' . $e->getMessage(), AVideoLog::$ERROR);
    cp_ps_send([
        'ok' => true,
        'status' => 'pending',
        'active' => false,
        'expires_in_sec' => $remainingSec,
    ], 200);
}
