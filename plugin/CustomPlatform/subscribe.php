<?php
declare(strict_types=1);

/**
 * Branded Queue Movies Subscription, Locked-Amount Mulla Mobile Money Push Checkout
 * (MTN MoMo + Airtel Money) with Optional Hosted / Flutterwave Fallback,
 * Live Pending Polling, and Active Device Slot Management (/plugin/CustomPlatform/subscribe.php).
 */

require_once dirname(__DIR__, 2) . '/videos/configuration.php';
require_once __DIR__ . '/config/plans.php';
require_once __DIR__ . '/Objects/VideoMeta.php';
require_once __DIR__ . '/CustomPlatform.php';
require_once __DIR__ . '/payments/PaymentGatewayFactory.php';
require_once __DIR__ . '/payments/WebhookProcessor.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

CustomPlatformVideoMeta::ensureTables();

$brand = CustomPlatform::loadBrandConfig();
$appName = trim((string) ($brand['app_name'] ?? 'Queue Movies'));
$rootUrl = rtrim((string) ($global['webSiteRootURL'] ?? '/'), '/') . '/';
$plans = CustomPlatformPlans::all();
$gateway = PaymentGatewayFactory::create();
$providerCode = $gateway->getProviderCode();
$isMulla = ($gateway instanceof MullaGateway);
$isFlutterwave = ($providerCode === 'flutterwave');
$checkoutMode = $isMulla ? $gateway->getCheckoutMode() : 'hosted';
$isOnsitePush = ($isMulla && $checkoutMode === 'onsite');
$gatewayReady = $gateway->isConfigured();

$isLoggedIn = class_exists('User') && User::isLogged();
$userId = $isLoggedIn ? (int) User::getId() : 0;
$userName = $isLoggedIn ? trim(strip_tags((string) User::getNameIdentification())) : '';
$userEmail = $isLoggedIn && method_exists('User', 'getEmail_') ? trim((string) User::getEmail_()) : '';
$isAdmin = $isLoggedIn && User::isAdmin();
$currentDeviceId = CustomPlatformVideoMeta::resolveDeviceId(true);

// Strict same-origin relative redirect sanitizer (prevents open redirects)
$sanitizeRedirect = static function (string $raw): string {
    $val = trim($raw);
    if ($val === '' || strlen($val) > 256 || preg_match('/[\x00-\x1F\x7F\\\\]/', $val)) {
        return '/';
    }
    if (!str_starts_with($val, '/') || str_starts_with($val, '//')) {
        return '/';
    }
    if (preg_match('#^/[a-zA-Z0-9._~/?&=%+\-#@:]*$#', $val) !== 1) {
        return '/';
    }
    if (preg_match('#^/(signUp|plugin/CustomPlatform/signup\.php|logoff)\b#i', $val) === 1) {
        return '/';
    }
    return $val;
};

$rawRedirect = (string) (
    filter_input(INPUT_POST, 'redirectUri', FILTER_DEFAULT)
    ?? filter_input(INPUT_GET, 'redirectUri', FILTER_DEFAULT)
    ?? '/'
);
$safeRedirectUri = $sanitizeRedirect($rawRedirect);
$startWatchingHref = rtrim($rootUrl, '/') . $safeRedirectUri;

$rawRequestedPlan = strtolower(trim((string) (filter_input(INPUT_GET, 'plan', FILTER_DEFAULT) ?? '')));
$requestedPlanObj = ($rawRequestedPlan !== '' && isset($plans[$rawRequestedPlan])) ? $plans[$rawRequestedPlan] : null;
$requestedPlanCode = is_array($requestedPlanObj) ? (string) $requestedPlanObj['code'] : '';

// Build safe relative return path back to subscribe.php preserving ?plan=... and ?redirectUri=...
$buildReturnToSubscribe = static function (string $planCode) use ($safeRedirectUri): string {
    $qs = [];
    if ($planCode !== '') {
        $qs['plan'] = $planCode;
    }
    if ($safeRedirectUri !== '' && $safeRedirectUri !== '/') {
        $qs['redirectUri'] = $safeRedirectUri;
    }
    return '/plugin/CustomPlatform/subscribe.php' . (!empty($qs) ? ('?' . http_build_query($qs)) : '');
};
$guestReturnPath = $buildReturnToSubscribe($requestedPlanCode);
$guestSignUpUrl = $rootUrl . 'signUp?redirectUri=' . rawurlencode($guestReturnPath);
$guestSignInUrl = $rootUrl . 'user?redirectUri=' . rawurlencode($guestReturnPath);

$flashType = '';
$flashMsg = '';
$pendingOrder = null;

// Preserve user's selected plan / provider / phone across inline POST validation errors or ?plan= return
$activeFormPlanCode = $isLoggedIn ? $requestedPlanCode : '';
$activeFormProvider = 'MTN_RW';
$activeFormPhone = '';

$planPricing = [];
$feePreviewConfigured = true;
foreach ($plans as $pCodeKey => $pCfg) {
    $calc = $isMulla
        ? MullaGateway::calculateDisplayPricing((int) $pCfg['price'], (string) $pCfg['currency'])
        : [
            'base' => (int) $pCfg['price'],
            'fee' => 0.0,
            'total' => (float) $pCfg['price'],
            'bearer' => 'merchant',
            'percent' => 0.0,
            'percent_label' => '0',
            'fixed' => 0.0,
            'rounding' => 'ceil',
            'fee_configured' => true,
            'base_label' => CustomPlatformPlans::formatAmount((int) $pCfg['price'], (string) $pCfg['currency']),
            'fee_label' => CustomPlatformPlans::formatAmount(0, (string) $pCfg['currency']),
            'total_label' => CustomPlatformPlans::formatAmount((int) $pCfg['price'], (string) $pCfg['currency']),
            'breakdown_text' => CustomPlatformPlans::formatAmount((int) $pCfg['price'], (string) $pCfg['currency']) . ' pass',
        ];
    $planPricing[$pCodeKey] = $calc;
    if (empty($calc['fee_configured'])) {
        $feePreviewConfigured = false;
    }
}

$loadOrderView = static function (array $row, bool $emitLogs = false) use ($plans, $planPricing): array {
    $txRef = (string) ($row['tx_ref'] ?? '');
    $pCode = strtolower(trim((string) ($row['plan_code'] ?? 'daily')));
    $planObj = $plans[$pCode] ?? CustomPlatformPlans::get($pCode);
    $baseAmt = (int) ($row['expected_amount'] ?? ($planObj['price'] ?? 0));
    $cur = strtoupper(trim((string) ($row['currency'] ?? ($planObj['currency'] ?? 'RWF')))) ?: 'RWF';
    $preview = $planPricing[$pCode] ?? MullaGateway::calculateDisplayPricing($baseAmt, $cur);
    $reconciled = MullaGateway::reconcileChargeAmounts(
        $baseAmt,
        MullaGateway::parseNullableFloat($row['fee_amount'] ?? null),
        MullaGateway::parseNullableFloat($row['additional_fee'] ?? null),
        MullaGateway::parseNullableFloat($row['net_amount'] ?? null),
        $preview,
        $txRef,
        $cur,
        $emitLogs
    );

    $expTs = !empty($row['expires_at'])
        ? strtotime((string) $row['expires_at'])
        : (strtotime((string) ($row['created_at'] ?? 'now')) + 600);
    $remaining = max(0, (int) (($expTs !== false ? $expTs : (time() + 600)) - time()));
    $sessMeta = (isset($_SESSION['qm_pending_meta'][$txRef]) && is_array($_SESSION['qm_pending_meta'][$txRef]))
        ? $_SESSION['qm_pending_meta'][$txRef]
        : [];
    $netCode = strtoupper(trim((string) ($sessMeta['provider'] ?? '')));
    $netLabel = $netCode === 'AIRTEL_RW'
        ? 'Airtel Money'
        : ($netCode === 'MTN_RW' ? 'MTN MoMo' : 'Mobile Money');
    $maskedPhone = trim((string) ($sessMeta['masked_phone'] ?? ''));

    return [
        'tx_ref' => $txRef,
        'plan_code' => $pCode,
        'plan_name' => is_array($planObj) ? (string) ($planObj['name'] ?? ucfirst($pCode) . ' Pass') : ucfirst($pCode) . ' Pass',
        'amount' => $baseAmt,
        'currency' => $cur,
        'pricing' => $reconciled,
        'reference' => trim((string) ($row['provider_reference'] ?? '')),
        'masked_phone' => $maskedPhone,
        'network_label' => $netLabel,
        'expires_in_sec' => $remaining,
    ];
};

