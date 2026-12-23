<?php
declare(strict_types=1);

/**
 * Branded Queue Movies Subscription & Checkout Landing Page (/plugin/CustomPlatform/subscribe.php).
 *
 * Displays subscription status, plan options, and live Mobile Money / Card payment hooks
 * (or clear manual approval instructions when live merchant keys are not configured yet).
 */

require_once dirname(__DIR__, 2) . '/videos/configuration.php';
require_once __DIR__ . '/Objects/VideoMeta.php';
require_once __DIR__ . '/CustomPlatform.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

CustomPlatformVideoMeta::ensureTables();

$brand = CustomPlatform::loadBrandConfig();
$appName = trim((string) ($brand['app_name'] ?? 'Queue Movies'));
$rootUrl = rtrim((string) ($global['webSiteRootURL'] ?? '/'), '/') . '/';

$isLoggedIn = class_exists('User') && User::isLogged();
$userId = $isLoggedIn ? (int) User::getId() : 0;
$userName = $isLoggedIn ? trim(strip_tags((string) User::getNameIdentification())) : '';
$userEmail = $isLoggedIn && method_exists('User', 'getEmail_') ? trim((string) User::getEmail_()) : '';
$isAdmin = $isLoggedIn && User::isAdmin();

$isActiveSubscriber = $isAdmin;
$expiresAt = '';
if ($isLoggedIn && !$isAdmin && $userId > 0) {
    $subRes = sqlDAL::readSql(
        "SELECT 1 AS found FROM users_has_users_groups uhg "
        . "INNER JOIN users_groups ug ON ug.id = uhg.users_groups_id "
        . "WHERE uhg.users_id = ? AND ug.group_name = 'Active Subscribers' LIMIT 1",
        'i',
        [$userId],
        true
    );
    $inGrp = $subRes && sqlDAL::fetchAssoc($subRes);
    if ($subRes) {
        sqlDAL::close($subRes);
    }

    $expRes = sqlDAL::readSql(
        'SELECT status, expires_at FROM custom_platform_user_subscriptions WHERE users_id = ? LIMIT 1',
        'i',
        [$userId],
        true
    );
    $expRow = $expRes ? sqlDAL::fetchAssoc($expRes) : null;
    if ($expRes) {
        sqlDAL::close($expRes);
    }
    if (is_array($expRow) && !empty($expRow['expires_at'])) {
        $expiresAt = (string) $expRow['expires_at'];
    }
    $isActiveSubscriber = $inGrp && !CustomPlatformVideoMeta::isSubscriptionExpired($userId);
}

// Detect whether live payment checkout links/merchant keys are configured (never print secrets)
$momoPayUrl = trim((string) (getenv('MOMO_PAYMENT_URL') ?: ''));
$cardPayUrl = trim((string) (getenv('CARD_PAYMENT_URL') ?: ''));
$hasLiveCheckout = ($momoPayUrl !== '' && preg_match('#^https://#i', $momoPayUrl))
    || ($cardPayUrl !== '' && preg_match('#^https://#i', $cardPayUrl));

$plans = [
    [
        'id' => 'monthly',
        'name' => 'Monthly Pass',
        'price' => '3,000 RWF / month',
        'days' => 30,
        'badge' => 'POPULAR',
        'features' => [
            'Unlimited Agasobanuye & HD movies',
            'Watch on Phone, Laptop & Smart TV',
            'Continue Watching sync & My List',
            'Cancel anytime — no hidden fees',
        ],
    ],
    [
        'id' => 'quarterly',
        'name' => '3-Month Pass',
        'price' => '8,000 RWF / 90 days',
        'days' => 90,
        'badge' => 'SAVE 11%',
        'features' => [
            'All Monthly Pass benefits for 90 days',
            'Instant access to every new Agasobanuye drop',
            'Priority Mobile Money / Card activation',
            'HD 720p & data-saving 480p adaptive streaming',
        ],
    ],
    [
        'id' => 'annual',
        'name' => 'Annual VIP',
        'price' => '28,000 RWF / year',
        'days' => 365,
        'badge' => 'BEST VALUE',
        'features' => [
            'Full 365-day uninterrupted cinema access',
            'Every series season & translator archive',
            'Lowest cost per month on ' . $appName,
            'Fast support & instant renewal',
        ],
    ],
];

