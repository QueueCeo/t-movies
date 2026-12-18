<?php
declare(strict_types=1);

/**
 * Queue Movies Branded Admin Console (/plugin/CustomPlatform/admin/)
 *
 * Security Guardrails:
 * - Strictly checks authenticated session + User::isAdmin() server-side BEFORE any HTML output.
 * - Returns HTTP 403 immediately for guests or non-admin users (never leaks admin UI or redirects to 200).
 * - Emits X-Content-Type-Options: nosniff, Cache-Control: no-store, X-Robots-Tag: noindex, nofollow.
 * - Never exposes secrets; passes only a time-limited CSRF globalToken to admin.js.
 */

require_once dirname(__DIR__, 3) . '/videos/configuration.php';
require_once dirname(__DIR__) . '/Objects/VideoMeta.php';
require_once dirname(__DIR__) . '/CustomPlatform.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Robots-Tag: noindex, nofollow');

// Mandatory auth check strictly BEFORE any HTML rendering or try/catch
if (!class_exists('User') || !User::isLogged() || !User::isAdmin()) {
    _error_log(
        'CustomPlatform admin HTML unauthorized access attempt from ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
        AVideoLog::$SECURITY
    );
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    $loginHref = htmlspecialchars(rtrim((string) ($global['webSiteRootURL'] ?? '/'), '/') . '/user', ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow">'
        . '<title>403 Forbidden — Admin Access Required</title>'
        . '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0B0F17;color:#F5F7FA;font-family:Inter,system-ui,sans-serif;}'
        . '.box{max-width:420px;padding:32px;border-radius:14px;background:#141A26;border:1px solid rgba(255,255,255,.1);text-align:center;}'
        . 'a{display:inline-block;margin-top:16px;padding:10px 20px;border-radius:8px;background:#E43425;color:#fff;text-decoration:none;font-weight:700;}</style></head>'
        . '<body><div class="box"><h1>403 Forbidden</h1><p>Administrator sign-in is required to open the Queue Movies Admin Console.</p>'
        . '<a href="' . $loginHref . '">Sign In as Admin</a></div></body></html>';
    exit;
}

header('Content-Type: text/html; charset=utf-8');

CustomPlatformVideoMeta::ensureTables();
$brand = CustomPlatform::loadBrandConfig();
$appName = (string) ($brand['app_name'] ?? 'Queue Movies');
$rootUrl = rtrim((string) ($global['webSiteRootURL'] ?? '/'), '/') . '/';

$boot = [
    'appName' => $appName,
    'adminName' => trim(strip_tags((string) User::getNameIdentification())),
    'csrfToken' => function_exists('getToken') ? getToken(1800) : '',
    'apiUrl' => $rootUrl . 'plugin/CustomPlatform/admin/api.json.php',
    'homeUrl' => $rootUrl,
    'nativeAdminUrl' => $rootUrl . 'admin/',
    'logoUrl' => $rootUrl . 'view/img/brand/logo-navbar.png',
    'fallbackLogoUrl' => $rootUrl . 'brand/logo.png',
];
$bootJson = json_encode($boot, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="robots" content="noindex, nofollow" />
    <title><?php echo htmlspecialchars($appName . ' — Admin Console', ENT_QUOTES, 'UTF-8'); ?></title>
    <link rel="icon" type="image/png" href="<?php echo htmlspecialchars($rootUrl . 'view/img/brand/icon-192.png', ENT_QUOTES, 'UTF-8'); ?>" />
    <link rel="stylesheet" href="<?php echo htmlspecialchars($rootUrl . 'view/css/brand-theme.css', ENT_QUOTES, 'UTF-8'); ?>" />
    <link rel="stylesheet" href="<?php echo htmlspecialchars($rootUrl . 'plugin/CustomPlatform/admin/admin.css', ENT_QUOTES, 'UTF-8'); ?>" />
</head>
<body class="qma-body">
    <div id="qma-root" class="qma-shell"></div>
    <script>window.QM_ADMIN_BOOT = <?php echo $bootJson !== false ? $bootJson : '{}'; ?>;</script>
    <script defer src="<?php echo htmlspecialchars($rootUrl . 'plugin/CustomPlatform/admin/admin.js', ENT_QUOTES, 'UTF-8'); ?>"></script>
</body>
</html>