// Handle CSRF-protected POST actions (start_checkout, cancel_pending, disconnect_device)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    // Strictly lock checkout & state changes behind a real authenticated account (zero anonymous orders or API calls)
    if (!$isLoggedIn || $userId <= 0) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        // Safe JSON error response with nosniff
        // nosemgrep: php.lang.security.injection.echoed-request.echoed-request
        echo json_encode([
            'ok' => false,
            'error' => 'Account sign-in required before starting payment.',
            'sign_up_url' => $guestSignUpUrl,
            'sign_in_url' => $guestSignInUrl,
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if (!function_exists('isGlobalTokenValid') || !isGlobalTokenValid()) {
        http_response_code(403);
        $flashType = 'error';
        $flashMsg = 'Security token expired. Please refresh the page and try again.';
    } else {
        $postAction = trim((string) (filter_input(INPUT_POST, 'sub_action', FILTER_DEFAULT) ?? ''));

        if ($postAction === 'disconnect_device') {
            $targetDevice = trim((string) (filter_input(INPUT_POST, 'device_id', FILTER_DEFAULT) ?? ''));
            if (CustomPlatformVideoMeta::disconnectDevice($userId, $targetDevice)) {
                $flashType = 'success';
                $flashMsg = 'Device disconnected. That streaming slot is now free.';
            } else {
                $flashType = 'error';
                $flashMsg = 'Unable to disconnect device.';
            }
        } elseif ($postAction === 'cancel_pending') {
            $cancelTx = trim((string) (filter_input(INPUT_POST, 'tx_ref', FILTER_DEFAULT) ?? ''));
            if ($cancelTx !== '' && preg_match('/^[a-zA-Z0-9_-]{6,128}$/', $cancelTx) === 1) {
                sqlDAL::writeSql(
                    "UPDATE custom_platform_orders SET status = 'cancelled' WHERE users_id = ? AND tx_ref = ? AND status = 'pending'",
                    'is',
                    [$userId, $cancelTx]
                );
                if (isset($_SESSION['qm_pending_meta'][$cancelTx])) {
                    unset($_SESSION['qm_pending_meta'][$cancelTx]);
                }
                $flashType = 'info';
                $flashMsg = 'Previous payment request cancelled. You can choose a plan or enter a new number below.';
            }
        } elseif ($postAction === 'start_checkout') {
            if (function_exists('enforceRateLimit')) {
                enforceRateLimit('custom_platform_checkout', 15, 60);
            }

            // Strictly accept ONLY plan_code, provider, phone_number — ignore any client amount/duration/devices
            $planCode = strtolower(trim((string) (filter_input(INPUT_POST, 'plan_code', FILTER_DEFAULT) ?? '')));
            $rawProv = strtoupper(trim((string) (
                filter_input(INPUT_POST, 'provider', FILTER_DEFAULT)
                ?? filter_input(INPUT_POST, 'momo_provider', FILTER_DEFAULT)
                ?? 'MTN_RW'
            )));
            $rawPhone = trim((string) (
                filter_input(INPUT_POST, 'phone_number', FILTER_DEFAULT)
                ?? filter_input(INPUT_POST, 'momo_phone', FILTER_DEFAULT)
                ?? ''
            ));

            $selectedPlan = CustomPlatformPlans::get($planCode);
            $activeFormPlanCode = $selectedPlan !== null ? $selectedPlan['code'] : '';
            $activeFormProvider = in_array($rawProv, MullaGateway::ALLOWED_PROVIDERS, true) ? $rawProv : 'MTN_RW';
            $activeFormPhone = mb_substr($rawPhone, 0, 24);

            if ($selectedPlan === null) {
                $flashType = 'error';
                $flashMsg = 'Invalid subscription plan selected.';
            } elseif (!$gatewayReady) {
                $flashType = 'info';
                $flashMsg = 'Online MoMo checkout activating soon — see manual MTN MoMo / Airtel Money instructions below.';
            } else {
                // Accidental double-charge guard: resume an existing PENDING prompt for the same plan within last 2 minutes
                $dupRes = sqlDAL::readSql(
                    "SELECT tx_ref, plan_code, expected_amount, fee_amount, additional_fee, net_amount, currency, provider_tx_id, provider_reference, expires_at, created_at "
                    . "FROM custom_platform_orders "
                    . "WHERE users_id = ? AND plan_code = ? AND status = 'pending' "
                    . "AND provider_tx_id IS NOT NULL AND provider_tx_id <> '' "
                    . "AND created_at >= DATE_SUB(NOW(), INTERVAL 2 MINUTE) AND expires_at > NOW() "
                    . "ORDER BY created_at DESC LIMIT 1",
                    'is',
                    [$userId, $selectedPlan['code']],
                    true
                );
                $existingPending = $dupRes ? sqlDAL::fetchAssoc($dupRes) : null;
                if ($dupRes) {
                    sqlDAL::close($dupRes);
                }

                if ($isOnsitePush && is_array($existingPending) && !empty($existingPending['tx_ref'])) {
                    $pendingOrder = $loadOrderView($existingPending);
                    $activeFormPlanCode = '';
                    $flashType = 'info';
                    $flashMsg = 'You already have an active Mobile Money prompt for this pass. Approve it on your phone or click "Cancel & start over".';
                } elseif ($isOnsitePush) {
                    // Validate provider & phone cleanly BEFORE inserting an order
                    if (!in_array($rawProv, MullaGateway::ALLOWED_PROVIDERS, true)) {
                        $flashType = 'error';
                        $flashMsg = 'Choose either MTN MoMo or Airtel Money.';
                    } else {
                        $phoneCheck = MullaGateway::normalizeRwandaPhone($rawPhone, $rawProv);
                        if (empty($phoneCheck['ok']) || empty($phoneCheck['phone'])) {
                            $flashType = 'error';
                            $flashMsg = (string) ($phoneCheck['error'] ?? 'Enter a valid Rwanda mobile number.');
                        } else {
                            $normalizedPhone = (string) $phoneCheck['phone'];
                            $txRef = 'QM_' . $userId . '_' . strtoupper($selectedPlan['code']) . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4));
                            $expectedAmount = (int) $selectedPlan['price'];
                            $currency = (string) $selectedPlan['currency'];
                            $idemKey = MullaGateway::generateUuidV4();
                            $defaultExpSql = date('Y-m-d H:i:s', time() + 600);

                            sqlDAL::writeSql(
                                "INSERT INTO custom_platform_orders (tx_ref, users_id, plan_code, expected_amount, currency, provider, idempotency_key, status, expires_at, created_at) "
                                . "VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?, NOW())",
                                'sisissss',
                                [$txRef, $userId, $selectedPlan['code'], $expectedAmount, $currency, $providerCode, $idemKey, $defaultExpSql]
                            );

                            $chargeRes = $gateway->initiateDirectCharge(
                                [
                                    'tx_ref' => $txRef,
                                    'expected_amount' => $expectedAmount,
                                    'currency' => $currency,
                                    'plan_code' => $selectedPlan['code'],
                                    'idempotency_key' => $idemKey,
                                ],
                                [
                                    'id' => $userId,
                                    'email' => $userEmail,
                                    'name' => $userName,
                                ],
                                $selectedPlan,
                                $rawProv,
                                $normalizedPhone
                            );

                            if (!empty($chargeRes['ok']) && !empty($chargeRes['charge_id'])) {
                                $chargeId = (string) $chargeRes['charge_id'];
                                $providerRef = (string) ($chargeRes['reference'] ?? '');
                                $expTs = !empty($chargeRes['expires_at']) ? strtotime((string) $chargeRes['expires_at']) : (time() + 600);
                                $expSql = date('Y-m-d H:i:s', $expTs !== false ? $expTs : (time() + 600));
                                $retFee = MullaGateway::parseNullableFloat($chargeRes['fee_amount'] ?? null);
                                $retAddFee = MullaGateway::parseNullableFloat($chargeRes['additional_fee'] ?? null);
                                $retNet = MullaGateway::parseNullableFloat($chargeRes['net_amount'] ?? null);
                                sqlDAL::writeSql(
                                    'UPDATE custom_platform_orders SET provider_tx_id = ?, provider_reference = ?, fee_amount = ?, additional_fee = ?, net_amount = ?, expires_at = ? WHERE tx_ref = ?',
                                    'ssdddss',
                                    [$chargeId, $providerRef, $retFee, $retAddFee, $retNet, $expSql, $txRef]
                                );
                                if (!isset($_SESSION['qm_pending_meta']) || !is_array($_SESSION['qm_pending_meta'])) {
                                    $_SESSION['qm_pending_meta'] = [];
                                }
                                $_SESSION['qm_pending_meta'][$txRef] = [
                                    'provider' => $rawProv,
                                    'masked_phone' => MullaGateway::maskPhone($normalizedPhone),
                                ];
                                $pendingOrder = $loadOrderView([
                                    'tx_ref' => $txRef,
                                    'plan_code' => $selectedPlan['code'],
                                    'expected_amount' => $expectedAmount,
                                    'fee_amount' => $retFee,
                                    'additional_fee' => $retAddFee,
                                    'net_amount' => $retNet,
                                    'currency' => $currency,
                                    'provider_reference' => $providerRef,
                                    'expires_at' => $expSql,
                                ], true);
                                $activeFormPlanCode = '';
                                $flashType = 'info';
                                $flashMsg = 'Mobile Money push prompt sent! Approve the popup on your phone to unlock your pass.';
                            } else {
                                sqlDAL::writeSql("UPDATE custom_platform_orders SET status = 'failed' WHERE tx_ref = ?", 's', [$txRef]);
                                $flashType = 'error';
                                $flashMsg = (string) ($chargeRes['error'] ?? 'Unable to send mobile money prompt. Please check your number and try again.');
                            }
                        }
                    }
                } else {
                    // Hosted checkout flow (Mulla hosted or Flutterwave fallback)
                    $txRef = 'QM_' . $userId . '_' . strtoupper($selectedPlan['code']) . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4));
                    $expectedAmount = (int) $selectedPlan['price'];
                    $currency = (string) $selectedPlan['currency'];
                    $idemKey = MullaGateway::generateUuidV4();
                    $defaultExpSql = date('Y-m-d H:i:s', time() + 600);

                    sqlDAL::writeSql(
                        "INSERT INTO custom_platform_orders (tx_ref, users_id, plan_code, expected_amount, currency, provider, idempotency_key, status, expires_at, created_at) "
                        . "VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?, NOW())",
                        'sisissss',
                        [$txRef, $userId, $selectedPlan['code'], $expectedAmount, $currency, $providerCode, $idemKey, $defaultExpSql]
                    );

                    $redirectUrl = $rootUrl . 'plugin/CustomPlatform/subscribe.php';
                    $checkout = $gateway->createCheckoutSession(
                        [
                            'tx_ref' => $txRef,
                            'expected_amount' => $expectedAmount,
                            'currency' => $currency,
                            'plan_code' => $selectedPlan['code'],
                            'idempotency_key' => $idemKey,
                        ],
                        [
                            'id' => $userId,
                            'email' => $userEmail,
                            'name' => $userName,
                        ],
                        $selectedPlan,
                        $redirectUrl
                    );

                    if (!empty($checkout['ok']) && !empty($checkout['checkout_url'])) {
                        $chargeId = trim((string) ($checkout['charge_id'] ?? ''));
                        $providerRef = trim((string) ($checkout['reference'] ?? ''));
                        $checkoutId = trim((string) ($checkout['checkout_id'] ?? ''));
                        $expTs = !empty($checkout['expires_at']) ? strtotime((string) $checkout['expires_at']) : (time() + 600);
                        $expSql = date('Y-m-d H:i:s', $expTs !== false ? $expTs : (time() + 600));
                        sqlDAL::writeSql(
                            'UPDATE custom_platform_orders SET provider_tx_id = ?, provider_reference = ?, checkout_id = ?, expires_at = ? WHERE tx_ref = ?',
                            'sssss',
                            [$chargeId !== '' ? $chargeId : null, $providerRef !== '' ? $providerRef : null, $checkoutId !== '' ? $checkoutId : null, $expSql, $txRef]
                        );
                        header('Location: ' . $checkout['checkout_url']);
                        exit;
                    }
                    sqlDAL::writeSql("UPDATE custom_platform_orders SET status = 'failed' WHERE tx_ref = ?", 's', [$txRef]);
                    $flashType = 'error';
                    $flashMsg = (string) ($checkout['error'] ?? 'Unable to initialize checkout. Please try again.');
                }
            }
        }
    }
}