$e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$cssVer = (string) (@filemtime(dirname(__DIR__, 2) . '/view/css/brand-theme.css') ?: '1');
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title><?php echo $e('Subscribe — ' . $appName); ?></title>
    <link rel="icon" type="image/png" href="<?php echo $e($rootUrl . 'view/img/brand/icon-192.png'); ?>" />
    <link rel="stylesheet" href="<?php echo $e($rootUrl . 'view/css/brand-theme.css?v=' . $cssVer); ?>" />
    <style>
        body { background: var(--brand-bg, #0B0F17); color: var(--brand-text, #F5F7FA); font-family: Inter, system-ui, -apple-system, sans-serif; margin: 0; }
        .qms-wrap { max-width: 1080px; margin: 0 auto; padding: 28px 20px 64px; }
        .qms-top { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding-bottom: 24px; border-bottom: 1px solid rgba(255,255,255,0.08); }
        .qms-brand { display: inline-flex; align-items: center; gap: 10px; text-decoration: none; color: #F5F7FA; font-weight: 800; font-size: 1.1rem; }
        .qms-brand img { height: 34px; width: auto; }
        .qms-hero { text-align: center; padding: 40px 12px 28px; }
        .qms-hero h1 { font-size: clamp(1.8rem, 4vw, 2.7rem); margin: 0 0 12px; font-weight: 900; letter-spacing: -0.02em; }
        .qms-hero p { color: #9CA3AF; max-width: 620px; margin: 0 auto; font-size: 1.02rem; line-height: 1.6; }
        .qms-status { background: #141A26; border: 1px solid rgba(84,210,242,0.28); border-radius: 14px; padding: 18px 22px; margin: 0 auto 28px; max-width: 760px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 14px; }
        .qms-status--active { border-color: rgba(34,197,94,0.45); }
        .qms-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(270px, 1fr)); gap: 20px; margin-top: 20px; }
        .qms-card { background: #141A26; border: 1px solid rgba(255,255,255,0.1); border-radius: 16px; padding: 26px 22px; display: flex; flex-direction: column; gap: 14px; }
        .qms-card--featured { border-color: var(--brand-primary, #E43425); box-shadow: 0 12px 32px rgba(228,52,37,0.16); }
        .qms-badge { display: inline-block; align-self: flex-start; font-size: 0.72rem; font-weight: 800; letter-spacing: 0.06em; padding: 4px 10px; border-radius: 999px; background: rgba(228,52,37,0.18); color: #FF7B72; }
        .qms-price { font-size: 1.55rem; font-weight: 900; color: #FFFFFF; }
        .qms-list { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 9px; color: #D1D5DB; font-size: 0.92rem; flex: 1; }
        .qms-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; padding: 12px 18px; border-radius: 10px; font-weight: 800; text-decoration: none; border: 0; cursor: pointer; font-size: 0.94rem; transition: transform 0.16s ease; }
        .qms-btn:focus-visible { outline: 2px solid var(--brand-accent, #54D2F2); outline-offset: 2px; }
        .qms-btn--primary { background: var(--brand-primary, #E43425); color: #FFFFFF; }
        .qms-btn--secondary { background: rgba(255,255,255,0.09); color: #F5F7FA; }
        .qms-note { margin-top: 28px; background: #111622; border: 1px solid rgba(255,255,255,0.08); border-radius: 14px; padding: 20px 22px; color: #D1D5DB; line-height: 1.65; font-size: 0.93rem; }
        .qms-note strong { color: #FFFFFF; }
        .qms-foot { margin-top: 36px; text-align: center; font-size: 0.85rem; color: #9CA3AF; display: flex; flex-wrap: wrap; justify-content: center; gap: 18px; }
        .qms-foot a { color: #9CA3AF; text-decoration: none; }
        .qms-foot a:hover { color: #FFFFFF; }
    </style>
</head>
<body>
<div class="qms-wrap">
    <header class="qms-top">
        <a class="qms-brand" href="<?php echo $e($rootUrl); ?>">
            <img src="<?php echo $e($rootUrl . 'view/img/brand/logo-navbar.png'); ?>" alt="<?php echo $e($appName); ?>" />
            <span><?php echo $e($appName); ?></span>
        </a>
        <div style="display:flex;gap:10px;align-items:center;">
            <a class="qms-btn qms-btn--secondary" href="<?php echo $e($rootUrl); ?>">← Back to Catalog</a>
            <?php if (!$isLoggedIn): ?>
                <a class="qms-btn qms-btn--primary" href="<?php echo $e($rootUrl . 'user'); ?>">Sign In</a>
            <?php endif; ?>
        </div>
    </header>

    <section class="qms-hero">
        <h1>Unlock Unlimited <?php echo $e($appName); ?></h1>
        <p>Stream full-length Agasobanuye releases, Action blockbusters, Series, and Comedy in crisp adaptive HD on any device.</p>
    </section>

    <div class="qms-status <?php echo $isActiveSubscriber ? 'qms-status--active' : ''; ?>">
        <div>
            <?php if ($isActiveSubscriber): ?>
                <strong>Active Subscriber<?php echo $userName !== '' ? ' — ' . $e($userName) : ''; ?></strong>
                <div style="color:#9CA3AF;font-size:0.9rem;margin-top:4px;">
                    Your account has full streaming access<?php echo $expiresAt !== '' ? ' through ' . $e($expiresAt) : ''; ?>.
                </div>
            <?php elseif ($isLoggedIn): ?>
                <strong>Signed in as <?php echo $e($userName); ?> (Account ID #<?php echo $userId; ?>)</strong>
                <div style="color:#9CA3AF;font-size:0.9rem;margin-top:4px;">
                    Choose a plan below to activate your Active Subscriber pass immediately.
                </div>
            <?php else: ?>
                <strong>Sign in or create an account first</strong>
                <div style="color:#9CA3AF;font-size:0.9rem;margin-top:4px;">
                    Your subscription is linked directly to your <?php echo $e($appName); ?> account across TV, web, and phone.
                </div>
            <?php endif; ?>
        </div>
        <?php if ($isActiveSubscriber): ?>
            <a class="qms-btn qms-btn--primary" href="<?php echo $e($rootUrl); ?>">Start Watching</a>
        <?php elseif (!$isLoggedIn): ?>
            <a class="qms-btn qms-btn--primary" href="<?php echo $e($rootUrl . 'user'); ?>">Sign In / Register</a>
        <?php endif; ?>
    </div>

    <div class="qms-grid">
        <?php foreach ($plans as $idx => $plan): ?>
            <article class="qms-card <?php echo $idx === 0 ? 'qms-card--featured' : ''; ?>">
                <span class="qms-badge"><?php echo $e($plan['badge']); ?></span>
                <h2 style="margin:0;font-size:1.25rem;"><?php echo $e($plan['name']); ?></h2>
                <div class="qms-price"><?php echo $e($plan['price']); ?></div>
                <ul class="qms-list">
                    <?php foreach ($plan['features'] as $feat): ?>
                        <li>✓ <?php echo $e($feat); ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php if (!$isLoggedIn): ?>
                    <a class="qms-btn qms-btn--primary" href="<?php echo $e($rootUrl . 'user'); ?>">Sign In to Subscribe</a>
                <?php elseif ($hasLiveCheckout): ?>
                    <?php if ($momoPayUrl !== ''): ?>
                        <?php $sep = str_contains($momoPayUrl, '?') ? '&' : '?'; ?>
                        <a class="qms-btn qms-btn--primary" href="<?php echo $e($momoPayUrl . $sep . 'plan=' . rawurlencode($plan['id']) . '&user_id=' . $userId); ?>" rel="noopener noreferrer">
                            Pay with Mobile Money
                        </a>
                    <?php endif; ?>
                    <?php if ($cardPayUrl !== ''): ?>
                        <?php $sep2 = str_contains($cardPayUrl, '?') ? '&' : '?'; ?>
                        <a class="qms-btn qms-btn--secondary" href="<?php echo $e($cardPayUrl . $sep2 . 'plan=' . rawurlencode($plan['id']) . '&user_id=' . $userId); ?>" rel="noopener noreferrer">
                            Pay with Card
                        </a>
                    <?php endif; ?>
                <?php else: ?>
                    <a class="qms-btn qms-btn--primary" href="#manual-activation">Activate via Mobile Money</a>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>

    <section class="qms-note" id="manual-activation">
        <?php if ($hasLiveCheckout): ?>
            <strong>Automatic Activation:</strong> Once your Mobile Money or Card payment succeeds, your account is upgraded automatically within seconds via our verified payment webhook.
        <?php else: ?>
            <strong>Manual Mobile Money Activation (Pre-Launch / Direct Approval):</strong>
            Live automated card/MoMo checkout links are pending merchant configuration. To activate a subscription today, contact support with your
            <strong>Account ID (#<?php echo $userId > 0 ? $userId : 'Sign in first'; ?>)</strong><?php echo $userEmail !== '' ? ' (' . $e($userEmail) . ')' : ''; ?>
            and payment reference so an administrator can grant your <strong>+30 Days Access</strong> immediately in the Queue Movies Admin Console.
            <div style="margin-top:12px;">
                <a class="qms-btn qms-btn--secondary" href="<?php echo $e($rootUrl . 'contact'); ?>">Contact Support for Activation</a>
            </div>
        <?php endif; ?>
    </section>

    <footer class="qms-foot">
        <a href="<?php echo $e($rootUrl . 'plugin/CustomPlatform/pages/terms.php'); ?>">Terms of Service</a>
        <a href="<?php echo $e($rootUrl . 'plugin/CustomPlatform/pages/privacy.php'); ?>">Privacy Policy</a>
        <a href="<?php echo $e($rootUrl . 'plugin/CustomPlatform/pages/refunds.php'); ?>">Refund Policy</a>
        <a href="<?php echo $e($rootUrl . 'plugin/CustomPlatform/pages/dmca.php'); ?>">Copyright / DMCA</a>
        <a href="<?php echo $e($rootUrl . 'contact'); ?>">Contact</a>
    </footer>
</div>
</body>
</html>
