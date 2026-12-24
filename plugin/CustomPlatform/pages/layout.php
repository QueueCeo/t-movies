<?php
declare(strict_types=1);

/**
 * Shared Branded Layout Shell for Queue Movies Legal & Information Pages.
 */

function cp_render_legal_page(string $pageTitle, string $eyebrow, array $sections, bool $showLegalDraftBanner = true): void
{
    global $global;
    $brand = CustomPlatform::loadBrandConfig();
    $appName = trim((string) ($brand['app_name'] ?? 'Queue Movies'));
    $rootUrl = rtrim((string) ($global['webSiteRootURL'] ?? '/'), '/') . '/';
    $cssVer = (string) (@filemtime(dirname(__DIR__, 3) . '/view/css/brand-theme.css') ?: '1');
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    ?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title><?php echo $e($pageTitle . ' — ' . $appName); ?></title>
    <link rel="icon" type="image/png" href="<?php echo $e($rootUrl . 'view/img/brand/icon-192.png'); ?>" />
    <link rel="stylesheet" href="<?php echo $e($rootUrl . 'view/css/brand-theme.css?v=' . $cssVer); ?>" />
    <style>
        body { background: var(--brand-bg, #0B0F17); color: var(--brand-text, #F5F7FA); font-family: Inter, system-ui, -apple-system, sans-serif; margin: 0; line-height: 1.65; }
        .qmp-wrap { max-width: 860px; margin: 0 auto; padding: 28px 20px 64px; }
        .qmp-top { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding-bottom: 20px; border-bottom: 1px solid rgba(255,255,255,0.08); }
        .qmp-brand { display: inline-flex; align-items: center; gap: 10px; text-decoration: none; color: #F5F7FA; font-weight: 800; }
        .qmp-brand img { height: 32px; width: auto; }
        .qmp-back { color: #D1D5DB; text-decoration: none; font-size: 0.9rem; font-weight: 600; padding: 8px 14px; border-radius: 8px; background: rgba(255,255,255,0.08); }
        .qmp-back:hover { color: #FFFFFF; background: rgba(255,255,255,0.14); }
        .qmp-banner { margin: 22px 0 0; padding: 14px 16px; border-radius: 10px; background: rgba(245,158,11,0.12); border: 1px solid rgba(245,158,11,0.38); color: #FCD34D; font-size: 0.9rem; }
        .qmp-head { margin: 32px 0 24px; }
        .qmp-eyebrow { font-size: 0.78rem; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase; color: var(--brand-accent, #54D2F2); }
        .qmp-head h1 { margin: 8px 0 0; font-size: clamp(1.7rem, 3.6vw, 2.3rem); font-weight: 900; }
        .qmp-sec { background: #141A26; border: 1px solid rgba(255,255,255,0.08); border-radius: 14px; padding: 22px 24px; margin-bottom: 16px; }
        .qmp-sec h2 { margin: 0 0 10px; font-size: 1.12rem; color: #FFFFFF; }
        .qmp-sec p { margin: 0; color: #D1D5DB; font-size: 0.96rem; }
        .qmp-foot { margin-top: 32px; padding-top: 20px; border-top: 1px solid rgba(255,255,255,0.08); display: flex; flex-wrap: wrap; gap: 18px; font-size: 0.86rem; color: #9CA3AF; }
        .qmp-foot a { color: #9CA3AF; text-decoration: none; }
        .qmp-foot a:hover { color: #FFFFFF; }
    </style>
</head>
<body>
<div class="qmp-wrap">
    <header class="qmp-top">
        <a class="qmp-brand" href="<?php echo $e($rootUrl); ?>">
            <img src="<?php echo $e($rootUrl . 'view/img/brand/logo-navbar.png'); ?>" alt="<?php echo $e($appName); ?>" />
            <span><?php echo $e($appName); ?></span>
        </a>
        <a class="qmp-back" href="<?php echo $e($rootUrl); ?>">← Back to Catalog</a>
    </header>

    <?php if ($showLegalDraftBanner): ?>
        <div class="qmp-banner">
            <strong>[OWNER: review/replace with final legal text]</strong> — This page is a branded production compliance template ready for your legal counsel and company details before public launch.
        </div>
    <?php endif; ?>

    <div class="qmp-head">
        <div class="qmp-eyebrow"><?php echo $e($eyebrow); ?></div>
        <h1><?php echo $e($pageTitle); ?></h1>
    </div>

    <?php foreach ($sections as $sec): ?>
        <section class="qmp-sec">
            <h2><?php echo $e((string) ($sec['heading'] ?? '')); ?></h2>
            <p><?php echo $e((string) ($sec['body'] ?? '')); ?></p>
        </section>
    <?php endforeach; ?>

    <footer class="qmp-foot">
        <a href="<?php echo $e($rootUrl . 'plugin/CustomPlatform/pages/about.php'); ?>">About</a>
        <a href="<?php echo $e($rootUrl . 'plugin/CustomPlatform/pages/terms.php'); ?>">Terms of Service</a>
        <a href="<?php echo $e($rootUrl . 'plugin/CustomPlatform/pages/privacy.php'); ?>">Privacy Policy</a>
        <a href="<?php echo $e($rootUrl . 'plugin/CustomPlatform/pages/refunds.php'); ?>">Refund Policy</a>
        <a href="<?php echo $e($rootUrl . 'plugin/CustomPlatform/pages/dmca.php'); ?>">Copyright / DMCA</a>
        <a href="<?php echo $e($rootUrl . 'contact'); ?>">Contact</a>
    </footer>
</div>
</body>
</html>
    <?php
}