// Handle hosted gateway redirect return URL strictly via server-to-server verification
$retCancelled = trim((string) (filter_input(INPUT_GET, 'cancelled', FILTER_DEFAULT) ?? '')) === '1';
$retTxRef = trim((string) (filter_input(INPUT_GET, 'tx_ref', FILTER_DEFAULT) ?? ''));
$retCharge = trim((string) (filter_input(INPUT_GET, 'charge', FILTER_DEFAULT) ?? filter_input(INPUT_GET, 'transaction_id', FILTER_DEFAULT) ?? ''));
$retReference = trim((string) (filter_input(INPUT_GET, 'reference', FILTER_DEFAULT) ?? ''));
$lookupRef = $retTxRef !== '' ? $retTxRef : $retReference;

if ($retCancelled && $flashMsg === '') {
    $flashType = 'info';
    $flashMsg = 'Checkout was cancelled. You can choose a pass anytime below.';
} elseif (($lookupRef !== '' || $retCharge !== '') && $flashMsg === '') {
    $validLookup = ($lookupRef === '' || preg_match('/^[a-zA-Z0-9_-]{6,128}$/', $lookupRef) === 1);
    $validCharge = ($retCharge === '' || preg_match('/^[a-zA-Z0-9_-]{6,128}$/', $retCharge) === 1);
    if ($validLookup && $validCharge) {
        if (!$isLoggedIn) {
            $flashType = 'info';
            $flashMsg = 'Please sign in to check your payment status.';
        } elseif (!$gatewayReady) {
            $flashType = 'info';
            $flashMsg = 'Online checkout verification is not yet active.';
        } else {
            $dbHost = getenv('DB_HOST') ?: '';
            $dbPort = (int) (getenv('DB_PORT') ?: 3306);
            $dbUser = getenv('DB_USER') ?: '';
            $dbPass = getenv('DB_PASS') ?: '';
            $dbName = getenv('DB_NAME') ?: '';
            if ($dbHost !== '' && $dbUser !== '' && $dbName !== '') {
                try {
                    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
                    $db = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
                    $db->set_charset('utf8mb4');
                    $foundOrd = CustomPlatformWebhookProcessor::findOrderByAnyRef($db, $retTxRef, $retCharge, $retReference);
                    if ($foundOrd !== null && (int) ($foundOrd['users_id'] ?? 0) === $userId) {
                        $ordTxRef = (string) $foundOrd['tx_ref'];
                        $verifyRes = CustomPlatformWebhookProcessor::verifyAndFulfillOrder(
                            $db,
                            $gateway,
                            $ordTxRef,
                            $retCharge !== '' ? $retCharge : null,
                            $providerCode . '_return',
                            'charge.success'
                        );
                        if ($verifyRes['http_code'] === 200 && !empty($verifyRes['payload']['ok'])) {
                            $flashType = 'success';
                            $flashMsg = !empty($verifyRes['payload']['duplicate'])
                                ? 'Your payment was already confirmed and your subscription is active!'
                                : 'Payment verified! Your Queue Movies pass is now active.';
                        } elseif ($verifyRes['http_code'] === 202 || !empty($verifyRes['payload']['pending'])) {
                            $pendingOrder = $loadOrderView($foundOrd);
                            $flashType = 'info';
                            $flashMsg = 'Waiting for Mobile Money confirmation. Approve the prompt on your phone — this page updates automatically.';
                        } else {
                            $flashType = 'error';
                            $flashMsg = 'Payment could not be verified yet. If you were charged, your pass will activate automatically within moments.';
                        }
                    } else {
                        $flashType = 'error';
                        $flashMsg = 'Order reference could not be matched to your signed-in account.';
                    }
                    $db->close();
                } catch (Throwable $e) {
                    _error_log('CustomPlatform subscribe return verify error: ' . $e->getMessage(), AVideoLog::$ERROR);
                    $flashType = 'error';
                    $flashMsg = 'Unable to verify payment right now. Please refresh in a moment.';
                }
            }
        }
    }
}

// Page-reload persistence: restore any active PENDING order automatically so refreshing never loses the waiting screen
if ($pendingOrder === null && $isLoggedIn && $userId > 0 && $gatewayReady && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $pendRes = sqlDAL::readSql(
        "SELECT tx_ref, plan_code, expected_amount, fee_amount, additional_fee, net_amount, currency, provider_tx_id, provider_reference, expires_at, created_at "
        . "FROM custom_platform_orders "
        . "WHERE users_id = ? AND status = 'pending' AND provider_tx_id IS NOT NULL AND provider_tx_id <> '' "
        . "AND expires_at > NOW() ORDER BY created_at DESC LIMIT 1",
        'i',
        [$userId],
        true
    );
    $pendRow = $pendRes ? sqlDAL::fetchAssoc($pendRes) : null;
    if ($pendRes) {
        sqlDAL::close($pendRes);
    }
    if (is_array($pendRow) && !empty($pendRow['tx_ref'])) {
        $pendingOrder = $loadOrderView($pendRow);
        $activeFormPlanCode = '';
    }
}

$userLoginHandle = ($isLoggedIn && method_exists('User', 'getUserName')) ? trim(strip_tags((string) User::getUserName())) : '';
$accountDisplayName = $userName !== '' ? $userName : ($userLoginHandle !== '' ? $userLoginHandle : ('Account #' . $userId));
$accountIdentityText = $accountDisplayName . ($userEmail !== '' ? (' (' . $userEmail . ')') : (' (#' . $userId . ')'));

$subRow = ($isLoggedIn && $userId > 0) ? CustomPlatformVideoMeta::getUserSubscription($userId) : null;
$isActiveSubscriber = $isAdmin || ($isLoggedIn && $userId > 0 && CustomPlatformVideoMeta::isSubscriptionActive($userId));
$activePlanCode = is_array($subRow) ? trim((string) ($subRow['plan_code'] ?? '')) : '';
$activePlan = $activePlanCode !== '' ? CustomPlatformPlans::get($activePlanCode) : null;
$maxDevices = $isAdmin ? 99 : ($isLoggedIn && $userId > 0 ? CustomPlatformVideoMeta::getMaxDevicesForUser($userId) : 1);
$expiresAt = is_array($subRow) && !empty($subRow['expires_at']) ? (string) $subRow['expires_at'] : '';
$activeDevices = ($isLoggedIn && $userId > 0) ? CustomPlatformVideoMeta::listActiveDevices($userId) : [];

$csrfToken = function_exists('getToken') ? getToken(600) : '';
$cssVer = (string) (@filemtime(dirname(__DIR__, 2) . '/view/css/brand-theme.css') ?: '1');
$payBtnLabel = $isFlutterwave ? 'MoMo / Airtel / Card' : 'MTN MoMo / Airtel Money';

