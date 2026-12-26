<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/plans.php';
require_once __DIR__ . '/PaymentGatewayFactory.php';

/**
 * Shared Atomic Payment Fulfillment & Webhook Processor.
 *
 * Used by both plugin/CustomPlatform/webhook.php (live HTTP) and subscribe.php return verification,
 * plus testable with an injected PaymentGatewayInterface stub (zero production backdoors).
 */
class CustomPlatformWebhookProcessor
{
    public const MAX_WEBHOOK_AGE_SECONDS = 300;
    public const RATE_LIMIT_MAX = 60;
    public const RATE_LIMIT_WINDOW = 60;

    /**
     * Ensures required payment/subscription/stream/offline tables exist before starting a DB transaction.
     */
    public static function ensureSchema(mysqli $mysqli): void
    {
        $mysqli->query(
            "CREATE TABLE IF NOT EXISTS rate_limits ("
            . "ratelimit_key BINARY(32) NOT NULL PRIMARY KEY, "
            . "attempts INT NOT NULL DEFAULT 1, "
            . "expires_at DATETIME NOT NULL, "
            . "KEY rate_limits_expires_at (expires_at)"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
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
            . "plan_code VARCHAR(32) DEFAULT NULL, "
            . "max_devices INT(11) NOT NULL DEFAULT 1, "
            . "status VARCHAR(20) NOT NULL DEFAULT 'active', "
            . "expires_at DATETIME DEFAULT NULL, "
            . "notes VARCHAR(255) DEFAULT NULL, "
            . "updated_by INT(11) DEFAULT NULL, "
            . "updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, "
            . "KEY idx_cp_sub_expires (expires_at), "
            . "KEY idx_cp_sub_status_expires (status, expires_at)"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $mysqli->query(
            "CREATE TABLE IF NOT EXISTS custom_platform_orders ("
            . "tx_ref VARCHAR(128) NOT NULL PRIMARY KEY, "
            . "users_id INT(11) NOT NULL, "
            . "plan_code VARCHAR(32) NOT NULL, "
            . "expected_amount INT(11) NOT NULL, "
            . "fee_amount DECIMAL(12,2) DEFAULT NULL, "
            . "additional_fee DECIMAL(12,2) DEFAULT NULL, "
            . "net_amount DECIMAL(12,2) DEFAULT NULL, "
            . "currency VARCHAR(8) NOT NULL DEFAULT 'RWF', "
            . "provider VARCHAR(32) NOT NULL DEFAULT 'mulla', "
            . "provider_tx_id VARCHAR(128) DEFAULT NULL, "
            . "provider_reference VARCHAR(128) DEFAULT NULL, "
            . "checkout_id VARCHAR(128) DEFAULT NULL, "
            . "idempotency_key VARCHAR(64) DEFAULT NULL, "
            . "status VARCHAR(20) NOT NULL DEFAULT 'pending', "
            . "expires_at DATETIME DEFAULT NULL, "
            . "created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, "
            . "paid_at DATETIME DEFAULT NULL, "
            . "KEY idx_cp_orders_user (users_id, created_at), "
            . "KEY idx_cp_orders_status (status), "
            . "KEY idx_cp_orders_provider_tx (provider_tx_id), "
            . "KEY idx_cp_orders_provider_ref (provider_reference)"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $mysqli->query(
            "CREATE TABLE IF NOT EXISTS custom_platform_active_streams ("
            . "id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY, "
            . "users_id INT(11) NOT NULL, "
            . "device_id VARCHAR(64) NOT NULL, "
            . "device_label VARCHAR(80) NOT NULL DEFAULT 'Web Browser', "
            . "videos_id INT(11) NOT NULL DEFAULT 0, "
            . "started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, "
            . "last_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, "
            . "UNIQUE KEY uq_cp_stream_user_device (users_id, device_id), "
            . "KEY idx_cp_stream_user_seen (users_id, last_seen)"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $mysqli->query(
            "CREATE TABLE IF NOT EXISTS custom_platform_offline_keys ("
            . "users_id INT(11) NOT NULL, "
            . "videos_id INT(11) NOT NULL, "
            . "key_b64 VARCHAR(64) NOT NULL, "
            . "expires_at DATETIME NOT NULL, "
            . "created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, "
            . "PRIMARY KEY (users_id, videos_id), "
            . "KEY idx_cp_offline_exp (expires_at)"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        foreach ([
            ['custom_platform_webhook_events', 'provider', "ALTER TABLE custom_platform_webhook_events ADD COLUMN provider VARCHAR(64) NOT NULL DEFAULT 'webhook' AFTER event_id"],
            ['custom_platform_user_subscriptions', 'status', "ALTER TABLE custom_platform_user_subscriptions ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'active' AFTER users_id"],
            ['custom_platform_user_subscriptions', 'plan_code', "ALTER TABLE custom_platform_user_subscriptions ADD COLUMN plan_code VARCHAR(32) DEFAULT NULL AFTER users_id"],
            ['custom_platform_user_subscriptions', 'max_devices', "ALTER TABLE custom_platform_user_subscriptions ADD COLUMN max_devices INT(11) NOT NULL DEFAULT 1 AFTER plan_code"],
            ['custom_platform_orders', 'provider_reference', "ALTER TABLE custom_platform_orders ADD COLUMN provider_reference VARCHAR(128) DEFAULT NULL AFTER provider_tx_id"],
            ['custom_platform_orders', 'checkout_id', "ALTER TABLE custom_platform_orders ADD COLUMN checkout_id VARCHAR(128) DEFAULT NULL AFTER provider_reference"],
            ['custom_platform_orders', 'idempotency_key', "ALTER TABLE custom_platform_orders ADD COLUMN idempotency_key VARCHAR(64) DEFAULT NULL AFTER checkout_id"],
            ['custom_platform_orders', 'expires_at', "ALTER TABLE custom_platform_orders ADD COLUMN expires_at DATETIME DEFAULT NULL AFTER status"],
        ] as [$tbl, $col, $ddl]) {
            $chk = $mysqli->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $chk->bind_param('ss', $tbl, $col);
            $chk->execute();
            $cnt = 0;
            $chk->bind_result($cnt);
            $chk->fetch();
            $chk->close();
            if ($cnt === 0) {
                $mysqli->query($ddl);
            }
        }
    }

    /**
     * Processes a verified inbound webhook payload (Flutterwave v4/v3 or custom/Stripe HMAC).
     *
     * @return array{http_code:int,payload:array}
     */
    public static function handleWebhook(
        string $rawBody,
        array $serverHeaders,
        mysqli $mysqli,
        ?PaymentGatewayInterface $gateway = null,
        bool $skipRateLimit = false
    ): array {
        self::ensureSchema($mysqli);

        $clientIp = trim((string) ($serverHeaders['REMOTE_ADDR'] ?? 'unknown'));
        if (!$skipRateLimit) {
            $rlKey = hash('sha256', 'ratelimit_custom_platform_webhook_' . $clientIp, true);
            $rlStmt = $mysqli->prepare(
                'INSERT INTO rate_limits (ratelimit_key, attempts, expires_at) '
                . 'VALUES (?, LAST_INSERT_ID(1), DATE_ADD(NOW(), INTERVAL ? SECOND)) '
                . 'ON DUPLICATE KEY UPDATE '
                . 'attempts = IF(expires_at > NOW(), LAST_INSERT_ID(attempts + 1), LAST_INSERT_ID(1)), '
                . 'expires_at = IF(expires_at > NOW(), expires_at, DATE_ADD(NOW(), INTERVAL ? SECOND))'
            );
            $rlWin = self::RATE_LIMIT_WINDOW;
            $rlStmt->bind_param('sii', $rlKey, $rlWin, $rlWin);
            $rlStmt->execute();
            $rlAttempts = (int) $mysqli->insert_id;
            $rlStmt->close();
            if ($rlAttempts > self::RATE_LIMIT_MAX) {
                error_log('CustomPlatform webhook rate-limited client IP ' . $clientIp);
                return ['http_code' => 429, 'payload' => ['ok' => false, 'error' => 'Too many requests']];
            }
        }

        $gw = $gateway ?? PaymentGatewayFactory::create();
        $flwHashConfigured = trim((string) (getenv('FLW_SECRET_HASH') ?: '')) !== '';
        $mullaWebhookSecretConfigured = trim((string) (getenv('MULLA_WEBHOOK_SECRET') ?: '')) !== '';
        $customSecret = trim((string) (getenv('PAYMENT_WEBHOOK_SECRET') ?: ''));

        $isFlwRequest = !empty($serverHeaders['HTTP_FLUTTERWAVE_SIGNATURE']) || !empty($serverHeaders['HTTP_VERIF_HASH']);
        $xWebhookSig = trim((string) ($serverHeaders['HTTP_X_WEBHOOK_SIGNATURE'] ?? ''));
        $xWebhookTs = trim((string) ($serverHeaders['HTTP_X_WEBHOOK_TIMESTAMP'] ?? ''));
        $isLegacyCustomSig = ($xWebhookTs !== '' || str_starts_with(strtolower($xWebhookSig), 'sha256='));
        $isStripeOrCustom256 = !empty($serverHeaders['HTTP_STRIPE_SIGNATURE']) || !empty($serverHeaders['HTTP_X_SIGNATURE_256']);

        // 1. Mulla webhook path (x-webhook-signature HMAC-SHA512; primary provider when PAYMENT_PROVIDER=mulla)
        $routeToMulla = !$isFlwRequest && !$isStripeOrCustom256 && !$isLegacyCustomSig && (
            $gw->getProviderCode() === 'mulla'
            || ($xWebhookSig !== '' && $mullaWebhookSecretConfigured)
        );

        if ($routeToMulla) {
            $mullaGw = ($gw instanceof MullaGateway) ? $gw : new MullaGateway();
            if (!$mullaGw->isWebhookSecretConfigured()) {
                return ['http_code' => 503, 'payload' => ['ok' => false, 'error' => 'Mulla webhook secret not configured']];
            }
            if (!$mullaGw->isAllowedWebhookIp($clientIp)) {
                error_log('CustomPlatform webhook rejected: client IP not in MULLA_ALLOWED_IPS');
                return ['http_code' => 403, 'payload' => ['ok' => false, 'error' => 'Source IP not allowed']];
            }
            $mullaSig = $mullaGw->verifyWebhookSignature($rawBody, $serverHeaders);
            if (!$mullaSig['valid']) {
                error_log('CustomPlatform webhook rejected: invalid Mulla HMAC-SHA512 signature from ' . $clientIp);
                return ['http_code' => 401, 'payload' => ['ok' => false, 'error' => 'Invalid Mulla webhook signature']];
            }
            return self::handleMullaPayload($rawBody, $mysqli, $mullaGw);
        }

        // 2. Flutterwave v4/v3 webhook path (optional fallback)
        if ($isFlwRequest) {
            $flwGw = ($gw instanceof FlutterwaveGateway) ? $gw : PaymentGatewayFactory::create(null, 'flutterwave');
            if (!$flwHashConfigured && $gateway === null) {
                return ['http_code' => 503, 'payload' => ['ok' => false, 'error' => 'Webhook secret not configured']];
            }
            $flwSig = $flwGw->verifyWebhookSignature($rawBody, $serverHeaders);
            if (!$flwSig['valid']) {
                error_log('CustomPlatform webhook rejected: invalid Flutterwave signature from ' . $clientIp);
                return ['http_code' => 401, 'payload' => ['ok' => false, 'error' => 'Invalid Flutterwave signature']];
            }
            return self::handleFlutterwavePayload($rawBody, $flwSig['scheme'], $mysqli, $flwGw);
        }

        // 3. Custom HMAC-SHA256 / Stripe webhook path (mandatory 5-minute timestamp window)
        if ($customSecret === '') {
            return ['http_code' => 503, 'payload' => ['ok' => false, 'error' => 'Webhook secret not configured']];
        }

        $sigCheck = self::verifyCustomOrStripeSignature($rawBody, $serverHeaders, $customSecret);
        if (!$sigCheck['valid']) {
            error_log('CustomPlatform webhook rejected: invalid HMAC signature from ' . $clientIp);
            return ['http_code' => 401, 'payload' => ['ok' => false, 'error' => 'Invalid HMAC-SHA256 signature']];
        }

        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            return ['http_code' => 400, 'payload' => ['ok' => false, 'error' => 'Invalid JSON body']];
        }

        $effectiveTs = $sigCheck['timestamp'];
        if ($effectiveTs === null) {
            $payloadTs = $event['timestamp'] ?? $event['created'] ?? null;
            if (is_int($payloadTs)) {
                $effectiveTs = $payloadTs;
            } elseif (is_string($payloadTs) && ctype_digit(trim($payloadTs))) {
                $effectiveTs = (int) trim($payloadTs);
            }
        }
        if ($effectiveTs === null || abs(time() - $effectiveTs) > self::MAX_WEBHOOK_AGE_SECONDS) {
            error_log('CustomPlatform webhook rejected: missing or stale timestamp from ' . $clientIp);
            return ['http_code' => 401, 'payload' => ['ok' => false, 'error' => 'Missing or stale webhook timestamp']];
        }

        return self::handleGenericSignedEvent($event, $rawBody, $sigCheck['provider'], $mysqli);
    }

    /**
     * Handles verified Mulla HMAC-SHA512 webhook events (https://docs.mulla.app).
     * Performs mandatory server-to-server GET /gateway/v1/charges/{charge_id} verification
     * before granting any subscription access.
     *
     * @return array{http_code:int,payload:array}
     */
    private static function handleMullaPayload(
        string $rawBody,
        mysqli $mysqli,
        MullaGateway $gw
    ): array {
        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            return ['http_code' => 400, 'payload' => ['ok' => false, 'error' => 'Invalid JSON body']];
        }

        $eventType = strtolower(trim((string) ($event['event'] ?? $event['type'] ?? '')));
        $eventId = trim((string) ($event['event_id'] ?? $event['id'] ?? ''));
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];

        // 1. Test ping — acknowledge cleanly with zero DB mutation
        if ($eventType === 'webhook.test') {
            return ['http_code' => 200, 'payload' => ['ok' => true, 'event' => 'webhook.test']];
        }

        // 2. Non-subscription lifecycle events — acknowledge cleanly
        if (in_array($eventType, ['invoice.paid', 'payout.success', 'payout.failed'], true)) {
            return ['http_code' => 200, 'payload' => ['ok' => true, 'acknowledged' => true, 'event' => $eventType]];
        }

        $meta = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $orderRef = trim((string) ($meta['order_ref'] ?? ''));
        $chargeId = trim((string) ($data['charge'] ?? $data['charge_id'] ?? $data['id'] ?? ''));
        $providerRef = trim((string) ($data['reference'] ?? ''));

        // 3. Failed charge — mark matching pending order as failed without granting access
        if ($eventType === 'charge.failed') {
            $order = self::findOrderByAnyRef($mysqli, $orderRef, $chargeId, $providerRef);
            if ($order !== null && (string) ($order['status'] ?? '') === 'pending') {
                $upd = $mysqli->prepare("UPDATE custom_platform_orders SET status = 'failed' WHERE tx_ref = ? AND status = 'pending'");
                $txVal = (string) $order['tx_ref'];
                $upd->bind_param('s', $txVal);
                $upd->execute();
                $upd->close();
            }
            return ['http_code' => 200, 'payload' => ['ok' => true, 'action' => 'charge_failed_recorded']];
        }

        if ($eventType !== 'charge.success') {
            return ['http_code' => 200, 'payload' => ['ok' => true, 'ignored' => true, 'event' => $eventType]];
        }

        if ($chargeId === '') {
            return ['http_code' => 422, 'payload' => ['ok' => false, 'error' => 'Missing Mulla charge identifier']];
        }

        $order = self::findOrderByAnyRef($mysqli, $orderRef, $chargeId, $providerRef);
        if ($order === null) {
            return ['http_code' => 404, 'payload' => ['ok' => false, 'error' => 'Order not found']];
        }

        $resolvedTxRef = (string) $order['tx_ref'];
        $idempotencyEventId = $eventId !== ''
            ? substr('mulla_' . $eventId, 0, 128)
            : substr('mulla_chg_' . $chargeId, 0, 128);

        return self::verifyAndFulfillOrder(
            $mysqli,
            $gw,
            $resolvedTxRef,
            $chargeId,
            'mulla',
            'charge.success',
            $idempotencyEventId
        );
    }

    /**
     * Handles verified Flutterwave v4/v3 webhook events with mandatory server-to-server transaction verification.
     *
     * @return array{http_code:int,payload:array}
     */
    private static function handleFlutterwavePayload(
        string $rawBody,
        string $scheme,
        mysqli $mysqli,
        PaymentGatewayInterface $gw
    ): array {
        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            return ['http_code' => 400, 'payload' => ['ok' => false, 'error' => 'Invalid JSON body']];
        }

        $eventType = strtolower(trim((string) ($event['event'] ?? $event['type'] ?? '')));
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $txRef = trim((string) ($data['tx_ref'] ?? $data['reference'] ?? $event['tx_ref'] ?? ''));
        $providerTxId = trim((string) ($data['id'] ?? ''));

        $revokeEvents = [
            'charge.refunded',
            'refund.completed',
            'charge.dispute.created',
            'subscription.cancelled',
            'subscription.canceled',
        ];
        $grantEvents = [
            'charge.completed',
            'charge.succeeded',
            'payment.completed',
            'payment.succeeded',
        ];

        if (in_array($eventType, $revokeEvents, true)) {
            if ($txRef === '') {
                return ['http_code' => 422, 'payload' => ['ok' => false, 'error' => 'Missing tx_ref']];
            }
            $order = self::findOrderByTxRef($mysqli, $txRef);
            if ($order === null) {
                return ['http_code' => 404, 'payload' => ['ok' => false, 'error' => 'Order not found']];
            }
            $eventId = substr('flw_rev_' . ($event['id'] ?? $txRef . '_' . $eventType), 0, 128);
            return self::applyAtomicRevoke($mysqli, (int) $order['users_id'], $eventId, $scheme, $eventType, $txRef);
        }

        if (!in_array($eventType, $grantEvents, true)) {
            return ['http_code' => 202, 'payload' => ['ok' => true, 'ignored' => true, 'reason' => 'unhandled event type']];
        }

        if ($txRef === '') {
            return ['http_code' => 422, 'payload' => ['ok' => false, 'error' => 'Missing tx_ref']];
        }

        // MANDATORY anti-spoof / replay defense: look up server-side order + verify server-to-server with Flutterwave
        return self::verifyAndFulfillOrder($mysqli, $gw, $txRef, $providerTxId !== '' ? $providerTxId : null, $scheme, $eventType);
    }

