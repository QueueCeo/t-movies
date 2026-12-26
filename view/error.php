<?php
global $global, $config;
if (!isset($global['systemRootPath'])) {
    $configFile = '../videos/configuration.php';
    if (file_exists($configFile)) {
        require_once $configFile;
    } else {
        header($_SERVER['SERVER_PROTOCOL'] . ' 500 Internal Server Error', true, 500);
        include '../view/maintanance.html';
        exit;
    }
}
header("HTTP/1.0 404 Not Found");
?>
<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="#0B0F17">
        <meta name="robots" content="noindex">
        <title><?php echo __("Page not found"); ?></title>
        <link rel="icon" type="image/png" href="<?php echo $global['webSiteRootURL']; ?>view/img/brand/icon-192.png">
        <link rel="stylesheet" href="<?php echo $global['webSiteRootURL']; ?>view/css/brand-theme.css">
        <style>
            *, *::before, *::after { box-sizing: border-box; }
            html, body { height: 100%; margin: 0; }
            body {
                background: radial-gradient(ellipse at 50% 0%, #1b2436 0%, #0B0F17 62%) fixed;
                color: var(--brand-text, #F5F7FA);
                font-family: var(--brand-font, "Inter", -apple-system, "Segoe UI", sans-serif);
                -webkit-font-smoothing: antialiased;
                display: flex; align-items: center; justify-content: center;
                padding: 24px;
            }
            ::selection { background: rgba(228, 52, 37, .45); color: #fff; }
            .qm-404 { width: 100%; max-width: 560px; text-align: center; }
            .qm-404 img.logo { height: 46px; width: auto; margin-bottom: 28px; }
            .qm-404 .code {
                font-size: clamp(72px, 18vw, 128px); font-weight: 900; line-height: 1; letter-spacing: -.04em;
                background: linear-gradient(90deg, var(--brand-primary, #E43425), var(--brand-accent, #54D2F2));
                -webkit-background-clip: text; background-clip: text; color: transparent;
            }
            .qm-404 h1 { margin: 14px 0 10px; font-size: clamp(22px, 5vw, 30px); font-weight: 800; letter-spacing: -.01em; }
            .qm-404 p { margin: 0 0 8px; color: var(--brand-muted, #9CA3AF); font-size: 15px; line-height: 1.6; }
            .qm-404 form { margin: 26px 0 22px; }
            .qm-404 input[type="text"] {
                width: 100%; height: 50px; padding: 0 18px; border-radius: 999px;
                background: var(--brand-surface, #141A26); color: var(--brand-text, #F5F7FA);
                border: 1px solid var(--brand-border, rgba(255,255,255,.10)); font-size: 15px; font-family: inherit; outline: 0;
            }
            .qm-404 input[type="text"]::placeholder { color: var(--brand-muted, #9CA3AF); }
            .qm-404 input[type="text"]:focus { border-color: var(--brand-accent, #54D2F2); box-shadow: 0 0 0 3px rgba(84,210,242,.15); }
            .qm-404 .links { display: flex; flex-wrap: wrap; gap: 10px; justify-content: center; }
            .qm-404 .links a {
                color: var(--brand-text, #F5F7FA); text-decoration: none; font-weight: 600; font-size: 14px;
                padding: 10px 18px; border-radius: 10px; background: var(--brand-surface, #141A26);
                border: 1px solid var(--brand-border, rgba(255,255,255,.10)); transition: background-color .15s ease, border-color .15s ease;
            }
            .qm-404 .links a:hover { background: var(--brand-surface-hover, #1D2536); border-color: rgba(84,210,242,.45); }
            .qm-404 .links a.primary { background: var(--brand-primary, #E43425); border-color: var(--brand-primary, #E43425); color: #fff; }
            .qm-404 .links a.primary:hover { background: #f04636; border-color: #f04636; }
        </style>
    </head>
    <body>
        <main class="qm-404">
            <img class="logo" src="<?php echo $global['webSiteRootURL']; ?>view/img/brand/logo-navbar.png" alt="" onerror="this.style.display='none'">
            <div class="code">404</div>
            <h1><?php echo __("We couldn't find what you were looking for."); ?></h1>
            <p><?php echo __("The page may have moved, or it no longer exists. Check the address, or search below."); ?></p>
            <form action="<?php echo $global['webSiteRootURL']; ?>">
                <input type="text" placeholder="<?php echo __("Search"); ?>" name="search" />
            </form>
            <div class="links">
                <a class="primary" href="<?php echo getHomePageURL(); ?>"><?php echo __("Home"); ?></a>
                <a href="<?php echo $global['webSiteRootURL']; ?>about"><?php echo __("About Us"); ?></a>
                <a href="<?php echo $global['webSiteRootURL']; ?>contact"><?php echo __("Contact"); ?></a>
            </div>
        </main>
    </body>
</html>
