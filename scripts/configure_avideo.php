<?php
declare(strict_types=1);

/**
 * Idempotent AVideo Netflix-Style Setup Script.
 *
 * Reads brand.json (single source of truth), configures platform title, dark netflix theme,
 * branded navbar logos, YouPHPFlix2, VideosStatistics (watch history & tracking), PlayLists,
 * CustomizeAdvanced (enables direct movie/thumbnail uploads), CustomizeUser, CustomPlatform,
 * Active Subscribers group, and categories — merging existing plugin JSON non-destructively.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "CLI access only.\n";
    exit(1);
}

$repoRoot = dirname(__DIR__);
$brandPath = $repoRoot . '/brand.json';
if (!is_readable($brandPath)) {
    fwrite(STDERR, "ERROR: Unable to read brand.json at {$brandPath}\n");
    exit(1);
}

$brandRaw = file_get_contents($brandPath);
$brand = json_decode((string) $brandRaw, true);
if (!is_array($brand)) {
    fwrite(STDERR, "ERROR: Invalid JSON in brand.json\n");
    exit(1);
}

$appName = trim((string) ($brand['app_name'] ?? 'Queue Movies'));
$categories = is_array($brand['categories'] ?? null)
    ? $brand['categories']
    : ['Agasobanuye', 'Action', 'Series', 'Comedy'];
$requireLoginToWatch = (bool) ($brand['require_login_to_watch'] ?? true);
$allowRawDownloads = (bool) ($brand['allow_raw_downloads'] ?? false);

$dbHost = getenv('DB_HOST') ?: 'mariadb';
$dbPort = (int) (getenv('DB_PORT') ?: 3306);
$dbUser = getenv('DB_USER') ?: '';
$dbPass = getenv('DB_PASS') ?: '';
$dbName = getenv('DB_NAME') ?: '';

if ($dbUser === '' || $dbName === '') {
    fwrite(STDERR, "ERROR: Database credentials missing (set DB_HOST/DB_USER/DB_PASS/DB_NAME).\n");
    exit(1);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$mysqli = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
$mysqli->set_charset('utf8mb4');

$columnExists = static function (mysqli $db, string $table, string $column): bool {
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $count = 0;
    $stmt->bind_result($count);
    $stmt->fetch();
    $stmt->close();
    return $count > 0;
};

/**
 * Non-destructive plugin upsert: merges managed keys into existing object_data JSON
 * so admin customizations in /plugins are preserved across deployments.
 */