    /**
     * Verifies a pending order server-to-server via the payment gateway and atomically grants subscription access.
     * Shared by both webhook.php and subscribe.php return URL verification.
     *
     * @return array{http_code:int,payload:array}
     */
    public static function verifyAndFulfillOrder(
        mysqli $mysqli,
        PaymentGatewayInterface $gw,
        string $txRef,
        ?string $providerTxId,
        string $providerLabel,
        string $eventType = 'charge.completed',
        ?string $explicitEventId = null
    ): array {
        self::ensureSchema($mysqli);

        $order = self::findOrderByAnyRef($mysqli, $txRef, (string) ($providerTxId ?? ''), $txRef);
        if ($order === null) {
            return ['http_code' => 404, 'payload' => ['ok' => false, 'error' => 'Order not found']];
        }

        $resolvedTxRef = (string) $order['tx_ref'];

        // Short-circuit cleanly if this order was already fulfilled (prevents duplicate calls)
        if ((string) ($order['status'] ?? '') === 'paid') {
            return ['http_code' => 200, 'payload' => ['ok' => true, 'duplicate' => true, 'tx_ref' => $resolvedTxRef]];
        }

        $plan = CustomPlatformPlans::get((string) $order['plan_code']);
        if ($plan === null) {
            return ['http_code' => 422, 'payload' => ['ok' => false, 'error' => 'Invalid plan on order']];
        }

        $effectiveTxId = trim((string) ($providerTxId ?? ''));
        if ($effectiveTxId === '' && !empty($order['provider_tx_id'])) {
            $effectiveTxId = trim((string) $order['provider_tx_id']);
        }

        $verified = $gw->verifyTransaction($resolvedTxRef, $effectiveTxId !== '' ? $effectiveTxId : null);
        if (!$verified['ok']) {
            if (!empty($verified['transient'])) {
                return ['http_code' => 503, 'payload' => ['ok' => false, 'transient' => true, 'error' => 'Upstream verification temporarily unavailable']];
            }
            return ['http_code' => 422, 'payload' => ['ok' => false, 'error' => 'Transaction not verified as successful']];
        }

        // Persist real gateway fee breakdown whenever returned (pending or terminal)
        $vFee = isset($verified['fee_amount']) && is_numeric($verified['fee_amount']) ? (float) $verified['fee_amount'] : null;
        $vAddFee = isset($verified['additional_fee']) && is_numeric($verified['additional_fee']) ? (float) $verified['additional_fee'] : null;
        $vNet = isset($verified['net_amount']) && is_numeric($verified['net_amount']) ? (float) $verified['net_amount'] : null;
        if ($vFee !== null || $vAddFee !== null || $vNet !== null) {
            try {
                $feeUpd = $mysqli->prepare(
                    'UPDATE custom_platform_orders SET fee_amount = COALESCE(?, fee_amount), additional_fee = COALESCE(?, additional_fee), net_amount = COALESCE(?, net_amount) WHERE tx_ref = ?'
                );
                $feeUpd->bind_param('ddds', $vFee, $vAddFee, $vNet, $resolvedTxRef);
                $feeUpd->execute();
                $feeUpd->close();
            } catch (Throwable $_) {
                // Non-fatal if older schema lacks fee columns
            }
        }

        $vStatus = strtoupper(trim((string) ($verified['status'] ?? '')));
        if (!$verified['verified']) {
            if ($vStatus === 'PENDING' || $vStatus === 'PROCESSING') {
                return ['http_code' => 202, 'payload' => ['ok' => true, 'pending' => true, 'status' => 'pending']];
            }
            if (in_array($vStatus, ['FAILED', 'EXPIRED', 'CANCELLED', 'CANCELED'], true)) {
                $fUpd = $mysqli->prepare("UPDATE custom_platform_orders SET status = 'failed' WHERE tx_ref = ? AND status = 'pending'");
                $fUpd->bind_param('s', $resolvedTxRef);
                $fUpd->execute();
                $fUpd->close();
            }
            return ['http_code' => 422, 'payload' => ['ok' => false, 'status' => strtolower($vStatus ?: 'failed'), 'error' => 'Transaction not verified as successful']];
        }

        $expectedCurrency = strtoupper((string) $order['currency']);
        $expectedAmount = (int) $order['expected_amount'];
        $verifiedCurrency = strtoupper((string) $verified['currency']);
        $verifiedAmount = (float) $verified['amount'];
        $verifiedRef = trim((string) ($verified['tx_ref'] ?? ''));
        $verifiedProviderRef = trim((string) ($verified['reference'] ?? ''));
        $verifiedTxId = trim((string) ($verified['transaction_id'] ?? ''));

        $storedProviderTxId = trim((string) ($order['provider_tx_id'] ?? ''));
        $storedProviderRef = trim((string) ($order['provider_reference'] ?? ''));

        $refMatches = ($verifiedRef !== '' && $verifiedRef === $resolvedTxRef)
            || ($storedProviderRef !== '' && $verifiedProviderRef !== '' && $verifiedProviderRef === $storedProviderRef);
        $chargeIdMatches = ($storedProviderTxId === '' || $verifiedTxId === '' || $verifiedTxId === $storedProviderTxId);

        if (!$refMatches || !$chargeIdMatches || $verifiedCurrency !== $expectedCurrency || $verifiedAmount < (float) $expectedAmount) {
            error_log('CustomPlatform payment mismatch rejected for order ' . $resolvedTxRef);
            return ['http_code' => 422, 'payload' => ['ok' => false, 'error' => 'Payment amount, currency, or reference mismatch']];
        }

        $eventId = $explicitEventId !== null && trim($explicitEventId) !== ''
            ? substr(trim($explicitEventId), 0, 128)
            : substr('order_' . $resolvedTxRef, 0, 128);

        return self::applyAtomicGrant(
            $mysqli,
            (int) $order['users_id'],
            $eventId,
            $providerLabel,
            $eventType,
            (string) $plan['code'],
            (int) $plan['duration_days'],
            (int) $plan['max_devices'],
            $resolvedTxRef,
            $verifiedTxId
        );
    }

