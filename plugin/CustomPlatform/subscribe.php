<?php
declare(strict_types=1);

/**
 * Branded Queue Movies Subscription, Flutterwave Checkout (MTN MoMo + Airtel Money + Card),
 * Server-Side Return Verification, and Active Device Slot Management (/plugin/CustomPlatform/subscribe.php).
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
$gatewayReady = $gateway->isConfigured();

$isLoggedIn = class_exists('User') && User::isLogged();
$userId = $isLoggedIn ? (int) User::getId() : 0;
$userName = $isLoggedIn ? trim(strip_tags((string) User::getNameIdentification())) : '';
$userEmail = $isLoggedIn && method_exists('User', 'getEmail_') ? trim((string) User::getEmail_()) : '';
$isAdmin = $isLoggedIn && User::isAdmin();
$currentDeviceId = CustomPlatformVideoMeta::resolveDeviceId(true);

$flashType = '';
$flashMsg = '';

// Handle CSRF-protected POST actions (start_checkout or disconnect_device)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!$isLoggedIn || $userId <= 0) {
        header('Location: ' . $rootUrl . 'user');
        exit;
    }
    if (!function_exists('isGlobalTokenValid') || !isGlobalTokenValid()) {
        http_response_code(403);
        $flashType = 'error';
        $flashMsg = 'Security token expired. Please refresh and try again.';
    } else {
        $postAction = trim((string) ($_POST['sub_action'] ?? ''));

        if ($postAction === 'disconnect_device') {
            $targetDevice = trim((string) ($_POST['device_id'] ?? ''));
            if (CustomPlatformVideoMeta::disconnectDevice($userId, $targetDevice)) {
                $flashType = 'success';
                $flashMsg = 'Device disconnected. That streaming slot is now free.';
            } else {
                $flashType = 'error';
                $flashMsg = 'Unable to disconnect device.';
            }
        } elseif ($postAction === 'start_checkout') {
            $planCode = strtolower(trim((string) ($_POST['plan_code'] ?? '')));
            $selectedPlan = CustomPlatformPlans::get($planCode);
            if ($selectedPlan === null) {
                $flashType = 'error';
                $flashMsg = 'Invalid subscription plan selected.';
            } elseif (!$gatewayReady) {
                $flashType = 'info';
                $flashMsg = 'Online checkout activating soon — see manual MTN MoMo / Airtel Money instructions below.';
            } else {
                $txRef = 'QM_' . $userId . '_' . strtoupper($selectedPlan['code']) . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4));
                $expectedAmount = (int) $selectedPlan['price'];
                $currency = (string) $selectedPlan['currency'];
                $providerCode = $gateway->getProviderCode();

                sqlDAL::writeSql(
                    "INSERT INTO custom_platform_orders (tx_ref, users_id, plan_code, expected_amount, currency, provider, status, created_at) "
                    . "VALUES (?, ?, ?, ?, ?, ?, 'pending', NOW())",
                    'sisiss',
                    [$txRef, $userId, $selectedPlan['code'], $expectedAmount, $currency, $providerCode]
                );

                $redirectUrl = $rootUrl . 'plugin/CustomPlatform/subscribe.php';
                $checkout = $gateway->createCheckoutSession(
                    [
                        'tx_ref' => $txRef,
                        'expected_amount' => $expectedAmount,
                        'currency' => $currency,
                        'plan_code' => $selectedPlan['code'],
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
                    header('Location: ' . $checkout['checkout_url']);
                    exit;
                }
                $flashType = 'error';
                $flashMsg = (string) ($checkout['error'] ?? 'Unable to initialize checkout. Please try again.');
            }
        }
    }
}

// Handle Flutterwave redirect return URL strictly via server-to-server verification (NEVER trust query params alone!)
$retTxRef = trim((string) (filter_input(INPUT_GET, 'tx_ref', FILTER_DEFAULT) ?? ''));
$retTxId = trim((string) (filter_input(INPUT_GET, 'transaction_id', FILTER_DEFAULT) ?? ''));
if ($retTxRef !== '' && preg_match('/^[a-zA-Z0-9_-]{6,128}$/', $retTxRef)) {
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
                $verifyRes = CustomPlatformWebhookProcessor::verifyAndFulfillOrder(
                    $db,
                    $gateway,
                    $retTxRef,
                    $retTxId !== '' ? $retTxId : null,
                    $gateway->getProviderCode() . '_return',
                    'charge.completed'
                );
                $db->close();
                if ($verifyRes['http_code'] === 200 && !empty($verifyRes['payload']['ok'])) {
                    $flashType = 'success';
                    $flashMsg = !empty($verifyRes['payload']['duplicate'])
                        ? 'Your payment was already confirmed and your subscription is active!'
                        : 'Payment verified! Your Queue Movies pass is now active.';
                } else {
                    $flashType = 'error';
                    $flashMsg = 'Payment could not be verified yet. If you were charged, your pass will activate automatically via webhook within moments.';
                }
            } catch (Throwable $e) {
                _error_log('CustomPlatform subscribe return verify error: ' . $e->getMessage(), AVideoLog::$ERROR);
                $flashType = 'error';
                $flashMsg = 'Unable to verify payment right now. Please refresh in a moment.';
            }
        }
    }
}

$subRow = ($isLoggedIn && $userId > 0) ? CustomPlatformVideoMeta::getUserSubscription($userId) : null;
$isActiveSubscriber = $isAdmin || ($isLoggedIn && $userId > 0 && CustomPlatformVideoMeta::isSubscriptionActive($userId));
$activePlanCode = is_array($subRow) ? trim((string) ($subRow['plan_code'] ?? '')) : '';
$activePlan = $activePlanCode !== '' ? CustomPlatformPlans::get($activePlanCode) : null;
$maxDevices = $isAdmin ? 99 : ($isLoggedIn && $userId > 0 ? CustomPlatformVideoMeta::getMaxDevicesForUser($userId) : 1);
$expiresAt = is_array($subRow) && !empty($subRow['expires_at']) ? (string) $subRow['expires_at'] : '';
$activeDevices = ($isLoggedIn && $userId > 0) ? CustomPlatformVideoMeta::listActiveDevices($userId) : [];

$csrfToken = function_exists('getToken') ? getToken(600) : '';
$cssVer = (string) (@filemtime(dirname(__DIR__, 2) . '/view/css/brand-theme.css') ?: '1');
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
        .qms-hero { text-align: center; padding: 36px 12px 22px; }
        .qms-hero h1 { font-size: clamp(1.8rem, 4vw, 2.7rem); margin: 0 0 12px; font-weight: 900; letter-spacing: -0.02em; }
        .qms-hero p { color: #9CA3AF; max-width: 650px; margin: 0 auto; font-size: 1.01rem; line-height: 1.6; }
        .qms-pay-pills { display: flex; flex-wrap: wrap; justify-content: center; gap: 10px; margin-top: 18px; }
        .qms-pay-pill { display: inline-flex; align-items: center; gap: 6px; padding: 6px 13px; border-radius: 999px; font-size: 0.82rem; font-weight: 700; background: #141A26; border: 1px solid rgba(255,255,255,0.12); color: #F5F7FA; }
        .qms-pay-pill--mtn { border-color: rgba(250,204,21,0.55); color: #FDE047; }
        .qms-pay-pill--airtel { border-color: rgba(239,68,68,0.55); color: #FCA5A5; }
        .qms-flash { max-width: 780px; margin: 0 auto 22px; padding: 14px 18px; border-radius: 12px; font-size: 0.94rem; font-weight: 600; }
        .qms-flash--success { background: rgba(16,185,129,0.15); border: 1px solid rgba(16,185,129,0.45); color: #6EE7B7; }
        .qms-flash--error { background: rgba(239,68,68,0.15); border: 1px solid rgba(239,68,68,0.45); color: #FCA5A5; }
        .qms-flash--info { background: rgba(84,210,242,0.12); border: 1px solid rgba(84,210,242,0.4); color: #7DD3FC; }
        .qms-status { background: #141A26; border: 1px solid rgba(84,210,242,0.28); border-radius: 14px; padding: 18px 22px; margin: 0 auto 26px; max-width: 820px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 14px; }
        .qms-status--active { border-color: rgba(34,197,94,0.48); }
        .qms-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 20px; margin-top: 20px; }
        .qms-card { background: #141A26; border: 1px solid rgba(255,255,255,0.1); border-radius: 16px; padding: 26px 22px; display: flex; flex-direction: column; gap: 14px; }
        .qms-card--featured { border-color: var(--brand-primary, #E43425); box-shadow: 0 14px 36px rgba(228,52,37,0.18); }
        .qms-badge { display: inline-block; align-self: flex-start; font-size: 0.72rem; font-weight: 800; letter-spacing: 0.06em; padding: 4px 10px; border-radius: 999px; background: rgba(228,52,37,0.18); color: #FF7B72; }
        .qms-badge--best { background: rgba(245,158,11,0.2); color: #FCD34D; }
        .qms-price { font-size: 1.7rem; font-weight: 900; color: #FFFFFF; font-variant-numeric: tabular-nums; }
        .qms-submeta { font-size: 0.86rem; color: #54D2F2; font-weight: 700; }
        .qms-list { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 9px; color: #D1D5DB; font-size: 0.92rem; flex: 1; }
        .qms-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; padding: 12px 18px; border-radius: 10px; font-weight: 800; text-decoration: none; border: 0; cursor: pointer; font-size: 0.94rem; width: 100%; box-sizing: border-box; }
        .qms-btn--inline { width: auto; }
        .qms-btn:focus-visible { outline: 2px solid var(--brand-accent, #54D2F2); outline-offset: 2px; }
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
                <a class="qms-btn qms-btn--primary qms-btn--inline" href="<?php echo htmlspecialchars($rootUrl . 'user', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Sign In</a>
            <?php endif; ?>
        </div>
    </header>

    <section class="qms-hero">
        <h1>Simple Passes for Unlimited <?php echo htmlspecialchars($appName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></h1>
        <p>Pay fast with MTN MoMo, Airtel Money, or Card. Watch all FREE titles anytime with no account, or unlock every PREMIUM Agasobanuye release, offline downloads, and multi-device streaming.</p>
        <div class="qms-pay-pills">
            <span class="qms-pay-pill qms-pay-pill--mtn">MTN MoMo Rwanda</span>
            <span class="qms-pay-pill qms-pay-pill--airtel">Airtel Money Rwanda</span>
            <span class="qms-pay-pill">Visa / Mastercard</span>
        </div>
    </section>

    <?php if ($flashMsg !== ''): ?>
        <div class="qms-flash qms-flash--<?php echo htmlspecialchars($flashType ?: 'info', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" role="status">
            <?php echo htmlspecialchars($flashMsg, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
        </div>
    <?php endif; ?>

    <div class="qms-status <?php echo $isActiveSubscriber ? 'qms-status--active' : ''; ?>">
        <div>
            <?php if ($isActiveSubscriber): ?>
                <strong>Active <?php echo htmlspecialchars($activePlan ? $activePlan['name'] : ($isAdmin ? 'Admin' : 'Subscriber'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?> Pass<?php echo $userName !== '' ? ' — ' . htmlspecialchars($userName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : ''; ?></strong>
                <div style="color:#9CA3AF;font-size:0.9rem;margin-top:4px;">
                    Device limit: <strong><?php echo $isAdmin ? 'Unlimited' : ($maxDevices . ' simultaneous ' . ($maxDevices === 1 ? 'device' : 'devices')); ?></strong>
                    <?php if ($expiresAt !== ''): ?> • Expires: <strong><?php echo htmlspecialchars($expiresAt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></strong><?php endif; ?>
                </div>
            <?php elseif ($isLoggedIn): ?>
                <strong>Signed in as <?php echo htmlspecialchars($userName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?> (Account #<?php echo $userId; ?>)</strong>
                <div style="color:#9CA3AF;font-size:0.9rem;margin-top:4px;">
                    Pick a Daily, Weekly, or Monthly pass below to unlock all PREMIUM movies and offline downloads.
                </div>
            <?php else: ?>
                <strong>Sign in or create a free account to subscribe</strong>
                <div style="color:#9CA3AF;font-size:0.9rem;margin-top:4px;">
                    FREE titles play immediately with no sign-in. Sign in to activate a PREMIUM pass across your devices.
                </div>
            <?php endif; ?>
        </div>
        <?php if ($isActiveSubscriber): ?>
            <a class="qms-btn qms-btn--primary qms-btn--inline" href="<?php echo htmlspecialchars($rootUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Start Watching</a>
        <?php elseif (!$isLoggedIn): ?>
            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                <a class="qms-btn qms-btn--primary qms-btn--inline" href="<?php echo htmlspecialchars($rootUrl . 'plugin/CustomPlatform/signup.php?redirectUri=' . rawurlencode('/plugin/CustomPlatform/subscribe.php'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Create Account</a>
                <a class="qms-btn qms-btn--secondary qms-btn--inline" href="<?php echo htmlspecialchars($rootUrl . 'user?redirectUri=' . rawurlencode('/plugin/CustomPlatform/subscribe.php'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Sign In</a>
            </div>
        <?php endif; ?>
    </div>

    <div class="qms-grid">
        <?php foreach ($plans as $plan): ?>
            <?php
                $isMonthly = $plan['code'] === 'monthly';
                $devLabel = $plan['max_devices'] === 1 ? '1 device at a time' : ($plan['max_devices'] . ' devices at once');
                $durLabel = $plan['duration_days'] === 1 ? '24 hours (1 day)' : ($plan['duration_days'] . ' days');
            ?>
            <article class="qms-card <?php echo $isMonthly ? 'qms-card--featured' : ''; ?>">
                <?php if ($plan['badge'] !== ''): ?>
                    <span class="qms-badge <?php echo $isMonthly ? 'qms-badge--best' : ''; ?>"><?php echo htmlspecialchars($plan['badge'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span>
                <?php endif; ?>
                <h2 style="margin:0;font-size:1.28rem;"><?php echo htmlspecialchars($plan['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></h2>
                <div class="qms-price"><?php echo htmlspecialchars(CustomPlatformPlans::formatAmount((int) $plan['price'], (string) $plan['currency']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></div>
                <div class="qms-submeta"><?php echo htmlspecialchars($durLabel . ' • ' . $devLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></div>
                <ul class="qms-list">
                    <li>✓ Unlimited PREMIUM Agasobanuye &amp; HD movies</li>
                    <li>✓ Watch on <?php echo htmlspecialchars($devLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></li>
                    <li>✓ In-app encrypted offline downloads</li>
                    <li>✓ Pay via MTN MoMo, Airtel Money, or Card</li>
                </ul>
                <?php if (!$isLoggedIn): ?>
                    <a class="qms-btn qms-btn--primary" href="<?php echo htmlspecialchars($rootUrl . 'user', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Sign In to Choose <?php echo htmlspecialchars($plan['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></a>
                <?php elseif ($gatewayReady): ?>
                    <form method="post" action="<?php echo htmlspecialchars($rootUrl . 'plugin/CustomPlatform/subscribe.php', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" style="margin:0;">
                        <input type="hidden" name="globalToken" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
                        <input type="hidden" name="sub_action" value="start_checkout" />
                        <input type="hidden" name="plan_code" value="<?php echo htmlspecialchars($plan['code'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" />
                        <button type="submit" class="qms-btn qms-btn--primary">
                            Pay <?php echo htmlspecialchars(CustomPlatformPlans::formatAmount((int) $plan['price'], (string) $plan['currency']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?> (MoMo / Airtel / Card)
                        </button>
                    </form>
                <?php else: ?>
                    <a class="qms-btn qms-btn--secondary" href="#manual-activation">Online checkout activating soon</a>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>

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
            <h2>Online Checkout Activating Soon</h2>
            <p style="color:#D1D5DB;margin:0;font-size:0.94rem;line-height:1.65;">
                Automated Flutterwave checkout (MTN MoMo, Airtel Money &amp; Card) will activate as soon as live merchant keys are connected.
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
</body>
</html>