// Safe JSON catalog of locked plans for client step-2 UI (read-only display only; server always sends base price!)
$clientPlans = [];
foreach ($plans as $code => $p) {
    $pr = $planPricing[$code];
    $feeLineLabel = $pr['bearer'] === 'merchant'
        ? 'Mulla / MoMo Fee (covered by Queue Movies)'
        : (!empty($pr['fee_configured'])
            ? ('Mulla / MoMo Fee (' . $pr['percent_label'] . '%)')
            : 'Mulla / MoMo Fee');
    $feeLineAmount = $pr['bearer'] === 'merchant'
        ? $pr['fee_label']
        : (!empty($pr['fee_configured']) ? ('+' . $pr['fee_label']) : 'Added at approval');
    $clientPlans[$code] = [
        'code' => (string) $p['code'],
        'name' => (string) $p['name'],
        'basePrice' => (int) $p['price'],
        'baseLabel' => (string) $pr['base_label'],
        'feeLineLabel' => $feeLineLabel,
        'feeLineAmount' => $feeLineAmount,
        'totalLabel' => (string) $pr['total_label'],
        'breakdownText' => (string) $pr['breakdown_text'],
        'durationLabel' => ((int) $p['duration_days'] === 1) ? '24 hours (1 day)' : ((int) $p['duration_days'] . ' days'),
        'devicesLabel' => ((int) $p['max_devices'] === 1) ? '1 device at a time' : ((int) $p['max_devices'] . ' devices at once'),
    ];
}
$clientBoot = [
    'plans' => $clientPlans,
    'initialPlan' => $activeFormPlanCode,
    'initialProvider' => $activeFormProvider,
    'startWatchingUrl' => $startWatchingHref,
    'subscribeUrl' => $rootUrl . 'plugin/CustomPlatform/subscribe.php',
];
$clientBootJson = json_encode(
    $clientBoot,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES
);
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title><?php echo htmlspecialchars('Plans & Subscription — ' . $appName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></title>
    <link rel="icon" type="image/png" href="<?php echo htmlspecialchars($rootUrl . 'view/img/brand/icon-192.png', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
    <link rel="stylesheet" href="<?php echo htmlspecialchars($rootUrl . 'view/css/brand-theme.css?v=' . $cssVer, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
    <style>
        body { background: var(--brand-bg, #0B0F17); color: var(--brand-text, #F5F7FA); font-family: Inter, system-ui, -apple-system, sans-serif; margin: 0; }
        .qms-wrap { max-width: 1100px; margin: 0 auto; padding: 28px 20px 64px; }
        .qms-top { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding-bottom: 22px; border-bottom: 1px solid rgba(255,255,255,0.08); }
        .qms-brand { display: inline-flex; align-items: center; gap: 10px; text-decoration: none; color: #F5F7FA; font-weight: 800; font-size: 1.1rem; }
        .qms-brand img { height: 34px; width: auto; }
        .qms-hero { text-align: center; padding: 34px 12px 20px; }
        .qms-hero h1 { font-size: clamp(1.8rem, 4vw, 2.65rem); margin: 0 0 12px; font-weight: 900; letter-spacing: -0.02em; }
        .qms-hero p { color: #9CA3AF; max-width: 650px; margin: 0 auto; font-size: 1rem; line-height: 1.6; }
        .qms-pay-pills { display: flex; flex-wrap: wrap; justify-content: center; gap: 10px; margin-top: 18px; }
        .qms-pay-pill { display: inline-flex; align-items: center; gap: 6px; padding: 6px 13px; border-radius: 999px; font-size: 0.82rem; font-weight: 700; background: #141A26; border: 1px solid rgba(255,255,255,0.12); color: #F5F7FA; }
        .qms-pay-pill--mtn { border-color: rgba(250,204,21,0.55); color: #FDE047; }
        .qms-pay-pill--airtel { border-color: rgba(239,68,68,0.55); color: #FCA5A5; }
        .qms-flash { max-width: 780px; margin: 0 auto 22px; padding: 14px 18px; border-radius: 12px; font-size: 0.94rem; font-weight: 600; }
        .qms-flash--success { background: rgba(16,185,129,0.15); border: 1px solid rgba(16,185,129,0.45); color: #6EE7B7; }
        .qms-flash--error { background: rgba(239,68,68,0.15); border: 1px solid rgba(239,68,68,0.45); color: #FCA5A5; }
        .qms-flash--info { background: rgba(84,210,242,0.12); border: 1px solid rgba(84,210,242,0.4); color: #7DD3FC; }
        .qms-pending-card { max-width: 780px; margin: 0 auto 26px; padding: 24px 24px; border-radius: 16px; background: #141A26; border: 1px solid rgba(84,210,242,0.52); box-shadow: 0 18px 44px rgba(0,0,0,0.42); }
        .qms-pending-card--confirmed { border-color: rgba(16,185,129,0.65); }
        .qms-pending-card--failed { border-color: rgba(239,68,68,0.55); }
        .qms-pending-top { display: flex; align-items: flex-start; gap: 16px; }
        .qms-spinner { width: 28px; height: 28px; border: 3px solid rgba(255,255,255,0.16); border-top-color: var(--brand-accent, #54D2F2); border-radius: 50%; flex: 0 0 28px; animation: qms-spin 0.8s linear infinite; margin-top: 2px; }
        @keyframes qms-spin { to { transform: rotate(360deg); } }
        .qms-pending-meta { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-top: 16px; padding: 14px; border-radius: 12px; background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08); }
        .qms-meta-lbl { font-size: 0.74rem; text-transform: uppercase; letter-spacing: 0.06em; color: #9CA3AF; }
        .qms-meta-val { font-size: 0.96rem; font-weight: 800; color: #FFFFFF; margin-top: 2px; font-variant-numeric: tabular-nums; }
        .qms-pending-actions { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 18px; align-items: center; }
        .qms-status { background: #141A26; border: 1px solid rgba(84,210,242,0.28); border-radius: 14px; padding: 18px 22px; margin: 0 auto 24px; max-width: 820px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 14px; }
        .qms-status--active { border-color: rgba(34,197,94,0.48); }
        .qms-gate-card { max-width: 820px; margin: 0 auto 26px; padding: 26px 24px; border-radius: 16px; background: #141A26; border: 1px solid rgba(84,210,242,0.45); box-shadow: 0 18px 44px rgba(0,0,0,0.4); }
        .qms-gate-card h2 { margin: 0 0 8px; font-size: 1.32rem; }
        .qms-gate-selected { display: inline-flex; align-items: center; gap: 8px; margin-bottom: 12px; padding: 6px 12px; border-radius: 999px; background: rgba(228,52,37,0.16); border: 1px solid rgba(228,52,37,0.45); color: #FCA5A5; font-size: 0.82rem; font-weight: 800; }
        .qms-account-pill { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; margin: 16px 0 0; padding: 11px 14px; border-radius: 10px; background: rgba(84,210,242,0.09); border: 1px solid rgba(84,210,242,0.32); font-size: 0.86rem; color: #E0F2FE; }
        .qms-admin-note { display: inline-block; margin-top: 6px; padding: 4px 10px; border-radius: 8px; background: rgba(245,158,11,0.16); border: 1px solid rgba(245,158,11,0.4); color: #FDE68A; font-size: 0.8rem; font-weight: 700; }
        .qms-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 20px; margin-top: 20px; }
        .qms-card { background: #141A26; border: 1px solid rgba(255,255,255,0.1); border-radius: 16px; padding: 26px 22px; display: flex; flex-direction: column; gap: 14px; transition: border-color 0.18s ease, transform 0.18s ease; }
        .qms-card--featured { border-color: var(--brand-primary, #E43425); box-shadow: 0 14px 36px rgba(228,52,37,0.18); }
        .qms-card--selected { border-color: var(--brand-accent, #54D2F2); box-shadow: 0 0 0 2px rgba(84,210,242,0.35); }
        .qms-badge { display: inline-block; align-self: flex-start; font-size: 0.72rem; font-weight: 800; letter-spacing: 0.06em; padding: 4px 10px; border-radius: 999px; background: rgba(228,52,37,0.18); color: #FF7B72; }
        .qms-badge--best { background: rgba(245,158,11,0.2); color: #FCD34D; }
        .qms-price { font-size: 1.75rem; font-weight: 900; color: #FFFFFF; font-variant-numeric: tabular-nums; }
        .qms-fee-breakdown { font-size: 0.82rem; color: #D1D5DB; margin-top: -8px; line-height: 1.4; font-variant-numeric: tabular-nums; }
        .qms-submeta { font-size: 0.86rem; color: #54D2F2; font-weight: 700; }
        .qms-list { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 9px; color: #D1D5DB; font-size: 0.92rem; flex: 1; }
        .qms-push-panel { max-width: 640px; margin: 28px auto 0; padding: 26px 24px; border-radius: 18px; background: #141A26; border: 1px solid rgba(84,210,242,0.42); box-shadow: 0 20px 50px rgba(0,0,0,0.45); }
        .qms-push-panel[hidden] { display: none; }
        .qms-push-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; padding-bottom: 16px; border-bottom: 1px solid rgba(255,255,255,0.08); }
        .qms-locked-price-box { display: flex; flex-direction: column; gap: 10px; margin: 18px 0; padding: 16px 18px; border-radius: 12px; background: #0B0F17; border: 1px solid rgba(255,255,255,0.12); }
        .qms-price-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; font-size: 0.9rem; color: #D1D5DB; font-variant-numeric: tabular-nums; }
        .qms-price-row--total { padding-top: 10px; border-top: 1px solid rgba(255,255,255,0.1); align-items: center; }
        .qms-locked-amount { font-size: 1.5rem; font-weight: 900; color: #FFFFFF; font-variant-numeric: tabular-nums; display: inline-flex; align-items: center; gap: 8px; }
        .qms-lock-pill { font-size: 0.74rem; font-weight: 800; padding: 4px 10px; border-radius: 999px; background: rgba(16,185,129,0.16); border: 1px solid rgba(16,185,129,0.4); color: #6EE7B7; }
        .qms-receipt-box { margin-top: 16px; padding: 14px 16px; border-radius: 12px; background: #0B0F17; border: 1px solid rgba(255,255,255,0.1); display: flex; flex-direction: column; gap: 8px; }
        .qms-prov-toggle { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin: 12px 0 16px; }
        .qms-prov-btn { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 3px; padding: 13px 12px; border-radius: 12px; background: #0B0F17; border: 2px solid rgba(255,255,255,0.12); color: #D1D5DB; font-weight: 800; font-size: 0.94rem; cursor: pointer; font-family: inherit; }
        .qms-prov-btn small { font-size: 0.74rem; font-weight: 600; color: #9CA3AF; }
        .qms-prov-btn--mtn[aria-pressed="true"] { border-color: #FACC15; background: rgba(250,204,21,0.12); color: #FEF08A; }
        .qms-prov-btn--airtel[aria-pressed="true"] { border-color: #EF4444; background: rgba(239,68,68,0.14); color: #FECACA; }
        .qms-field-label { display: block; font-size: 0.86rem; font-weight: 700; color: #E5E7EB; margin-bottom: 6px; }
        .qms-input { width: 100%; box-sizing: border-box; padding: 13px 14px; border-radius: 10px; border: 1px solid rgba(255,255,255,0.2); background: #0B0F17; color: #F5F7FA; font-size: 1.05rem; font-family: inherit; letter-spacing: 0.02em; }
        .qms-inline-err { color: #FCA5A5; font-size: 0.84rem; font-weight: 600; margin-top: 6px; min-height: 1.1em; }
        .qms-hint { color: #9CA3AF; font-size: 0.82rem; margin-top: 6px; line-height: 1.45; }
        .qms-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; padding: 13px 18px; border-radius: 10px; font-weight: 800; text-decoration: none; border: 0; cursor: pointer; font-size: 0.95rem; width: 100%; box-sizing: border-box; font-family: inherit; }
        .qms-btn:disabled { opacity: 0.6; cursor: not-allowed; }
        .qms-btn--inline { width: auto; padding: 9px 15px; font-size: 0.86rem; }
        .qms-btn:focus-visible, .qms-input:focus-visible, .qms-prov-btn:focus-visible { outline: 2px solid var(--brand-accent, #54D2F2); outline-offset: 2px; }
        .qms-btn--primary { background: var(--brand-primary, #E43425); color: #FFFFFF; }
        .qms-btn--secondary { background: rgba(255,255,255,0.09); color: #F5F7FA; }
        .qms-btn--danger { background: rgba(239,68,68,0.2); color: #FCA5A5; border: 1px solid rgba(239,68,68,0.4); padding: 7px 13px; font-size: 0.82rem; width: auto; }
        .qms-section { margin-top: 30px; background: #141A26; border: 1px solid rgba(255,255,255,0.09); border-radius: 14px; padding: 22px 24px; }
        .qms-section h2 { margin: 0 0 8px; font-size: 1.18rem; }
        .qms-device-row { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 0; border-top: 1px solid rgba(255,255,255,0.07); }
        .qms-foot { margin-top: 36px; text-align: center; font-size: 0.85rem; color: #9CA3AF; display: flex; flex-wrap: wrap; justify-content: center; gap: 18px; }
        .qms-foot a { color: #9CA3AF; text-decoration: none; }
        .qms-foot a:hover { color: #FFFFFF; }
    </style>
</head>
<body>
<div class="qms-wrap">
    <header class="qms-top">
        <a class="qms-brand" href="<?php echo htmlspecialchars($rootUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
            <img src="<?php echo htmlspecialchars($rootUrl . 'view/img/brand/logo-navbar.png', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($appName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
            <span><?php echo htmlspecialchars($appName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span>
        </a>
        <div style="display:flex;gap:10px;align-items:center;">
            <a class="qms-btn qms-btn--secondary qms-btn--inline" href="<?php echo htmlspecialchars($rootUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">← Back to Catalog</a>
            <?php if (!$isLoggedIn): ?>
                <a class="qms-btn qms-btn--primary qms-btn--inline" href="<?php echo htmlspecialchars($guestSignInUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Sign In</a>
            <?php endif; ?>
        </div>
    </header>

    <section class="qms-hero">
        <h1>Simple Passes for Unlimited <?php echo htmlspecialchars($appName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></h1>
        <p>Pick a pass below, enter your Rwanda Mobile Money number, and approve the popup on your phone. Watch all FREE titles anytime with no account, or unlock every PREMIUM release instantly.</p>
        <div class="qms-pay-pills">
            <span class="qms-pay-pill qms-pay-pill--mtn">MTN MoMo Rwanda</span>
            <span class="qms-pay-pill qms-pay-pill--airtel">Airtel Money Rwanda</span>
            <?php if ($isFlutterwave): ?>
                <span class="qms-pay-pill">Visa / Mastercard</span>
            <?php else: ?>
                <span class="qms-pay-pill">Instant Phone Push • Powered by Mulla</span>
            <?php endif; ?>
        </div>
    </section>

    <?php if ($isAdmin && $isMulla && !$feePreviewConfigured): ?>
        <div class="qms-flash qms-flash--error" role="status">
            Admin Warning: <code>MULLA_FEE_PERCENT</code> is blank in environment config. Set <code>MULLA_FEE_PERCENT=2.5</code> so customers see exact MoMo fee-included totals upfront.
        </div>
    <?php endif; ?>

    <?php if ($flashMsg !== ''): ?>
        <div class="qms-flash qms-flash--<?php echo htmlspecialchars($flashType ?: 'info', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" role="status">
            <?php echo htmlspecialchars($flashMsg, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
        </div>
    <?php endif; ?>

    <?php if (is_array($pendingOrder)): ?>
        <?php $poPrice = $pendingOrder['pricing']; ?>
        <section class="qms-pending-card" id="qms-pending-poll"
                 data-tx-ref="<?php echo htmlspecialchars((string) $pendingOrder['tx_ref'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"
                 data-expires-sec="<?php echo (int) $pendingOrder['expires_in_sec']; ?>"
                 data-plan-name="<?php echo htmlspecialchars((string) $pendingOrder['plan_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"
                 data-poll-url="<?php echo htmlspecialchars($rootUrl . 'plugin/CustomPlatform/api/payment_status.php', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"
                 data-watch-url="<?php echo htmlspecialchars($startWatchingHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"
                 role="status" aria-live="polite">
            <div class="qms-pending-top">
                <div class="qms-spinner" id="qms-poll-spinner" aria-hidden="true"></div>
                <div style="flex:1;">
                    <h2 id="qms-poll-headline" style="margin:0;font-size:1.25rem;">Approve on your phone now</h2>
                    <p id="qms-poll-sub" style="color:#D1D5DB;font-size:0.92rem;margin:6px 0 0;line-height:1.5;">
                        Check your phone for the Mobile Money popup and enter your PIN to approve. Keep this page open — your account unlocks automatically.
                    </p>
                </div>
            </div>
            <div class="qms-receipt-box" id="qms-pending-receipt">
                <div class="qms-price-row">
                    <span>Plan</span>
                    <strong id="qms-rcpt-base"><?php echo htmlspecialchars((string) $poPrice['base_label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></strong>
                </div>
                <div class="qms-price-row">
                    <span>Mulla / MoMo Fee</span>
                    <strong id="qms-rcpt-fee"><?php echo htmlspecialchars((string) $poPrice['fee_label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></strong>
                </div>
                <div class="qms-price-row" id="qms-rcpt-add-row" <?php echo ((float) ($poPrice['additional_fee'] ?? 0) <= 0) ? 'hidden' : ''; ?>>
                    <span>Additional Fee</span>
                    <strong id="qms-rcpt-add"><?php echo htmlspecialchars((string) $poPrice['additional_fee_label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></strong>
                </div>
                <div class="qms-price-row qms-price-row--total">
                    <span id="qms-rcpt-total-lbl" style="font-weight:800;color:#F5F7FA;">Total Being Charged</span>
                    <strong id="qms-rcpt-total" style="font-size:1.15rem;color:#FFFFFF;">🔒 <?php echo htmlspecialchars((string) $poPrice['total_label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></strong>
                </div>
            </div>
            <div class="qms-pending-meta">
                <div>
                    <div class="qms-meta-lbl">Network</div>
                    <div class="qms-meta-val"><?php echo htmlspecialchars((string) $pendingOrder['network_label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></div>
                </div>
                <?php if ($pendingOrder['masked_phone'] !== ''): ?>
                    <div>
                        <div class="qms-meta-lbl">Phone Number</div>
                        <div class="qms-meta-val"><?php echo htmlspecialchars((string) $pendingOrder['masked_phone'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></div>
                    </div>
                <?php endif; ?>
                <div>
                    <div class="qms-meta-lbl">Reference</div>
                    <div class="qms-meta-val"><?php echo htmlspecialchars($pendingOrder['reference'] !== '' ? (string) $pendingOrder['reference'] : (string) $pendingOrder['tx_ref'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></div>
                </div>
                <div>
                    <div class="qms-meta-lbl">Expires In</div>
                    <div class="qms-meta-val" id="qms-poll-timer">10:00</div>
                </div>
            </div>
            <div class="qms-pending-actions" id="qms-poll-actions">
                <form method="post" action="<?php echo htmlspecialchars($rootUrl . 'plugin/CustomPlatform/subscribe.php', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" style="margin:0;">
                    <input type="hidden" name="globalToken" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
                    <input type="hidden" name="sub_action" value="cancel_pending" />
                    <input type="hidden" name="tx_ref" value="<?php echo htmlspecialchars((string) $pendingOrder['tx_ref'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
                    <input type="hidden" name="redirectUri" value="<?php echo htmlspecialchars($safeRedirectUri, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
                    <button type="submit" class="qms-btn qms-btn--secondary qms-btn--inline">Cancel &amp; start over</button>
                </form>
            </div>
        </section>
    <?php endif; ?>

    <?php if (!$isLoggedIn): ?>
        <section class="qms-gate-card" id="qms-account-gate" aria-labelledby="qms-gate-heading">
            <?php if (is_array($requestedPlanObj)): ?>
                <?php $reqPr = $planPricing[$requestedPlanCode] ?? null; ?>
                <div class="qms-gate-selected">
                    Selected: <?php echo htmlspecialchars($requestedPlanObj['name'] . ' — ' . ($reqPr ? $reqPr['total_label'] : CustomPlatformPlans::formatAmount((int) $requestedPlanObj['price'], (string) $requestedPlanObj['currency'])), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                </div>
            <?php endif; ?>
            <h2 id="qms-gate-heading">Create an Account or Sign In to Unlock PREMIUM</h2>
            <p style="color:#D1D5DB;margin:0 0 18px;font-size:0.95rem;line-height:1.6;">
                Your pass will be linked to your Queue Movies account so your PREMIUM access activates automatically and you can watch across devices and manage your subscription. All <strong>FREE</strong> movies still play anytime with no account.
            </p>
            <div style="display:flex;gap:12px;flex-wrap:wrap;">
                <a class="qms-btn qms-btn--primary qms-btn--inline" href="<?php echo htmlspecialchars($guestSignUpUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Create Account to Continue</a>
                <a class="qms-btn qms-btn--secondary qms-btn--inline" href="<?php echo htmlspecialchars($guestSignInUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Sign In</a>
            </div>
        </section>
    <?php else: ?>
        <div class="qms-status <?php echo $isActiveSubscriber ? 'qms-status--active' : ''; ?>">
            <div>
                <?php if ($isActiveSubscriber): ?>
                    <strong>Active <?php echo htmlspecialchars($activePlan ? $activePlan['name'] : ($isAdmin ? 'Admin' : 'Subscriber'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?> Pass — <?php echo htmlspecialchars($accountDisplayName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></strong>
                    <div style="color:#9CA3AF;font-size:0.9rem;margin-top:4px;">
                        Device limit: <strong><?php echo $isAdmin ? 'Unlimited' : ($maxDevices . ' simultaneous ' . ($maxDevices === 1 ? 'device' : 'devices')); ?></strong>
                        <?php if ($expiresAt !== ''): ?> • Expires: <strong><?php echo htmlspecialchars($expiresAt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></strong><?php endif; ?>
                    </div>
                    <?php if ($isAdmin): ?>
                        <div class="qms-admin-note">Admin preview — use a regular viewer account to test unlocking a PREMIUM pass.</div>
                    <?php endif; ?>
                <?php else: ?>
                    <strong>Signed in as <?php echo htmlspecialchars($accountIdentityText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></strong>
                    <div style="color:#9CA3AF;font-size:0.9rem;margin-top:4px;">
                        Step 1: Choose a Daily, Weekly, or Monthly pass below. Step 2: Enter your phone number to receive the instant MoMo push popup.
                    </div>
                <?php endif; ?>
            </div>
            <?php if ($isActiveSubscriber): ?>
                <a class="qms-btn qms-btn--primary qms-btn--inline" href="<?php echo htmlspecialchars($startWatchingHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Start Watching</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="qms-grid" id="qms-plan-grid">
        <?php foreach ($plans as $plan): ?>
            <?php
                $isMonthly = $plan['code'] === 'monthly';
                $devLabel = $plan['max_devices'] === 1 ? '1 device at a time' : ($plan['max_devices'] . ' devices at once');
                $durLabel = $plan['duration_days'] === 1 ? '24 hours (1 day)' : ($plan['duration_days'] . ' days');
                $pr = $planPricing[$plan['code']];
                $totalLabel = (string) $pr['total_label'];
                $breakdownText = (string) $pr['breakdown_text'];
                $shortPlan = ucfirst((string) $plan['code']);
            ?>
            <article class="qms-card <?php echo $isMonthly ? 'qms-card--featured' : ''; ?> <?php echo (!$isLoggedIn && $requestedPlanCode === $plan['code']) ? 'qms-card--selected' : ''; ?>" data-plan-card="<?php echo htmlspecialchars($plan['code'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                <?php if ($plan['badge'] !== ''): ?>
                    <span class="qms-badge <?php echo $isMonthly ? 'qms-badge--best' : ''; ?>"><?php echo htmlspecialchars($plan['badge'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span>
                <?php endif; ?>
                <h2 style="margin:0;font-size:1.28rem;"><?php echo htmlspecialchars($plan['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></h2>
                <div class="qms-price"><?php echo htmlspecialchars($totalLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></div>
                <div class="qms-fee-breakdown"><?php echo htmlspecialchars($breakdownText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></div>
                <div class="qms-submeta"><?php echo htmlspecialchars($durLabel . ' • ' . $devLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></div>
                <ul class="qms-list">
                    <li>✓ Unlimited PREMIUM Agasobanuye &amp; HD movies</li>
                    <li>✓ Watch on <?php echo htmlspecialchars($devLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></li>
                    <li>✓ In-app encrypted offline downloads</li>
                    <li>✓ Pay via <?php echo htmlspecialchars($payBtnLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></li>
                </ul>
                <?php if (!$isLoggedIn): ?>
                    <?php
                        $planReturn = $buildReturnToSubscribe((string) $plan['code']);
                        $planSignUp = $rootUrl . 'signUp?redirectUri=' . rawurlencode($planReturn);
                    ?>
                    <a class="qms-btn qms-btn--primary" href="<?php echo htmlspecialchars($planSignUp, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Create Account for <?php echo htmlspecialchars($shortPlan . ' — ' . $totalLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></a>
                <?php elseif ($gatewayReady && $isOnsitePush): ?>
                    <button type="button"
                            class="qms-btn qms-btn--primary qms-select-plan-btn"
                            data-select-plan="<?php echo htmlspecialchars($plan['code'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                        Select <?php echo htmlspecialchars($shortPlan . ' — ' . $totalLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                    </button>
                <?php elseif ($gatewayReady): ?>
                    <form method="post" action="<?php echo htmlspecialchars($rootUrl . 'plugin/CustomPlatform/subscribe.php', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" style="margin:0;">
                        <input type="hidden" name="globalToken" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
                        <input type="hidden" name="sub_action" value="start_checkout" />
                        <input type="hidden" name="plan_code" value="<?php echo htmlspecialchars($plan['code'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
                        <input type="hidden" name="redirectUri" value="<?php echo htmlspecialchars($safeRedirectUri, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
                        <button type="submit" class="qms-btn qms-btn--primary">
                            Pay <?php echo htmlspecialchars($totalLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?> (<?php echo htmlspecialchars($payBtnLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>)
                        </button>
                    </form>
                <?php else: ?>
                    <a class="qms-btn qms-btn--secondary" href="#manual-activation">Online MoMo checkout activating soon</a>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>

    <?php if ($isLoggedIn && $gatewayReady && $isOnsitePush): ?>
        <section class="qms-push-panel" id="qms-push-panel" <?php echo $activeFormPlanCode === '' ? 'hidden' : ''; ?> aria-labelledby="qms-step2-title">
            <div class="qms-push-head">
                <div>
                    <div style="font-size:0.75rem;text-transform:uppercase;letter-spacing:0.08em;color:#54D2F2;font-weight:800;">Step 2 of 2 — Mobile Money Push</div>
                    <h2 id="qms-step2-title" style="margin:4px 0 0;font-size:1.3rem;">Complete Your Pass</h2>
                    <div id="qms-step2-submeta" style="color:#9CA3AF;font-size:0.88rem;margin-top:4px;"></div>
                </div>
                <button type="button" id="qms-change-plan-btn" class="qms-btn qms-btn--secondary qms-btn--inline">Change plan</button>
            </div>

            <div class="qms-account-pill">
                <span><strong>Upgrading account:</strong> <?php echo htmlspecialchars($accountIdentityText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span>
                <span style="color:#54D2F2;font-weight:700;">Auto-activates Premium</span>
            </div>

            <div class="qms-locked-price-box" aria-label="Locked plan pricing breakdown">
                <div class="qms-price-row">
                    <span>Queue Movies Pass</span>
                    <strong id="qms-locked-base-text"><?php echo htmlspecialchars((string) ($planPricing['daily']['base_label'] ?? '500 RWF'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></strong>
                </div>
                <div class="qms-price-row">
                    <span id="qms-locked-fee-lbl">Mulla / MoMo Fee</span>
                    <strong id="qms-locked-fee-text"><?php echo htmlspecialchars('+' . (string) ($planPricing['daily']['fee_label'] ?? '13 RWF'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></strong>
                </div>
                <div class="qms-price-row qms-price-row--total">
                    <div>
                        <div style="font-size:0.76rem;text-transform:uppercase;letter-spacing:0.06em;color:#9CA3AF;">Total to approve on your phone</div>
                        <div class="qms-locked-amount">
                            <span aria-hidden="true">🔒</span>
                            <span id="qms-locked-price-text"><?php echo htmlspecialchars((string) ($planPricing['daily']['total_label'] ?? '513 RWF'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span>
                        </div>
                    </div>
                    <span class="qms-lock-pill">Fixed plan price</span>
                </div>
            </div>

            <form method="post" id="qms-push-form" action="<?php echo htmlspecialchars($rootUrl . 'plugin/CustomPlatform/subscribe.php', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" novalidate>
                <input type="hidden" name="globalToken" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
                <input type="hidden" name="sub_action" value="start_checkout" />
                <input type="hidden" name="plan_code" id="qms-plan-code-input" value="<?php echo htmlspecialchars($activeFormPlanCode, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
                <input type="hidden" name="provider" id="qms-provider-input" value="<?php echo htmlspecialchars($activeFormProvider, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
                <input type="hidden" name="redirectUri" value="<?php echo htmlspecialchars($safeRedirectUri, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />

                <span class="qms-field-label">Select Mobile Money Network</span>
                <div class="qms-prov-toggle" role="group" aria-label="Mobile Money network">
                    <button type="button" class="qms-prov-btn qms-prov-btn--mtn" data-provider="MTN_RW" aria-pressed="<?php echo $activeFormProvider === 'MTN_RW' ? 'true' : 'false'; ?>">
                        <span>MTN MoMo</span>
                        <small>078 / 079</small>
                    </button>
                    <button type="button" class="qms-prov-btn qms-prov-btn--airtel" data-provider="AIRTEL_RW" aria-pressed="<?php echo $activeFormProvider === 'AIRTEL_RW' ? 'true' : 'false'; ?>">
                        <span>Airtel Money</span>
                        <small>072 / 073</small>
                    </button>
                </div>

                <label class="qms-field-label" for="qms-phone-input">Rwanda Mobile Money Number</label>
                <input type="tel"
                       id="qms-phone-input"
                       name="phone_number"
                       class="qms-input"
                       inputmode="tel"
                       autocomplete="tel"
                       required
                       placeholder="0788 123 456"
                       value="<?php echo htmlspecialchars($activeFormPhone, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
                <div id="qms-phone-err" class="qms-inline-err" role="alert"></div>
                <div class="qms-hint">Network auto-selects from your prefix (078/079 MTN, 072/073 Airtel). You can switch manually above if your number is ported.</div>

                <div style="margin-top:18px;">
                    <button type="submit" id="qms-push-submit-btn" class="qms-btn qms-btn--primary">Send <?php echo htmlspecialchars((string) ($planPricing['daily']['total_label'] ?? '513 RWF'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?> Push Prompt</button>
                </div>
            </form>
        </section>
    <?php endif; ?>

    <?php if ($isLoggedIn): ?>
        <section class="qms-section" id="devices">
            <h2>Manage Active Devices (<?php echo count($activeDevices); ?> / <?php echo $isAdmin ? '∞' : $maxDevices; ?>)</h2>
            <p style="color:#9CA3AF;margin:0 0 14px;font-size:0.9rem;">
                Devices automatically free their slot after 2 minutes of inactivity. Disconnect any old browser or phone below to free a slot immediately.
            </p>
            <?php if (empty($activeDevices)): ?>
                <div style="color:#9CA3AF;font-size:0.92rem;">No devices are currently streaming on your account.</div>
            <?php else: ?>
                <?php foreach ($activeDevices as $dev): ?>
                    <div class="qms-device-row">
                        <div>
                            <strong><?php echo htmlspecialchars($dev['device_label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></strong>
                            <?php if ($dev['device_id'] === $currentDeviceId): ?>
                                <span style="margin-left:8px;font-size:0.74rem;padding:2px 8px;border-radius:999px;background:rgba(84,210,242,0.18);color:#54D2F2;font-weight:700;">This device</span>
                            <?php endif; ?>
                            <div style="color:#9CA3AF;font-size:0.82rem;margin-top:2px;">
                                Last active: <?php echo htmlspecialchars($dev['last_seen'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                            </div>
                        </div>
                        <form method="post" action="<?php echo htmlspecialchars($rootUrl . 'plugin/CustomPlatform/subscribe.php#devices', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" style="margin:0;">
                            <input type="hidden" name="globalToken" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
                            <input type="hidden" name="sub_action" value="disconnect_device" />
                            <input type="hidden" name="device_id" value="<?php echo htmlspecialchars($dev['device_id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
                            <button type="submit" class="qms-btn qms-btn--danger">Disconnect</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if (!$gatewayReady): ?>
        <section class="qms-section" id="manual-activation">
            <h2>Online MoMo Checkout Activating Soon</h2>
            <p style="color:#D1D5DB;margin:0;font-size:0.94rem;line-height:1.65;">
                Automated <?php echo htmlspecialchars($gateway->getDisplayName(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?> checkout will activate as soon as merchant keys are connected.
                In the meantime, send your <strong>Account ID (#<?php echo $userId > 0 ? $userId : 'Sign in first'; ?>)</strong> and chosen plan
                (<strong>Daily 500 RWF</strong>, <strong>Weekly 3,000 RWF</strong>, or <strong>Monthly 10,000 RWF</strong>) via our Contact page for instant admin activation.
            </p>
            <div style="margin-top:14px;">
                <a class="qms-btn qms-btn--secondary qms-btn--inline" href="<?php echo htmlspecialchars($rootUrl . 'contact', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Contact Support for Manual MoMo Activation</a>
            </div>
        </section>
    <?php endif; ?>

    <footer class="qms-foot">
        <a href="<?php echo htmlspecialchars($rootUrl . 'plugin/CustomPlatform/pages/about.php', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">About</a>
        <a href="<?php echo htmlspecialchars($rootUrl . 'plugin/CustomPlatform/pages/terms.php', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Terms of Service</a>
        <a href="<?php echo htmlspecialchars($rootUrl . 'plugin/CustomPlatform/pages/privacy.php', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Privacy Policy</a>
        <a href="<?php echo htmlspecialchars($rootUrl . 'plugin/CustomPlatform/pages/refunds.php', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Refund Policy</a>
        <a href="<?php echo htmlspecialchars($rootUrl . 'plugin/CustomPlatform/pages/dmca.php', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Copyright / DMCA</a>
        <a href="<?php echo htmlspecialchars($rootUrl . 'contact', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Contact</a>
    </footer>
</div>

<script id="qms-boot-data" type="application/json"><?php echo $clientBootJson !== false ? $clientBootJson : '{}'; ?></script>
<script>
(function () {
    'use strict';

    var bootEl = document.getElementById('qms-boot-data');
    var boot = {};
    try {
        boot = JSON.parse(bootEl ? (bootEl.textContent || '{}') : '{}');
    } catch (_) {
        boot = {};
    }
    var plans = boot.plans || {};

    // Step 2: Locked-Amount Phone Push Panel Controller
    var panel = document.getElementById('qms-push-panel');
    var planCodeInput = document.getElementById('qms-plan-code-input');
    var providerInput = document.getElementById('qms-provider-input');
    var phoneInput = document.getElementById('qms-phone-input');
    var phoneErr = document.getElementById('qms-phone-err');
    var step2Title = document.getElementById('qms-step2-title');
    var step2Sub = document.getElementById('qms-step2-submeta');
    var lockedBaseText = document.getElementById('qms-locked-base-text');
    var lockedFeeLbl = document.getElementById('qms-locked-fee-lbl');
    var lockedFeeText = document.getElementById('qms-locked-fee-text');
    var lockedPriceText = document.getElementById('qms-locked-price-text');
    var submitBtn = document.getElementById('qms-push-submit-btn');
    var changePlanBtn = document.getElementById('qms-change-plan-btn');
    var pushForm = document.getElementById('qms-push-form');
    var provButtons = Array.prototype.slice.call(document.querySelectorAll('.qms-prov-btn'));
    var planButtons = Array.prototype.slice.call(document.querySelectorAll('.qms-select-plan-btn'));
    var planCards = Array.prototype.slice.call(document.querySelectorAll('[data-plan-card]'));
    var manualProviderOverride = false;

    function setProvider(code, isManual) {
        if (code !== 'MTN_RW' && code !== 'AIRTEL_RW') return;
        if (providerInput) providerInput.value = code;
        provButtons.forEach(function (btn) {
            btn.setAttribute('aria-pressed', btn.getAttribute('data-provider') === code ? 'true' : 'false');
        });
        if (isManual) manualProviderOverride = true;
    }

    function normalizeDigits(raw) {
        var digits = String(raw || '').replace(/[^0-9]+/g, '');
        if (digits.length === 10 && digits.indexOf('07') === 0) {
            digits = '250' + digits.slice(1);
        } else if (digits.length === 9 && digits.indexOf('7') === 0) {
            digits = '250' + digits;
        }
        return digits;
    }

    function detectProviderFromPhone(raw) {
        var d = String(raw || '').replace(/[^0-9]+/g, '');
        if (d.indexOf('250') === 0) d = d.slice(3);
        else if (d.indexOf('0') === 0) d = d.slice(1);
        if (d.indexOf('78') === 0 || d.indexOf('79') === 0) return 'MTN_RW';
        if (d.indexOf('72') === 0 || d.indexOf('73') === 0) return 'AIRTEL_RW';
        return '';
    }

    function selectPlan(code, shouldFocus) {
        var p = plans[code];
        if (!p || !panel) return;
        if (planCodeInput) planCodeInput.value = p.code;
        if (step2Title) step2Title.textContent = p.name;
        if (step2Sub) step2Sub.textContent = p.durationLabel + ' • ' + p.devicesLabel;
        if (lockedBaseText) lockedBaseText.textContent = p.baseLabel;
        if (lockedFeeLbl) lockedFeeLbl.textContent = p.feeLineLabel;
        if (lockedFeeText) lockedFeeText.textContent = p.feeLineAmount;
        if (lockedPriceText) lockedPriceText.textContent = p.totalLabel;
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.textContent = 'Send ' + p.totalLabel + ' Push Prompt';
        }
        planCards.forEach(function (card) {
            if (card.getAttribute('data-plan-card') === p.code) {
                card.classList.add('qms-card--selected');
            } else {
                card.classList.remove('qms-card--selected');
            }
        });
        panel.hidden = false;
        if (phoneErr) phoneErr.textContent = '';
        if (shouldFocus) {
            panel.scrollIntoView({ behavior: 'smooth', block: 'center' });
            if (phoneInput) {
                setTimeout(function () { phoneInput.focus(); }, 180);
            }
        }
    }

    planButtons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            selectPlan(btn.getAttribute('data-select-plan') || '', true);
        });
    });

    provButtons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            setProvider(btn.getAttribute('data-provider') || 'MTN_RW', true);
        });
    });

    if (changePlanBtn) {
        changePlanBtn.addEventListener('click', function () {
            if (panel) panel.hidden = true;
            planCards.forEach(function (card) { card.classList.remove('qms-card--selected'); });
            var grid = document.getElementById('qms-plan-grid');
            if (grid) grid.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    }

    if (phoneInput) {
        phoneInput.addEventListener('input', function () {
            if (phoneErr) phoneErr.textContent = '';
            var raw = phoneInput.value || '';
            if (raw.trim() === '') {
                manualProviderOverride = false;
                return;
            }
            if (!manualProviderOverride) {
                var detected = detectProviderFromPhone(raw);
                if (detected) setProvider(detected, false);
            }
        });
    }

    if (pushForm) {
        pushForm.addEventListener('submit', function (ev) {
            var code = planCodeInput ? planCodeInput.value : '';
            if (!plans[code]) {
                ev.preventDefault();
                if (phoneErr) phoneErr.textContent = 'Please select a subscription pass first.';
                return;
            }
            var norm = normalizeDigits(phoneInput ? phoneInput.value : '');
            if (!/^2507[2389][0-9]{7}$/.test(norm)) {
                ev.preventDefault();
                if (phoneErr) {
                    phoneErr.textContent = 'Enter a valid 10-digit Rwanda MTN (078/079) or Airtel (072/073) number.';
                }
                if (phoneInput) phoneInput.focus();
                return;
            }
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.textContent = 'Sending push prompt…';
            }
        });
    }

    if (boot.initialPlan && plans[boot.initialPlan]) {
        setProvider(boot.initialProvider || 'MTN_RW', false);
        selectPlan(boot.initialPlan, false);
    }

    // Live Pending Payment Poller (every 4s, zero innerHTML)
    var box = document.getElementById('qms-pending-poll');
    if (!box) return;
    var txRef = box.getAttribute('data-tx-ref') || '';
    var pollUrl = box.getAttribute('data-poll-url') || '';
    var watchUrl = box.getAttribute('data-watch-url') || '/';
    var planName = box.getAttribute('data-plan-name') || 'Subscription';
    var remaining = parseInt(box.getAttribute('data-expires-sec') || '600', 10);
    var headEl = document.getElementById('qms-poll-headline');
    var subEl = document.getElementById('qms-poll-sub');
    var timerEl = document.getElementById('qms-poll-timer');
    var spinnerEl = document.getElementById('qms-poll-spinner');
    var actionsEl = document.getElementById('qms-poll-actions');
    var rcptBaseEl = document.getElementById('qms-rcpt-base');
    var rcptFeeEl = document.getElementById('qms-rcpt-fee');
    var rcptAddRowEl = document.getElementById('qms-rcpt-add-row');
    var rcptAddEl = document.getElementById('qms-rcpt-add');
    var rcptTotalLblEl = document.getElementById('qms-rcpt-total-lbl');
    var rcptTotalEl = document.getElementById('qms-rcpt-total');
    var stopped = false;

    function applyReceiptPricing(pr, isConfirmed) {
        if (!pr) return;
        if (rcptBaseEl && pr.base_label) rcptBaseEl.textContent = pr.base_label;
        if (rcptFeeEl && pr.fee_label) rcptFeeEl.textContent = pr.fee_label;
        if (rcptAddRowEl && rcptAddEl) {
            if (typeof pr.additional_fee === 'number' && pr.additional_fee > 0 && pr.additional_fee_label) {
                rcptAddRowEl.hidden = false;
                rcptAddEl.textContent = pr.additional_fee_label;
            } else {
                rcptAddRowEl.hidden = true;
            }
        }
        if (rcptTotalLblEl) {
            rcptTotalLblEl.textContent = isConfirmed ? 'Total Charged' : 'Total Being Charged';
        }
        if (rcptTotalEl && pr.total_label) {
            rcptTotalEl.textContent = (isConfirmed ? '✓ ' : '🔒 ') + pr.total_label;
        }
    }

    function fmt(sec) {
        var s = Math.max(0, sec);
        var m = Math.floor(s / 60);
        var r = s % 60;
        return (m < 10 ? '0' : '') + m + ':' + (r < 10 ? '0' : '') + r;
    }

    function clearNode(node) {
        if (!node) return;
        while (node.firstChild) node.removeChild(node.firstChild);
    }

    function showTerminalState(kind, headlineText, subText) {
        stopped = true;
        if (spinnerEl) spinnerEl.style.display = 'none';
        if (headEl) headEl.textContent = headlineText;
        if (subEl) subEl.textContent = subText;
        if (timerEl) timerEl.textContent = kind === 'confirmed' ? 'Paid' : '00:00';
        box.classList.remove('qms-pending-card--confirmed', 'qms-pending-card--failed');
        box.classList.add(kind === 'confirmed' ? 'qms-pending-card--confirmed' : 'qms-pending-card--failed');
        clearNode(actionsEl);
        if (kind === 'confirmed') {
            var watchLink = document.createElement('a');
            watchLink.className = 'qms-btn qms-btn--primary qms-btn--inline';
            watchLink.setAttribute('href', watchUrl);
            watchLink.textContent = 'Start Watching';
            if (actionsEl) actionsEl.appendChild(watchLink);
        } else {
            var retryBtn = document.createElement('a');
            retryBtn.className = 'qms-btn qms-btn--primary qms-btn--inline';
            retryBtn.setAttribute('href', boot.subscribeUrl || '/plugin/CustomPlatform/subscribe.php');
            retryBtn.textContent = 'Try Again';
            if (actionsEl) actionsEl.appendChild(retryBtn);
        }
    }

    function updateClock() {
        if (stopped) return;
        if (timerEl) timerEl.textContent = fmt(remaining);
        if (remaining <= 0) {
            showTerminalState(
                'failed',
                'Payment request expired',
                'Prompt expired before approval. No pass was activated — click Try Again below.'
            );
            return;
        }
        remaining -= 1;
    }

    function poll() {
        if (stopped || !txRef || !pollUrl) return;
        fetch(pollUrl + '?tx_ref=' + encodeURIComponent(txRef), { credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (data) {
                if (!data || !data.ok) return;
                if (data.pricing) {
                    applyReceiptPricing(data.pricing, data.status === 'paid');
                }
                if (data.status === 'paid') {
                    var confirmedPlan = data.plan_name || planName;
                    showTerminalState(
                        'confirmed',
                        'Payment Confirmed! Your ' + confirmedPlan + ' is active.',
                        'All PREMIUM movies, series, and offline downloads are unlocked on your account.'
                    );
                } else if (data.status === 'failed' || data.status === 'expired' || data.status === 'cancelled') {
                    showTerminalState(
                        'failed',
                        data.status === 'expired' ? 'Payment request expired' : 'Payment was not completed',
                        'Prompt cancelled, declined, or expired. No pass was activated.'
                    );
                } else if (typeof data.expires_in_sec === 'number') {
                    remaining = Math.min(remaining, data.expires_in_sec);
                }
            })
            .catch(function () { /* tolerate transient network hiccup */ });
    }

    updateClock();
    setInterval(updateClock, 1000);
    setInterval(poll, 4000);
    setTimeout(poll, 2000);
})();
</script>
</body>
</html>
