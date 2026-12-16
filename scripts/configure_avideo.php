<?php
declare(strict_types=1);

/**
 * Idempotent AVideo Netflix-Style Setup Script.
 *
 * Reads brand.json (single source of truth), configures platform title, dark mode,
 * YouPHPFlix2 (Hero Spotlight + Continue Watching + horizontal category rows),
 * CustomPlatform plugin, Active Subscribers user group, categories, raw download
 * restriction, and login-required watching.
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

$appName = trim((string) ($brand['app_name'] ?? 'Agasobanuye Stream'));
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
    $configFile = $repoRoot . '/videos/configuration.php';
    if (is_readable($configFile)) {
        require_once $configFile;
        $dbHost = (string) ($mysqlHost ?? $dbHost);
        $dbPort = (int) ($mysqlPort ?? $dbPort);
        $dbUser = (string) ($mysqlUser ?? $dbUser);
        $dbPass = (string) ($mysqlPass ?? $dbPass);
        $dbName = (string) ($mysqlDatabase ?? $dbName);
    }
}

if ($dbUser === '' || $dbName === '') {
    fwrite(STDERR, "ERROR: Database credentials missing (set DB_HOST/DB_USER/DB_PASS/DB_NAME).\n");
    exit(1);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$mysqli = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
$mysqli->set_charset('utf8mb4');

/**
 * Helper to check whether a column exists on a table before updating.
 */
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
 * Upsert a plugin row in AVideo's `plugins` table idempotently.
 */
$upsertPlugin = static function (
    mysqli $db,
    string $uuid,
    string $name,
    string $dirName,
    string $pluginVersion,
    array $objectData
): void {
    $jsonData = json_encode($objectData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($jsonData === false) {
        $jsonData = '{}';
    }

    $select = $db->prepare('SELECT id FROM plugins WHERE dirName = ? OR uuid = ? LIMIT 1');
    $select->bind_param('ss', $dirName, $uuid);
    $select->execute();
    $existingId = null;
    $select->bind_result($existingId);
    $found = $select->fetch();
    $select->close();

    if ($found && $existingId !== null) {
        $status = 'active';
        $update = $db->prepare(
            'UPDATE plugins SET status = ?, object_data = ?, pluginversion = ?, modified = NOW() WHERE id = ?'
        );
        $update->bind_param('sssi', $status, $jsonData, $pluginVersion, $existingId);
        $update->execute();
        $update->close();
    } else {
        $status = 'active';
        $insert = $db->prepare(
            'INSERT INTO plugins (uuid, status, name, dirName, object_data, pluginversion, created, modified) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())'
        );
        $insert->bind_param('ssssss', $uuid, $status, $name, $dirName, $jsonData, $pluginVersion);
        $insert->execute();
        $insert->close();
    }
};

// 1. Update core AVideo site configuration (title, dark theme, download & login policies)
$disableDownloads = $allowRawDownloads ? 0 : 1;
$requireLoginFlag = $requireLoginToWatch ? 1 : 0;

if ($columnExists($mysqli, 'configurations', 'webSiteTitle')) {
    $stmt = $mysqli->prepare('UPDATE configurations SET webSiteTitle = ?, modified = NOW() WHERE id = 1');
    $stmt->bind_param('s', $appName);
    $stmt->execute();
    $stmt->close();
}

if ($columnExists($mysqli, 'configurations', 'theme')) {
    $theme = 'dark';
    $stmt = $mysqli->prepare('UPDATE configurations SET theme = ?, modified = NOW() WHERE id = 1');
    $stmt->bind_param('s', $theme);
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

if ($columnExists($mysqli, 'configurations', 'doNotAllowAnonimusAccess')) {
    $stmt = $mysqli->prepare('UPDATE configurations SET doNotAllowAnonimusAccess = ?, modified = NOW() WHERE id = 1');
    $stmt->bind_param('i', $requireLoginFlag);
    $stmt->execute();
    $stmt->close();
}

// 2. Ensure CustomizeAdvanced disables raw downloads & enforces login watching
$upsertPlugin(
    $mysqli,
    '55a4fa56-8a30-48d4-a0fb-8aa6b3f69033',
    'CustomizeAdvanced',
    'CustomizeAdvanced',
    '1.0',
    [
        'doNotAllowAnonimusAccess' => $requireLoginToWatch,
        'disableDownloadVideosList' => !$allowRawDownloads,
        'doNotShowRightMenu' => false,
    ]
);

// 3. Activate YouPHPFlix2 Netflix-style layout (Hero Spotlight + Continue Watching + Category Rows)
$upsertPlugin(
    $mysqli,
    'e3a568e6-ef61-4dcc-aadf-0109e9be8e36',
    'YouPHPFlix2',
    'YouPHPFlix2',
    '1.0',
    [
        'pageDots' => true,
        'BigVideo' => true,
        'BigVideoPlayIcon' => true,
        'BigVideoPlayDescription' => true,
        'DateAdded' => true,
        'DateAddedAutoPlay' => false,
        'MostPopular' => true,
        'MostWatched' => true,
        'Categories' => true,
        'ContinueWatching' => true,
        'landscapePosters' => false,
        'backgroundRGB' => '11,15,23',
        'useGalleryMode' => false,
    ]
);

// 4. Activate CustomPlatform subscription + translator badge plugin
$upsertPlugin(
    $mysqli,
    'c9a4e7b1-54f2-4a91-9e1d-7b82f3c10a44',
    'CustomPlatform',
    'CustomPlatform',
    '1.0.0',
    [
        'subscriberGroupName' => 'Active Subscribers',
        'enforceSubscriberOnly' => true,
        'requireLoginToWatch' => $requireLoginToWatch,
        'disableRawDownloads' => !$allowRawDownloads,
        'restrictedCategories' => implode(',', array_map('strval', $categories)),
        'showTranslatorBadge' => true,
        'paywallPath' => '/subscribe',
    ]
);

// 5. Ensure "Active Subscribers" User Group exists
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

// 6. Create missing categories from brand.json (Agasobanuye, Action, Series, Comedy)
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
        $catInsert = $mysqli->prepare(
            'INSERT INTO categories (name, clean_name, description, iconClass, created, modified) VALUES (?, ?, ?, ?, NOW(), NOW())'
        );
        $catInsert->bind_param('ssss', $catName, $cleanName, $description, $iconClass);
        $catInsert->execute();
        $catInsert->close();
        $createdCategories[] = $catName;
    }
}

$mysqli->close();

echo "[configure_avideo] Configured '{$appName}' (dark theme, YouPHPFlix2, CustomPlatform).\n";
echo "[configure_avideo] Active Subscribers group ID: {$grpId}\n";
echo '[configure_avideo] Categories ensured: ' . implode(', ', array_map('strval', $categories)) . "\n";
echo '[configure_avideo] Newly created categories: ' . (empty($createdCategories) ? 'none (already present)' : implode(', ', $createdCategories)) . "\n";
echo "[configure_avideo] Require login to watch: " . ($requireLoginToWatch ? 'true' : 'false') . " | Allow raw downloads: " . ($allowRawDownloads ? 'true' : 'false') . "\n";