$upsertPlugin = static function (
    mysqli $db,
    string $uuid,
    string $name,
    string $dirName,
    string $pluginVersion,
    array $managedData
): void {
    $select = $db->prepare('SELECT id, object_data FROM plugins WHERE dirName = ? OR uuid = ? LIMIT 1');
    $select->bind_param('ss', $dirName, $uuid);
    $select->execute();
    $existingId = null;
    $existingJson = '';
    $select->bind_result($existingId, $existingJson);
    $found = $select->fetch();
    $select->close();

    $existingData = [];
    if ($found && is_string($existingJson) && trim($existingJson) !== '') {
        $decoded = json_decode($existingJson, true);
        if (is_array($decoded)) {
            $existingData = $decoded;
        }
    }

    $merged = array_merge($existingData, $managedData);
    $jsonData = json_encode($merged, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($jsonData === false) {
        $jsonData = '{}';
    }

    $status = 'active';
    if ($found && $existingId !== null) {
        $update = $db->prepare(
            'UPDATE plugins SET uuid = ?, status = ?, object_data = ?, pluginversion = ?, modified = NOW() WHERE id = ?'
        );
        $update->bind_param('ssssi', $uuid, $status, $jsonData, $pluginVersion, $existingId);
        $update->execute();
        $update->close();
    } else {
        $insert = $db->prepare(
            'INSERT INTO plugins (uuid, status, name, dirName, object_data, pluginversion, created, modified) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())'
        );
        $insert->bind_param('ssssss', $uuid, $status, $name, $dirName, $jsonData, $pluginVersion);
        $insert->execute();
        $insert->close();
    }
};

// 1. Update core AVideo site configuration (title, real netflix dark theme, branded logos, downloads)
$themeJson = json_encode([
    'light' => 'default',
    'dark' => 'netflix',
    'defaultTheme' => 'dark',
], JSON_UNESCAPED_SLASHES);

if ($columnExists($mysqli, 'configurations', 'webSiteTitle')) {
    $stmt = $mysqli->prepare('UPDATE configurations SET webSiteTitle = ?, modified = NOW() WHERE id = 1');
    $stmt->bind_param('s', $appName);
    $stmt->execute();
    $stmt->close();
}

if ($columnExists($mysqli, 'configurations', 'theme') && is_string($themeJson)) {
    $stmt = $mysqli->prepare('UPDATE configurations SET theme = ?, modified = NOW() WHERE id = 1');
    $stmt->bind_param('s', $themeJson);
    $stmt->execute();
    $stmt->close();
}

if ($columnExists($mysqli, 'configurations', 'logo')) {
    $logoPath = 'view/img/brand/logo-navbar.png';
    $stmt = $mysqli->prepare('UPDATE configurations SET logo = ?, modified = NOW() WHERE id = 1');
    $stmt->bind_param('s', $logoPath);
    $stmt->execute();
    $stmt->close();
}

if ($columnExists($mysqli, 'configurations', 'logo_small')) {
    $logoSmall = 'view/img/brand/logo-small.png';
    $stmt = $mysqli->prepare('UPDATE configurations SET logo_small = ?, modified = NOW() WHERE id = 1');
    $stmt->bind_param('s', $logoSmall);
    $stmt->execute();
    $stmt->close();
}

if ($columnExists($mysqli, 'configurations', 'allow_download')) {
    $allowVal = $allowRawDownloads ? 1 : 0;
    $stmt = $mysqli->prepare('UPDATE configurations SET allow_download = ?, modified = NOW() WHERE id = 1');
    $stmt->bind_param('i', $allowVal);
    $stmt->execute();
    $stmt->close();
}

// Guardrail Rule 3 & 5: Restrict video uploads strictly to administrators / authorized curators
if ($columnExists($mysqli, 'configurations', 'authCanUploadVideos')) {
    $zero = 0;
    $stmt = $mysqli->prepare('UPDATE configurations SET authCanUploadVideos = ?, modified = NOW() WHERE id = 1');
    $stmt->bind_param('i', $zero);
    $stmt->execute();
    $stmt->close();
}

// Guardrail Rule 3 & CVE-2026-150654: Disable unused attack-surface plugins (Live, Meet, YPTSocket, public API, unconfigured social logins)
$unusedAttackSurfacePlugins = [
    'Live',
    'Meet',
    'YPTSocket',
    'LoginFacebook',
    'LoginGoogle',
    'LoginTwitter',
    'LoginLinkedin',
    'LoginYahoo',
    'LoginOAuth2',
];
$enablePublicApi = strtolower(trim((string) (getenv('ENABLE_PUBLIC_API') ?: 'false')));
if (!in_array($enablePublicApi, ['1', 'true', 'yes'], true)) {
    $unusedAttackSurfacePlugins[] = 'API';
}
foreach ($unusedAttackSurfacePlugins as $disableDir) {
    $disStmt = $mysqli->prepare("UPDATE plugins SET status = 'inactive', modified = NOW() WHERE dirName = ?");
    $disStmt->bind_param('s', $disableDir);
    $disStmt->execute();
    $disStmt->close();
}

// Optional SMTP configuration wired strictly from environment variables (applied only when SMTP_HOST is set)
$smtpHost = trim((string) (getenv('SMTP_HOST') ?: ''));
if ($smtpHost !== '' && $columnExists($mysqli, 'configurations', 'smtpHost')) {
    $smtpEnabled = in_array(strtolower(trim((string) (getenv('SMTP_ENABLED') ?: '1'))), ['1', 'true', 'yes'], true) ? 1 : 0;
    $smtpPort = (int) (getenv('SMTP_PORT') ?: 587);
    $smtpSecure = trim((string) (getenv('SMTP_SECURE') ?: 'tls'));
    $smtpUser = trim((string) (getenv('SMTP_USER') ?: ''));
    $smtpPass = (string) (getenv('SMTP_PASS') ?: '');
    $smtpAuth = $smtpUser !== '' ? 1 : 0;
    $smtpStmt = $mysqli->prepare(
        'UPDATE configurations SET smtp = ?, smtpAuth = ?, smtpSecure = ?, smtpHost = ?, smtpUsername = ?, smtpPassword = ?, smtpPort = ?, modified = NOW() WHERE id = 1'
    );
    $smtpStmt->bind_param('iissssi', $smtpEnabled, $smtpAuth, $smtpSecure, $smtpHost, $smtpUser, $smtpPass, $smtpPort);
    $smtpStmt->execute();
    $smtpStmt->close();

    $smtpFromEmail = trim((string) (getenv('SMTP_FROM_EMAIL') ?: ''));
    if ($smtpFromEmail === '') {
        $smtpFromEmail = trim((string) (getenv('SMTP_FROM') ?: ''));
    }
    if ($smtpFromEmail !== '' && filter_var($smtpFromEmail, FILTER_VALIDATE_EMAIL) !== false && $columnExists($mysqli, 'configurations', 'contactEmail')) {
        $fromStmt = $mysqli->prepare('UPDATE configurations SET contactEmail = ?, modified = NOW() WHERE id = 1');
        $fromStmt->bind_param('s', $smtpFromEmail);
        $fromStmt->execute();
        $fromStmt->close();
    }
}

// 2. CustomizeAdvanced: enable direct movie/thumbnail uploads, disable raw downloads, and harden robots.txt
$robotsDisallow = "Disallow: /plugin/CustomPlatform/admin/\nDisallow: /plugin/CustomPlatform/stream.php\nDisallow: /mvideos\nDisallow: /user\nDisallow: /frontend-preview/";
$upsertPlugin(
    $mysqli,
    '55a4fa56-8a30-48d4-a0fb-8aa6b3f69033',
    'CustomizeAdvanced',
    'CustomizeAdvanced',
    '1.0',
    [
        'doNotShowUploadMP4Button' => false,
        'disableMP4Upload' => false,
        'disableImageUpload' => false,
        'doNotShowUploadButton' => false,
        'disableDownloadVideosList' => !$allowRawDownloads,
        'robotsTXT' => ['type' => 'textarea', 'value' => $robotsDisallow],
    ]
);

// 3. CustomizeUser: enforce download restrictions & disable video_password (CVE-2026-154350: use User Groups instead)
$upsertPlugin(
    $mysqli,
    '55a4fa56-8a30-48d4-a0fb-8aa6b3fuser3',
    'CustomizeUser',
    'CustomizeUser',
    '1.0',
    [
        'userMustBeLoggedIn' => false,
        'nonAdminCannotDownload' => !$allowRawDownloads,
        'userCanAllowFilesDownload' => false,
        'userCanProtectVideosWithPassword' => false,
        // Sign-up always creates a normal user: hide the Regular/Company account-type tabs
        'disableCompanySignUp' => true,
    ]
);

// 4. YouPHPFlix2: Netflix-style Hero Spotlight, Continue Watching, Watch Later, Favorites & Category Rows
// Keep hidePrivateVideos = false so guests can browse full catalog/Hero while CustomPlatform gates Play
$upsertPlugin(
    $mysqli,
    'e3a568e6-ef61-4dcc-aad0-0109e9be8e36',
    'YouPHPFlix2',
    'YouPHPFlix2',
    '1.1',
    [
        'hidePrivateVideos' => false,
        'pageDots' => true,
        'BigVideo' => true,
        'BigVideoPlayIcon' => true,
        'RemoveBigVideoDescription' => false,
        'DateAdded' => true,
        'DateAddedAutoPlay' => false,
        'MostPopular' => true,
        'MostWatched' => true,
        'Trending' => true,
        'Suggested' => true,
        'Categories' => true,
        'WatchLater' => true,
        'Favorites' => true,
        'PlayList' => true,
        'landscapePosters' => true,
        'useGalleryModeOnCategory' => false,
    ]
);

// 5. VideosStatistics: enables per-user watch history tab in /user & Continue Watching progress tracking
$upsertPlugin(
    $mysqli,
    'VideosStatistics-5ee8405eaaa16',
    'VideosStatistics',
    'VideosStatistics',
    '1.0',
    []
);

// 6. PlayLists: enables Watch Later, Favorites, and Series / Programs rows
$upsertPlugin(
    $mysqli,
    'plist12345-370-4b1f-977a-fd0e5cabtube',
    'PlayLists',
    'PlayLists',
    '1.0',
    []
);

// 7. CustomPlatform: subscription paywall, Netflix UI hooks & Translator / Narrator badges
$upsertPlugin(
    $mysqli,
    'c9a4e7b1-54f2-4a91-9e1d-7b82f3c10a44',
    'CustomPlatform',
    'CustomPlatform',
    '1.2.0',
    [
        'subscriberGroupName' => 'Active Subscribers',
        'enforceSubscriberOnly' => true,
        'requireLoginToWatch' => $requireLoginToWatch,
        'disableRawDownloads' => !$allowRawDownloads,
        'restrictedCategories' => implode(',', array_map('strval', $categories)),
        'showTranslatorBadge' => true,
        'enableNetflixFrontend' => true,
        'paywallPath' => '/plugin/CustomPlatform/subscribe.php',
    ]
);

// 7b. Ensure CustomPlatform metadata, subscription expiry, webhook idempotency & encode job tables exist
$mysqli->query(
    "CREATE TABLE IF NOT EXISTS `custom_platform_video_meta` (
        `videos_id` INT(11) NOT NULL,
        `translator_name` VARCHAR(80) DEFAULT NULL,
        `is_sample` TINYINT(1) NOT NULL DEFAULT 0,
        `is_featured_hero` TINYINT(1) NOT NULL DEFAULT 0,
        `top10_rank` INT(11) DEFAULT NULL,
        `intro_start_sec` INT(11) NOT NULL DEFAULT 0,
        `intro_end_sec` INT(11) NOT NULL DEFAULT 0,
        `access_tier` VARCHAR(20) NOT NULL DEFAULT 'premium',
        `is_hidden_takedown` TINYINT(1) NOT NULL DEFAULT 0,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`videos_id`),
        KEY `idx_cp_meta_sample` (`is_sample`),
        KEY `idx_cp_meta_hero` (`is_featured_hero`),
        KEY `idx_cp_meta_top10` (`top10_rank`),
        KEY `idx_cp_meta_takedown` (`is_hidden_takedown`),
        KEY `idx_cp_meta_takedown_hero_rank` (`is_hidden_takedown`, `is_featured_hero`, `top10_rank`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);
$mysqli->query(
    "CREATE TABLE IF NOT EXISTS `custom_platform_user_subscriptions` (
        `users_id` INT(11) NOT NULL,
        `plan_code` VARCHAR(24) NOT NULL DEFAULT 'monthly',
        `max_devices` TINYINT(3) UNSIGNED NOT NULL DEFAULT 1,
        `status` VARCHAR(20) NOT NULL DEFAULT 'active',
        `expires_at` DATETIME DEFAULT NULL,
        `notes` VARCHAR(255) DEFAULT NULL,
        `updated_by` INT(11) DEFAULT NULL,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`users_id`),
        KEY `idx_cp_sub_expires` (`expires_at`),
        KEY `idx_cp_sub_status_expires` (`status`, `expires_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);
$mysqli->query(
    "CREATE TABLE IF NOT EXISTS `custom_platform_orders` (
        `tx_ref` VARCHAR(128) NOT NULL,
        `users_id` INT(11) NOT NULL,
        `plan_code` VARCHAR(32) NOT NULL,
        `expected_amount` INT(11) NOT NULL,
        `currency` VARCHAR(8) NOT NULL DEFAULT 'RWF',
        `provider` VARCHAR(32) NOT NULL DEFAULT 'mulla',
        `provider_tx_id` VARCHAR(128) DEFAULT NULL,
        `provider_reference` VARCHAR(128) DEFAULT NULL,
        `checkout_id` VARCHAR(128) DEFAULT NULL,
        `idempotency_key` VARCHAR(64) DEFAULT NULL,
        `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
        `expires_at` DATETIME DEFAULT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `paid_at` DATETIME DEFAULT NULL,
        PRIMARY KEY (`tx_ref`),
        KEY `idx_cp_orders_user` (`users_id`, `created_at`),
        KEY `idx_cp_orders_status` (`status`),
        KEY `idx_cp_orders_provider_tx` (`provider_tx_id`),
        KEY `idx_cp_orders_provider_ref` (`provider_reference`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);
$mysqli->query(
    "CREATE TABLE IF NOT EXISTS `custom_platform_active_streams` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `users_id` INT(11) NOT NULL,
        `device_id` VARCHAR(64) NOT NULL,
        `device_label` VARCHAR(80) NOT NULL DEFAULT 'Web Browser',
        `videos_id` INT(11) NOT NULL DEFAULT 0,
        `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `last_seen` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_cp_stream_user_device` (`users_id`, `device_id`),
        KEY `idx_cp_stream_user_seen` (`users_id`, `last_seen`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);
$mysqli->query(
    "CREATE TABLE IF NOT EXISTS `custom_platform_offline_keys` (
        `users_id` INT(11) NOT NULL,
        `videos_id` INT(11) NOT NULL,
        `key_b64` VARCHAR(64) NOT NULL,
        `expires_at` DATETIME NOT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`users_id`, `videos_id`),
        KEY `idx_cp_offline_exp` (`expires_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);
$mysqli->query(
    "CREATE TABLE IF NOT EXISTS `custom_platform_webhook_events` (
        `event_id` VARCHAR(128) NOT NULL,
        `provider` VARCHAR(64) NOT NULL DEFAULT 'webhook',
        `event_type` VARCHAR(64) NOT NULL,
        `processed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`event_id`),
        KEY `idx_cp_webhook_processed` (`processed_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);
$mysqli->query(
    "CREATE TABLE IF NOT EXISTS `custom_platform_encode_jobs` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `videos_id` INT(11) NOT NULL,
        `filename` VARCHAR(120) NOT NULL,
        `source_path` VARCHAR(255) NOT NULL,
        `status` VARCHAR(20) NOT NULL DEFAULT 'queued',
        `error_msg` VARCHAR(255) DEFAULT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `started_at` DATETIME DEFAULT NULL,
        `finished_at` DATETIME DEFAULT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_cp_jobs_status_created` (`status`, `created_at`),
        KEY `idx_cp_jobs_video` (`videos_id`, `id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);
if (!$columnExists($mysqli, 'custom_platform_user_subscriptions', 'status')) {
    $mysqli->query("ALTER TABLE `custom_platform_user_subscriptions` ADD COLUMN `status` VARCHAR(20) NOT NULL DEFAULT 'active' AFTER `users_id`");
}
if (!$columnExists($mysqli, 'custom_platform_user_subscriptions', 'plan_code')) {
    $mysqli->query("ALTER TABLE `custom_platform_user_subscriptions` ADD COLUMN `plan_code` VARCHAR(24) NOT NULL DEFAULT 'monthly' AFTER `users_id`");
}
if (!$columnExists($mysqli, 'custom_platform_user_subscriptions', 'max_devices')) {
    $mysqli->query("ALTER TABLE `custom_platform_user_subscriptions` ADD COLUMN `max_devices` TINYINT(3) UNSIGNED NOT NULL DEFAULT 1 AFTER `plan_code`");
}
if (!$columnExists($mysqli, 'custom_platform_webhook_events', 'provider')) {
    $mysqli->query("ALTER TABLE `custom_platform_webhook_events` ADD COLUMN `provider` VARCHAR(64) NOT NULL DEFAULT 'webhook' AFTER `event_id`");
}
foreach ([
    ['provider_reference', 'VARCHAR(128) DEFAULT NULL AFTER `provider_tx_id`'],
    ['checkout_id', 'VARCHAR(128) DEFAULT NULL AFTER `provider_reference`'],
    ['idempotency_key', 'VARCHAR(64) DEFAULT NULL AFTER `checkout_id`'],
    ['expires_at', 'DATETIME DEFAULT NULL AFTER `status`'],
    ['fee_amount', 'DECIMAL(12,2) DEFAULT NULL AFTER `expected_amount`'],
    ['additional_fee', 'DECIMAL(12,2) DEFAULT NULL AFTER `fee_amount`'],
    ['net_amount', 'DECIMAL(12,2) DEFAULT NULL AFTER `additional_fee`'],
] as [$colName, $colDef]) {
    if (!$columnExists($mysqli, 'custom_platform_orders', $colName)) {
        $mysqli->query("ALTER TABLE `custom_platform_orders` ADD COLUMN `{$colName}` {$colDef}");
    }
}

// 8. Ensure "Active Subscribers" User Group exists
$groupName = 'Active Subscribers';
$grpSelect = $mysqli->prepare('SELECT id FROM users_groups WHERE group_name = ? LIMIT 1');
$grpSelect->bind_param('s', $groupName);
$grpSelect->execute();
$grpId = null;
$grpSelect->bind_result($grpId);
$grpFound = $grpSelect->fetch();
$grpSelect->close();

if (!$grpFound) {
    $grpInsert = $mysqli->prepare('INSERT INTO users_groups (group_name, created, modified) VALUES (?, NOW(), NOW())');
    $grpInsert->bind_param('s', $groupName);
    $grpInsert->execute();
    $grpId = $grpInsert->insert_id;
    $grpInsert->close();
}

// 9. Resolve admin user ID for category ownership FK
$adminUserId = 1;
$adminRes = $mysqli->query('SELECT id FROM users ORDER BY isAdmin DESC, id ASC LIMIT 1');
if ($adminRes && ($row = $adminRes->fetch_row())) {
    $adminUserId = (int) $row[0];
}
$hasCatUsersId = $columnExists($mysqli, 'categories', 'users_id');

// 10. Create missing categories from brand.json (Agasobanuye, Action, Series, Comedy)
$createdCategories = [];
foreach ($categories as $catRaw) {
    $catName = trim((string) $catRaw);
    if ($catName === '') {
        continue;
    }
    $cleanName = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $catName), '-'));
    if ($cleanName === '') {
        continue;
    }

    $catCheck = $mysqli->prepare('SELECT id FROM categories WHERE clean_name = ? OR name = ? LIMIT 1');
    $catCheck->bind_param('ss', $cleanName, $catName);
    $catCheck->execute();
    $catId = null;
    $catCheck->bind_result($catId);
    $exists = $catCheck->fetch();
    $catCheck->close();

    if (!$exists) {
        $description = "{$catName} catalog on {$appName}";
        $iconClass = 'fas fa-film';
        if ($hasCatUsersId) {
            $catInsert = $mysqli->prepare(
                'INSERT INTO categories (name, clean_name, description, iconClass, users_id, created, modified) VALUES (?, ?, ?, ?, ?, NOW(), NOW())'
            );
            $catInsert->bind_param('ssssi', $catName, $cleanName, $description, $iconClass, $adminUserId);
        } else {
            $catInsert = $mysqli->prepare(
                'INSERT INTO categories (name, clean_name, description, iconClass, created, modified) VALUES (?, ?, ?, ?, NOW(), NOW())'
            );
            $catInsert->bind_param('ssss', $catName, $cleanName, $description, $iconClass);
        }
        $catInsert->execute();
        $catInsert->close();
        $createdCategories[] = $catName;
    }
}

$mysqli->close();

// 11. Clear stale AVideo file cache so updated DB configs/plugins apply immediately
foreach ([$repoRoot . '/videos/cache', $repoRoot . '/cache'] as $cacheDir) {
    if (!is_dir($cacheDir)) {
        continue;
    }
    $items = scandir($cacheDir);
    if (!is_array($items)) {
        continue;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..' || $item === '.gitkeep') {
            continue;
        }
        $fullPath = $cacheDir . '/' . $item;
        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
    }
}

echo "[configure_avideo] Configured '{$appName}' (netflix dark theme, branded logos, direct uploads, YouPHPFlix2, VideosStatistics, PlayLists, CustomPlatform).\n";
echo "[configure_avideo] Active Subscribers group ID: {$grpId}\n";
echo '[configure_avideo] Categories ensured: ' . implode(', ', array_map('strval', $categories)) . "\n";
echo '[configure_avideo] Newly created categories: ' . (empty($createdCategories) ? 'none (already present)' : implode(', ', $createdCategories)) . "\n";
echo '[configure_avideo] Require login to watch: ' . ($requireLoginToWatch ? 'true' : 'false') . ' | Allow raw downloads: ' . ($allowRawDownloads ? 'true' : 'false') . "\n";
