<?php
/**
 * Environment-Driven AVideo Configuration Template (stored in deploy/ so rsync --exclude='videos/' never breaks).
 *
 * Provisioned to /mnt/storage/videos/configuration.php on first deploy.
 * All secrets and database credentials are loaded strictly from environment
 * variables — never commit videos/configuration.php or hardcoded secrets.
 */

$avideoRequiredEnv = static function (string $key): string {
    $value = getenv($key);
    if ($value === false || trim($value) === '') {
        throw new RuntimeException("Missing required environment variable: {$key}");
    }
    return trim($value);
};

$avideoOptionalEnv = static function (string $key, string $default = ''): string {
    $value = getenv($key);
    return ($value !== false && trim($value) !== '') ? trim($value) : $default;
};

$systemRootPath = rtrim($avideoOptionalEnv('SYSTEM_ROOT_PATH', dirname(__DIR__)), "/\\") . '/';
$webSiteRootURL = rtrim($avideoRequiredEnv('WEB_SITE_ROOT_URL'), '/') . '/';
$salt = $avideoRequiredEnv('AVIDEO_SALT');
$saltV2 = $avideoOptionalEnv('AVIDEO_SALT_V2', hash('sha256', $salt . ':v2'));

$global['configurationVersion'] = 3.1;
$global['disableAdvancedConfigurations'] = 0;
$global['videoStorageLimitMinutes'] = 0;
$global['disableTimeFix'] = 0;
$global['logfile'] = $systemRootPath . 'videos/avideo.log';
$global['webSiteRootURL'] = $webSiteRootURL;
$global['systemRootPath'] = $systemRootPath;
$global['salt'] = $salt;
$global['saltV2'] = $saltV2;
$global['enableDDOSprotection'] = 1;
$global['ddosMaxConnections'] = 40;
$global['ddosSecondTimeout'] = 5;
$global['strictDDOSprotection'] = 0;
$global['noDebug'] = 1;
$global['webSiteRootPath'] = parse_url($webSiteRootURL, PHP_URL_PATH) ?: '/';

// Database credentials from environment only
$mysqlHost = $avideoRequiredEnv('DB_HOST');
$mysqlPort = $avideoOptionalEnv('DB_PORT', '3306');
$mysqlUser = $avideoRequiredEnv('DB_USER');
$mysqlPass = $avideoRequiredEnv('DB_PASS');
$mysqlDatabase = $avideoRequiredEnv('DB_NAME');

// Enforce hardened session cookie attributes (HttpOnly, SameSite=Lax, Secure on HTTPS)
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    @ini_set('session.cookie_httponly', '1');
    @ini_set('session.cookie_samesite', 'Lax');
    @ini_set('session.cookie_secure', $isHttps ? '1' : '0');
}

// Do not change the bootstrap below.
require_once $global['systemRootPath'] . 'objects/include_config.php';