    private static function handleGenericSignedEvent(
        array $event,
        string $rawBody,
        string $provider,
        mysqli $mysqli
    ): array {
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
                return ['http_code' => 202, 'payload' => ['ok' => true, 'ignored' => true, 'reason' => 'non-successful payment status']];
            }
            $action = 'grant';
        } elseif (in_array($eventType, $revokeEvents, true)) {
            $action = 'revoke';
        }

        if ($action === null) {
            return ['http_code' => 202, 'payload' => ['ok' => true, 'ignored' => true, 'reason' => 'unhandled event type']];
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
            return ['http_code' => 422, 'payload' => ['ok' => false, 'error' => 'Payload missing user_id or email']];
        }

        // Resolve active user strictly
        $resolvedUserId = null;
        if ($userId > 0) {
            $uStmt = $mysqli->prepare("SELECT id FROM users WHERE id = ? AND status = 'a' LIMIT 1");
            $uStmt->bind_param('i', $userId);
            $uStmt->execute();
            $uStmt->bind_result($resolvedUserId);
            $found = $uStmt->fetch();
            $uStmt->close();
            if (!$found) {
                $resolvedUserId = null;
            }
        } else {
            $uStmt = $mysqli->prepare("SELECT id FROM users WHERE email = ? AND status = 'a' LIMIT 2");
            $uStmt->bind_param('s', $email);
            $uStmt->execute();
            $uResult = $uStmt->get_result();
            $matches = $uResult ? $uResult->fetch_all(MYSQLI_ASSOC) : [];
            $uStmt->close();
            if (count($matches) > 1) {
                return ['http_code' => 409, 'payload' => ['ok' => false, 'error' => 'Ambiguous email match; supply user_id']];
            }
            $resolvedUserId = count($matches) === 1 ? (int) $matches[0]['id'] : null;
        }

        if ($resolvedUserId === null) {
            return ['http_code' => 404, 'payload' => ['ok' => false, 'error' => 'Active subscriber user not found']];
        }

        $rawEventId = (string) (
            $event['event_id']
            ?? $event['id']
            ?? $innerObj['tx_ref']
            ?? $innerObj['id']
            ?? hash('sha256', $rawBody)
        );
        $eventId = substr(trim($rawEventId), 0, 128);

        if ($action === 'revoke') {
            return self::applyAtomicRevoke($mysqli, $resolvedUserId, $eventId, $provider, $eventType, null);
        }

        // Resolve authoritative plan (default monthly if plan_code omitted on legacy signed hook)
        $planCodeRaw = strtolower(trim((string) ($event['plan_code'] ?? $metaObj['plan_code'] ?? '')));
        $plan = $planCodeRaw !== '' ? CustomPlatformPlans::get($planCodeRaw) : null;
        if ($plan !== null) {
            $planCode = $plan['code'];
            $durationDays = (int) $plan['duration_days'];
            $maxDevices = (int) $plan['max_devices'];
        } else {
            $rawDays = $event['duration_days'] ?? $metaObj['duration_days'] ?? $innerObj['duration_days'] ?? 30;
            $durationDays = (is_int($rawDays) || (is_string($rawDays) && ctype_digit(trim($rawDays)))) ? (int) $rawDays : 30;
            if ($durationDays < 1 || $durationDays > 366) {
                $durationDays = 30;
            }
            $planCode = $durationDays <= 1 ? 'daily' : ($durationDays <= 7 ? 'weekly' : 'monthly');
            $fallbackPlan = CustomPlatformPlans::get($planCode);
            $maxDevices = $fallbackPlan !== null ? (int) $fallbackPlan['max_devices'] : ($durationDays >= 30 ? 2 : 1);
        }

        return self::applyAtomicGrant(
            $mysqli,
            $resolvedUserId,
            $eventId,
            $provider,
            $eventType,
            $planCode,
            $durationDays,
            $maxDevices,
            null,
            null
        );
    }

    private static function applyAtomicGrant(
        mysqli $mysqli,
        int $userId,
        string $eventId,
        string $provider,
        string $eventType,
        string $planCode,
        int $durationDays,
        int $maxDevices,
        ?string $txRef,
        ?string $providerTxId
    ): array {
        $providerName = substr($provider, 0, 64);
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
                return ['http_code' => 200, 'payload' => ['ok' => true, 'duplicate' => true]];
            }
            $mysqli->rollback();
            throw $dupEx;
        }

        try {
            // Exactly-once order lock: prevents double-extension when BOTH webhook and return URL/polling run
            if ($txRef !== null && $txRef !== '') {
                $ordLock = $mysqli->prepare('SELECT status FROM custom_platform_orders WHERE tx_ref = ? LIMIT 1 FOR UPDATE');
                $ordLock->bind_param('s', $txRef);
                $ordLock->execute();
                $lockedStatus = null;
                $ordLock->bind_result($lockedStatus);
                $ordFound = $ordLock->fetch();
                $ordLock->close();
                if ($ordFound && (string) $lockedStatus === 'paid') {
                    $mysqli->commit();
                    return ['http_code' => 200, 'payload' => ['ok' => true, 'duplicate' => true, 'tx_ref' => $txRef]];
                }
            }

            $groupId = self::ensureActiveSubscribersGroup($mysqli);

            $check = $mysqli->prepare('SELECT 1 FROM users_has_users_groups WHERE users_id = ? AND users_groups_id = ? LIMIT 1');
            $check->bind_param('ii', $userId, $groupId);
            $check->execute();
            $check->store_result();
            $alreadyMember = $check->num_rows > 0;
            $check->close();

            if (!$alreadyMember) {
                $ins = $mysqli->prepare('INSERT INTO users_has_users_groups (users_id, users_groups_id) VALUES (?, ?)');
                $ins->bind_param('ii', $userId, $groupId);
                $ins->execute();
                $ins->close();
            }

            $noteText = substr("Payment grant ({$providerName}: {$planCode}, +{$durationDays}d, {$maxDevices} dev)", 0, 255);
            $subUpsert = $mysqli->prepare(
                "INSERT INTO custom_platform_user_subscriptions (users_id, plan_code, max_devices, status, expires_at, notes, updated_by, updated_at) "
                . "VALUES (?, ?, ?, 'active', DATE_ADD(NOW(), INTERVAL ? DAY), ?, NULL, NOW()) "
                . "ON DUPLICATE KEY UPDATE "
                . "plan_code = VALUES(plan_code), "
                . "max_devices = VALUES(max_devices), "
                . "status = 'active', "
                . "expires_at = DATE_ADD(GREATEST(COALESCE(expires_at, NOW()), NOW()), INTERVAL ? DAY), "
                . "notes = VALUES(notes), "
                . "updated_at = NOW()"
            );
            $subUpsert->bind_param('isiisi', $userId, $planCode, $maxDevices, $durationDays, $noteText, $durationDays);
            $subUpsert->execute();
            $subUpsert->close();

            if ($txRef !== null && $txRef !== '') {
                $ordUpd = $mysqli->prepare(
                    "UPDATE custom_platform_orders SET status = 'paid', provider_tx_id = ?, paid_at = NOW() WHERE tx_ref = ?"
                );
                $txIdVal = (string) ($providerTxId ?? '');
                $ordUpd->bind_param('ss', $txIdVal, $txRef);
                $ordUpd->execute();
                $ordUpd->close();
            }

            $expRead = $mysqli->prepare(
                'SELECT plan_code, max_devices, status, expires_at FROM custom_platform_user_subscriptions WHERE users_id = ? LIMIT 1'
            );
            $expRead->bind_param('i', $userId);
            $expRead->execute();
            $outPlan = null;
            $outMaxDev = 1;
            $outStatus = null;
            $outExp = null;
            $expRead->bind_result($outPlan, $outMaxDev, $outStatus, $outExp);
            $expRead->fetch();
            $expRead->close();

            $mysqli->commit();
            self::clearCache();

            return [
                'http_code' => 200,
                'payload' => [
                    'ok' => true,
                    'action' => 'grant',
                    'user_id' => $userId,
                    'group' => 'Active Subscribers',
                    'plan_code' => (string) ($outPlan ?? $planCode),
                    'max_devices' => (int) $outMaxDev,
                    'subscription_status' => (string) ($outStatus ?? 'active'),
                    'expires_at' => (string) ($outExp ?? ''),
                ],
            ];
        } catch (Throwable $e) {
            $mysqli->rollback();
            throw $e;
        }
    }

    private static function applyAtomicRevoke(
        mysqli $mysqli,
        int $userId,
        string $eventId,
        string $provider,
        string $eventType,
        ?string $txRef
    ): array {
        $providerName = substr($provider, 0, 64);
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
                return ['http_code' => 200, 'payload' => ['ok' => true, 'duplicate' => true]];
            }
            $mysqli->rollback();
            throw $dupEx;
        }

        try {
            // Exactly-once order lock: prevents double-extension when BOTH webhook and return URL/polling run
            if ($txRef !== null && $txRef !== '') {
                $ordLock = $mysqli->prepare('SELECT status FROM custom_platform_orders WHERE tx_ref = ? LIMIT 1 FOR UPDATE');
                $ordLock->bind_param('s', $txRef);
                $ordLock->execute();
                $lockedStatus = null;
                $ordLock->bind_result($lockedStatus);
                $ordFound = $ordLock->fetch();
                $ordLock->close();
                if ($ordFound && (string) $lockedStatus === 'paid') {
                    $mysqli->commit();
                    return ['http_code' => 200, 'payload' => ['ok' => true, 'duplicate' => true, 'tx_ref' => $txRef]];
                }
            }

            $groupId = self::ensureActiveSubscribersGroup($mysqli);
            $del = $mysqli->prepare('DELETE FROM users_has_users_groups WHERE users_id = ? AND users_groups_id = ?');
            $del->bind_param('ii', $userId, $groupId);
            $del->execute();
            $del->close();

            $noteText = substr("Payment revoke ({$providerName}: {$eventType})", 0, 255);
            $subRevoke = $mysqli->prepare(
                "INSERT INTO custom_platform_user_subscriptions (users_id, plan_code, max_devices, status, expires_at, notes, updated_by, updated_at) "
                . "VALUES (?, NULL, 1, 'revoked', NOW(), ?, NULL, NOW()) "
                . "ON DUPLICATE KEY UPDATE status = 'revoked', expires_at = NOW(), notes = VALUES(notes), updated_at = NOW()"
            );
            $subRevoke->bind_param('is', $userId, $noteText);
            $subRevoke->execute();
            $subRevoke->close();

            // Clear active streams & offline vault keys immediately on revoke/refund/chargeback
            $clrStreams = $mysqli->prepare('DELETE FROM custom_platform_active_streams WHERE users_id = ?');
            $clrStreams->bind_param('i', $userId);
            $clrStreams->execute();
            $clrStreams->close();

            $clrKeys = $mysqli->prepare('DELETE FROM custom_platform_offline_keys WHERE users_id = ?');
            $clrKeys->bind_param('i', $userId);
            $clrKeys->execute();
            $clrKeys->close();

            if ($txRef !== null && $txRef !== '') {
                $ordUpd = $mysqli->prepare("UPDATE custom_platform_orders SET status = 'revoked' WHERE tx_ref = ?");
                $ordUpd->bind_param('s', $txRef);
                $ordUpd->execute();
                $ordUpd->close();
            }

            $mysqli->commit();
            self::clearCache();

            return [
                'http_code' => 200,
                'payload' => [
                    'ok' => true,
                    'action' => 'revoke',
                    'user_id' => $userId,
                    'group' => 'Active Subscribers',
                    'subscription_status' => 'revoked',
                ],
            ];
        } catch (Throwable $e) {
            $mysqli->rollback();
            throw $e;
        }
    }

    private static function findOrderByTxRef(mysqli $mysqli, string $txRef): ?array
    {
        $st = $mysqli->prepare(
            'SELECT tx_ref, users_id, plan_code, expected_amount, currency, provider, provider_tx_id, provider_reference, checkout_id, idempotency_key, status, expires_at '
            . 'FROM custom_platform_orders WHERE tx_ref = ? LIMIT 1'
        );
        $st->bind_param('s', $txRef);
        $st->execute();
        $res = $st->get_result();
        $row = $res ? $res->fetch_assoc() : null;
        $st->close();
        return is_array($row) ? $row : null;
    }

    public static function findOrderByAnyRef(
        mysqli $mysqli,
        string $txRef,
        string $providerTxId = '',
        string $providerReference = ''
    ): ?array {
        if ($txRef !== '') {
            $byTx = self::findOrderByTxRef($mysqli, $txRef);
            if ($byTx !== null) {
                return $byTx;
            }
        }
        if ($providerTxId !== '') {
            $st = $mysqli->prepare(
                'SELECT tx_ref, users_id, plan_code, expected_amount, currency, provider, provider_tx_id, provider_reference, checkout_id, idempotency_key, status, expires_at '
                . 'FROM custom_platform_orders WHERE provider_tx_id = ? LIMIT 1'
            );
            $st->bind_param('s', $providerTxId);
            $st->execute();
            $res = $st->get_result();
            $row = $res ? $res->fetch_assoc() : null;
            $st->close();
            if (is_array($row)) {
                return $row;
            }
        }
        if ($providerReference !== '') {
            $st = $mysqli->prepare(
                'SELECT tx_ref, users_id, plan_code, expected_amount, currency, provider, provider_tx_id, provider_reference, checkout_id, idempotency_key, status, expires_at '
                . 'FROM custom_platform_orders WHERE provider_reference = ? LIMIT 1'
            );
            $st->bind_param('s', $providerReference);
            $st->execute();
            $res = $st->get_result();
            $row = $res ? $res->fetch_assoc() : null;
            $st->close();
            if (is_array($row)) {
                return $row;
            }
        }
        return null;
    }

    private static function ensureActiveSubscribersGroup(mysqli $mysqli): int
    {
        $groupName = 'Active Subscribers';
        $gStmt = $mysqli->prepare('SELECT id FROM users_groups WHERE group_name = ? LIMIT 1');
        $gStmt->bind_param('s', $groupName);
        $gStmt->execute();
        $groupId = null;
        $gStmt->bind_result($groupId);
        $found = $gStmt->fetch();
        $gStmt->close();

        if ($found && $groupId !== null) {
            return (int) $groupId;
        }
        $create = $mysqli->prepare('INSERT INTO users_groups (group_name, created, modified) VALUES (?, NOW(), NOW())');
        $create->bind_param('s', $groupName);
        $create->execute();
        $newId = (int) $create->insert_id;
        $create->close();
        return $newId;
    }

    /**
     * @return array{valid:bool,provider:string,timestamp:?int}
     */
    private static function verifyCustomOrStripeSignature(string $payload, array $headers, string $secretKey): array
    {
        $expectedHex = hash_hmac('sha256', $payload, $secretKey);

        $sigHeader = $headers['HTTP_X_WEBHOOK_SIGNATURE']
            ?? $headers['HTTP_X_SIGNATURE_256']
            ?? '';
        if (is_string($sigHeader) && trim($sigHeader) !== '') {
            $tsHeader = trim((string) ($headers['HTTP_X_WEBHOOK_TIMESTAMP'] ?? ''));
            $ts = ($tsHeader !== '' && ctype_digit($tsHeader)) ? (int) $tsHeader : null;
            $candidate = strtolower(trim($sigHeader));
            if (str_starts_with($candidate, 'sha256=')) {
                $candidate = substr($candidate, 7);
            }
            $valid = hash_equals($expectedHex, $candidate);
            if (!$valid && $ts !== null) {
                $valid = hash_equals(hash_hmac('sha256', $ts . '.' . $payload, $secretKey), $candidate);
            }
            return ['valid' => $valid, 'provider' => 'mobile_money', 'timestamp' => $ts];
        }

        $stripeHeader = $headers['HTTP_STRIPE_SIGNATURE'] ?? '';
        if (is_string($stripeHeader) && trim($stripeHeader) !== '') {
            $timestamp = null;
            $v1Sigs = [];
            foreach (explode(',', $stripeHeader) as $part) {
                $kv = explode('=', trim($part), 2);
                if (count($kv) !== 2) {
                    continue;
                }
                if ($kv[0] === 't' && ctype_digit($kv[1])) {
                    $timestamp = (int) $kv[1];
                } elseif ($kv[0] === 'v1') {
                    $v1Sigs[] = strtolower($kv[1]);
                }
            }
            if ($timestamp !== null) {
                $stripeExpected = hash_hmac('sha256', $timestamp . '.' . $payload, $secretKey);
                foreach ($v1Sigs as $sig) {
                    if (hash_equals($stripeExpected, $sig)) {
                        return ['valid' => true, 'provider' => 'stripe', 'timestamp' => $timestamp];
                    }
                }
            }
            return ['valid' => false, 'provider' => 'stripe', 'timestamp' => $timestamp];
        }

        return ['valid' => false, 'provider' => 'unknown', 'timestamp' => null];
    }

    private static function clearCache(): void
    {
        $cacheDir = dirname(__DIR__, 3) . '/videos/cache';
        if (!is_dir($cacheDir)) {
            return;
        }
        foreach (scandir($cacheDir) ?: [] as $item) {
            if ($item !== '.' && $item !== '..' && $item !== '.gitkeep') {
                $p = $cacheDir . '/' . $item;
                if (is_file($p)) {
                    @unlink($p);
                }
            }
        }
    }
}
