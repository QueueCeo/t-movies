<?php
declare(strict_types=1);

/**
 * Queue Movies Admin Console JSON API (/plugin/CustomPlatform/admin/api.json.php)
 *
 * Security Guardrails:
 * - Strictly requires authenticated session + User::isAdmin() BEFORE try/catch (HTTP 403).
 * - Enforces CSRF globalToken via isGlobalTokenValid() on every POST request (HTTP 403).
 * - Strictly parameterized sqlDAL prepared statements + allowlisted sort columns/directions.
 * - Strict finfo MIME + extension + size validation for poster & MP4 uploads (zero PHP/HTML/JS/SVG).
 * - Never exposes secrets (only boolean Configured / Missing indicators).
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Robots-Tag: noindex, nofollow');

require_once dirname(__DIR__, 3) . '/videos/configuration.php';
require_once dirname(__DIR__) . '/Objects/VideoMeta.php';
require_once dirname(__DIR__) . '/CustomPlatform.php';
require_once dirname(__DIR__) . '/payments/PaymentGatewayFactory.php';

// 1. Mandatory Admin Auth Check BEFORE try/catch
if (!class_exists('User') || !User::isLogged() || !User::isAdmin()) {
    _error_log(
        'CustomPlatform admin API unauthorized access attempt from ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
        AVideoLog::$SECURITY
    );
    http_response_code(403);
    echo json_encode(['error' => true, 'msg' => 'Admin access required']);
    exit;
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

// 2. Mandatory CSRF Validation on EVERY state-changing POST BEFORE try/catch
if ($method === 'POST') {
    if (!function_exists('isGlobalTokenValid') || !isGlobalTokenValid()) {
        _error_log(
            'CustomPlatform admin API invalid CSRF token by admin user ' . User::getId(),
            AVideoLog::$SECURITY
        );
        http_response_code(403);
        echo json_encode(['error' => true, 'msg' => 'Invalid or missing CSRF token']);
        exit;
    }
} elseif ($method !== 'GET') {
    http_response_code(405);
    header('Allow: GET, POST');
    echo json_encode(['error' => true, 'msg' => 'Method not allowed']);
    exit;
}

$sysRoot = rtrim((string) ($global['systemRootPath'] ?? dirname(__DIR__, 3) . '/'), '/\\') . DIRECTORY_SEPARATOR;
$videosDir = $sysRoot . 'videos';
$rootUrl = rtrim((string) ($global['webSiteRootURL'] ?? '/'), '/') . '/';

$action = trim((string) ($_REQUEST['action'] ?? 'overview'));
$response = ['error' => false, 'msg' => ''];

try {
    CustomPlatformVideoMeta::ensureTables();

    if ($method === 'GET') {
        switch ($action) {
            case 'overview':
                $countsRes = sqlDAL::readSql(
                    "SELECT COUNT(*) AS total_titles, "
                    . "SUM(CASE WHEN COALESCE(m.is_sample, 0) = 1 THEN 1 ELSE 0 END) AS sample_titles, "
                    . "SUM(CASE WHEN COALESCE(m.is_sample, 0) = 0 THEN 1 ELSE 0 END) AS real_titles "
                    . "FROM videos v LEFT JOIN custom_platform_video_meta m ON m.videos_id = v.id",
                    '',
                    [],
                    true
                );
                $counts = ($countsRes ? sqlDAL::fetchAssoc($countsRes) : null) ?: [];
                if ($countsRes) {
                    sqlDAL::close($countsRes);
                }

                $uCountRes = sqlDAL::readSql("SELECT COUNT(*) AS cnt FROM users WHERE status = 'a'", '', [], true);
                $uCount = ($uCountRes ? sqlDAL::fetchAssoc($uCountRes) : null) ?: ['cnt' => 0];
                if ($uCountRes) {
                    sqlDAL::close($uCountRes);
                }

                $subCountRes = sqlDAL::readSql(
                    "SELECT COUNT(DISTINCT uhg.users_id) AS cnt "
                    . "FROM users_has_users_groups uhg "
                    . "INNER JOIN users_groups ug ON ug.id = uhg.users_groups_id "
                    . "LEFT JOIN custom_platform_user_subscriptions s ON s.users_id = uhg.users_id "
                    . "WHERE ug.group_name = 'Active Subscribers' "
                    . "AND (s.expires_at IS NULL OR s.expires_at >= NOW())",
                    '',
                    [],
                    true
                );
                $subCount = ($subCountRes ? sqlDAL::fetchAssoc($subCountRes) : null) ?: ['cnt' => 0];
                if ($subCountRes) {
                    sqlDAL::close($subCountRes);
                }

                $payCountRes = sqlDAL::readSql(
                    "SELECT COUNT(*) AS cnt FROM custom_platform_webhook_events WHERE processed_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)",
                    '',
                    [],
                    true
                );
                $payCount = ($payCountRes ? sqlDAL::fetchAssoc($payCountRes) : null) ?: ['cnt' => 0];
                if ($payCountRes) {
                    sqlDAL::close($payCountRes);
                }

                // Categories list
                $cats = [];
                $cRes = sqlDAL::readSql('SELECT id, name, clean_name FROM categories ORDER BY id ASC', '', [], true);
                if ($cRes) {
                    while ($cRow = sqlDAL::fetchAssoc($cRes)) {
                        $cats[] = [
                            'id' => (int) $cRow['id'],
                            'name' => trim(strip_tags((string) $cRow['name'])),
                            'clean_name' => (string) $cRow['clean_name'],
                        ];
                    }
                    sqlDAL::close($cRes);
                }

                // Brand & plugin settings
                $brand = CustomPlatform::loadBrandConfig();
                $cpObj = AVideoPlugin::getObjectDataIfEnabled('CustomPlatform');
                $cuObj = AVideoPlugin::getObjectDataIfEnabled('CustomizeUser');

                // Security status (read-only; NEVER expose secrets)
                $riskyStatus = [];
                $pRes = sqlDAL::readSql(
                    "SELECT dirName, status FROM plugins WHERE dirName IN ('Meet','YPTSocket','Live','LoginFacebook','LoginGoogle','LoginTwitter','LoginOAuth2')",
                    '',
                    [],
                    true
                );
                $pluginStates = [];
                if ($pRes) {
                    while ($pRow = sqlDAL::fetchAssoc($pRes)) {
                        $pluginStates[(string) $pRow['dirName']] = (string) $pRow['status'];
                    }
                    sqlDAL::close($pRes);
                }
                foreach (['Live', 'Meet', 'YPTSocket', 'LoginFacebook', 'LoginGoogle'] as $pName) {
                    $st = $pluginStates[$pName] ?? 'not_installed';
                    $riskyStatus[] = [
                        'name' => $pName,
                        'locked' => $st !== 'active',
                        'status' => $st === 'active' ? 'Active (Review)' : 'Disabled / Locked',
                    ];
                }

                $avideoVersion = (isset($config) && is_object($config) && method_exists($config, 'getVersion'))
                    ? (string) $config->getVersion()
                    : '30.4';
                $webhookSecret = getenv('PAYMENT_WEBHOOK_SECRET');
                $webhookConfigured = is_string($webhookSecret) && trim($webhookSecret) !== '';
                $videoPassDisabled = is_object($cuObj) ? empty($cuObj->userCanProtectVideosWithPassword) : true;
                $activePaymentProvider = PaymentGatewayFactory::activeProviderCode();
                $mullaInspect = new MullaGateway();
                $mullaKeyMode = $mullaInspect->getKeyMode();
                $mullaProdSandboxMismatch = $mullaInspect->isProductionSandboxMismatch();
                $mullaApiSecretConfigured = ($mullaKeyMode !== 'unconfigured');
                $mullaWebhookSecretConfigured = $mullaInspect->isWebhookSecretConfigured();
                $mullaBaseUrlHost = $mullaInspect->getBaseUrlHost();
                $mullaCheckoutMode = $mullaInspect->getCheckoutMode();
                $mullaFeePreview = MullaGateway::calculateDisplayPricing(1000, 'RWF');

                // Current featured hero ID
                $heroRes = sqlDAL::readSql(
                    'SELECT videos_id FROM custom_platform_video_meta WHERE is_featured_hero = 1 LIMIT 1',
                    '',
                    [],
                    true
                );
                $heroRow = $heroRes ? sqlDAL::fetchAssoc($heroRes) : null;
                if ($heroRes) {
                    sqlDAL::close($heroRes);
                }

                $response['stats'] = [
                    'totalTitles' => (int) ($counts['total_titles'] ?? 0),
                    'realTitles' => (int) ($counts['real_titles'] ?? 0),
                    'sampleTitles' => (int) ($counts['sample_titles'] ?? 0),
                    'registeredUsers' => (int) ($uCount['cnt'] ?? 0),
                    'activeSubscribers' => (int) ($subCount['cnt'] ?? 0),
                    'recentPayments' => (int) ($payCount['cnt'] ?? 0),
                ];
                $response['categories'] = $cats;
                $response['brandSettings'] = [
                    'appName' => (string) ($brand['app_name'] ?? 'Queue Movies'),
                    'categories' => is_array($brand['categories'] ?? null) ? array_values(array_map('strval', $brand['categories'])) : ['Agasobanuye', 'Action', 'Series', 'Comedy'],
                    'translators' => is_object($cpObj) && !empty($cpObj->translatorsList)
                        ? (string) $cpObj->translatorsList
                        : 'Rocky,Sankara,PK,Junior Giti',
                    'requireLoginToWatch' => is_object($cpObj) ? !empty($cpObj->requireLoginToWatch) : (bool) ($brand['require_login_to_watch'] ?? true),
                    'allowRawDownloads' => (bool) ($brand['allow_raw_downloads'] ?? false),
                    'featuredHeroId' => is_array($heroRow) ? (int) ($heroRow['videos_id'] ?? 0) : 0,
                ];
                $response['security'] = [
                    'avideoSchemaVersion' => $avideoVersion,
                    'videoPasswordDisabled' => $videoPassDisabled,
                    'webhookSecretConfigured' => $webhookConfigured,
                    'paymentProvider' => $activePaymentProvider,
                    'mullaApiSecretConfigured' => $mullaApiSecretConfigured,
                    'mullaKeyMode' => $mullaKeyMode,
                    'mullaProdSandboxMismatch' => $mullaProdSandboxMismatch,
                    'mullaWebhookSecretConfigured' => $mullaWebhookSecretConfigured,
                    'mullaBaseUrlHost' => $mullaBaseUrlHost,
                    'mullaCheckoutMode' => $mullaCheckoutMode,
                    'mullaFeeBearer' => $mullaFeePreview['bearer'],
                    'mullaFeePercentConfigured' => $mullaFeePreview['fee_configured'],
                    'mullaFeePercent' => $mullaFeePreview['percent_label'],
                    'mullaFeeRounding' => $mullaFeePreview['rounding'],
                    'riskyPlugins' => $riskyStatus,
                ];
                break;

            case 'videos':
                $q = trim((string) ($_GET['q'] ?? ''));
                $like = '%' . $q . '%';
                $catFilter = (int) ($_GET['category_id'] ?? 0);
                $sampleFilter = trim((string) ($_GET['sample'] ?? 'all'));
                if (!in_array($sampleFilter, ['all', 'sample', 'real'], true)) {
                    $sampleFilter = 'all';
                }
                $sortParam = trim((string) ($_GET['sort'] ?? 'created'));
                $dirParam = strtoupper(trim((string) ($_GET['dir'] ?? 'DESC'))) === 'ASC' ? 'ASC' : 'DESC';

                // Fully static parameterized SQL queries (zero dynamic SQL concatenation/interpolation)
                $baseSelect = "SELECT v.id, v.title, v.clean_title, v.description, v.status, v.views_count, v.duration, "
                    . "v.created, v.filename, v.categories_id, c.name AS category_name, "
                    . "m.translator_name, m.is_sample, m.is_featured_hero, m.top10_rank, "
                    . "m.intro_start_sec, m.intro_end_sec, m.access_tier, m.is_hidden_takedown "
                    . "FROM videos v "
                    . "LEFT JOIN categories c ON c.id = v.categories_id "
                    . "LEFT JOIN custom_platform_video_meta m ON m.videos_id = v.id "
                    . "WHERE (? = '' OR v.title LIKE ? OR m.translator_name LIKE ? OR c.name LIKE ?) "
                    . "AND (? = 0 OR v.categories_id = ?) "
                    . "AND (? = 'all' OR (? = 'sample' AND COALESCE(m.is_sample, 0) = 1) OR (? = 'real' AND COALESCE(m.is_sample, 0) = 0)) ";

                $orderClause = match ($sortParam . '_' . $dirParam) {
                    'id_ASC' => 'ORDER BY v.id ASC LIMIT 200',
                    'id_DESC' => 'ORDER BY v.id DESC LIMIT 200',
                    'title_ASC' => 'ORDER BY v.title ASC, v.id DESC LIMIT 200',
                    'title_DESC' => 'ORDER BY v.title DESC, v.id DESC LIMIT 200',
                    'views_ASC' => 'ORDER BY v.views_count ASC, v.id DESC LIMIT 200',
                    'views_DESC' => 'ORDER BY v.views_count DESC, v.id DESC LIMIT 200',
                    'top10_ASC' => 'ORDER BY CASE WHEN m.top10_rank IS NULL THEN 999 ELSE m.top10_rank END ASC, v.id DESC LIMIT 200',
                    'top10_DESC' => 'ORDER BY CASE WHEN m.top10_rank IS NULL THEN 999 ELSE m.top10_rank END DESC, v.id DESC LIMIT 200',
                    'created_ASC' => 'ORDER BY v.created ASC, v.id DESC LIMIT 200',
                    default => 'ORDER BY v.created DESC, v.id DESC LIMIT 200',
                };

                $res = sqlDAL::readSql(
                    $baseSelect . $orderClause,
                    'ssssiisss',
                    [$q, $like, $like, $like, $catFilter, $catFilter, $sampleFilter, $sampleFilter, $sampleFilter],
                    true
                );
                $encodeMap = CustomPlatformVideoMeta::getLatestEncodeStatusMap();
                $items = [];
                if ($res) {
                    while ($row = sqlDAL::fetchAssoc($res)) {
                        $vidId = (int) $row['id'];
                        $fn = CustomPlatformVideoMeta::sanitizeMediaKey((string) ($row['filename'] ?? ''));
                        $thumb = ($fn !== '' && CustomPlatformVideoMeta::safeMediaFileExists($videosDir, $fn, "{$fn}.jpg"))
                            ? ($rootUrl . 'videos/' . rawurlencode($fn) . '/' . rawurlencode($fn . '.jpg'))
                            : '';
                        $jobInfo = $encodeMap[$vidId] ?? null;
                        $hasHls = $fn !== '' && CustomPlatformVideoMeta::resolveVideoEntryPlaylist($videosDir, $fn) !== '';
                        $encodeStatus = is_array($jobInfo) && $jobInfo['status'] !== ''
                            ? $jobInfo['status']
                            : ($hasHls ? 'ready' : 'pending');
                        $items[] = [
                            'id' => $vidId,
                            'title' => trim(strip_tags((string) ($row['title'] ?? ''))),
                            'description' => trim(strip_tags((string) ($row['description'] ?? ''))),
                            'category_id' => (int) ($row['categories_id'] ?? 0),
                            'category_name' => trim(strip_tags((string) ($row['category_name'] ?? 'Uncategorized'))),
                            'translator_name' => trim((string) ($row['translator_name'] ?? '')),
                            'is_sample' => !empty($row['is_sample']),
                            'is_featured_hero' => !empty($row['is_featured_hero']),
                            'top10_rank' => isset($row['top10_rank']) && $row['top10_rank'] !== null ? (int) $row['top10_rank'] : null,
                            'intro_start_sec' => (int) ($row['intro_start_sec'] ?? 0),
                            'intro_end_sec' => (int) ($row['intro_end_sec'] ?? 0),
                            'access_tier' => CustomPlatformVideoMeta::normalizeAccessTier($row['access_tier'] ?? 'premium'),
                            'is_hidden' => !empty($row['is_hidden_takedown']) || ((string) ($row['status'] ?? 'a') !== 'a'),
                            'encode_status' => $encodeStatus,
                            'encode_error' => is_array($jobInfo) ? ($jobInfo['error_msg'] ?? '') : '',
                            'views_count' => (int) ($row['views_count'] ?? 0),
                            'duration' => trim((string) ($row['duration'] ?? '')),
                            'thumb' => $thumb,
                            'watchUrl' => $rootUrl . 'video/' . $vidId . '/' . rawurlencode((string) ($row['clean_title'] ?? '')),
                        ];
                    }
                    sqlDAL::close($res);
                }
                $response['videos'] = $items;
                break;

            case 'users':
                $q = trim((string) ($_GET['q'] ?? ''));
                $like = '%' . $q . '%';

                $sql = "SELECT u.id, u.user, u.name, u.email, u.isAdmin, u.status, u.created, "
                    . "MAX(CASE WHEN ug.group_name = 'Active Subscribers' THEN 1 ELSE 0 END) AS in_sub_group, "
                    . "s.expires_at, s.notes "
                    . "FROM users u "
                    . "LEFT JOIN users_has_users_groups uhg ON uhg.users_id = u.id "
                    . "LEFT JOIN users_groups ug ON ug.id = uhg.users_groups_id "
                    . "LEFT JOIN custom_platform_user_subscriptions s ON s.users_id = u.id "
                    . "WHERE (? = '' OR u.user LIKE ? OR u.name LIKE ? OR u.email LIKE ?) "
                    . "GROUP BY u.id, u.user, u.name, u.email, u.isAdmin, u.status, u.created, s.expires_at, s.notes "
                    . "ORDER BY u.id ASC LIMIT 150";

                $uRes = sqlDAL::readSql($sql, 'ssss', [$q, $like, $like, $like], true);
                $users = [];
                if ($uRes) {
                    while ($u = sqlDAL::fetchAssoc($uRes)) {
                        $exp = $u['expires_at'] ?? null;
                        $expired = is_string($exp) && $exp !== '' && strtotime($exp) !== false && strtotime($exp) < time();
                        $isActiveSub = (!empty($u['in_sub_group']) && !$expired) || !empty($u['isAdmin']);
                        $users[] = [
                            'id' => (int) $u['id'],
                            'username' => trim(strip_tags((string) ($u['user'] ?? ''))),
                            'name' => trim(strip_tags((string) ($u['name'] ?? ''))),
                            'email' => trim(strip_tags((string) ($u['email'] ?? ''))),
                            'isAdmin' => !empty($u['isAdmin']),
                            'isActiveSubscriber' => $isActiveSub,
                            'expiresAt' => is_string($exp) ? $exp : '',
                            'notes' => trim(strip_tags((string) ($u['notes'] ?? ''))),
                        ];
                    }
                    sqlDAL::close($uRes);
                }

                // Read-only Verified Payment Events (zero card PII / zero secrets)
                $events = [];
                $eRes = sqlDAL::readSql(
                    'SELECT event_id, event_type, processed_at FROM custom_platform_webhook_events ORDER BY processed_at DESC LIMIT 50',
                    '',
                    [],
                    true
                );
                if ($eRes) {
                    while ($e = sqlDAL::fetchAssoc($eRes)) {
                        $etype = strtolower((string) ($e['event_type'] ?? ''));
                        $provider = 'Payment Webhook';
                        if (str_contains($etype, 'momo')) {
                            $provider = 'Mobile Money';
                        } elseif (str_contains($etype, 'charge') || str_contains($etype, 'checkout') || str_contains($etype, 'invoice')) {
                            $provider = 'Stripe / Flutterwave';
                        }
                        $events[] = [
                            'event_id' => trim((string) ($e['event_id'] ?? '')),
                            'provider' => $provider,
                            'event_type' => trim((string) ($e['event_type'] ?? '')),
                            'processed_at' => (string) ($e['processed_at'] ?? ''),
                        ];
                    }
                    sqlDAL::close($eRes);
                }

                // Recent payment orders with Plan Amount, Mulla Fee, and Total Charged (read-only, zero secrets/card PII)
                $orders = [];
                $oRes = sqlDAL::readSql(
                    'SELECT o.tx_ref, o.provider_reference, o.users_id, o.plan_code, o.expected_amount, '
                    . 'o.fee_amount, o.additional_fee, o.net_amount, o.currency, o.provider, o.status, o.created_at, '
                    . 'u.user AS username, u.name AS display_name '
                    . 'FROM custom_platform_orders o '
                    . 'LEFT JOIN users u ON u.id = o.users_id '
                    . 'ORDER BY o.created_at DESC LIMIT 50',
                    '',
                    [],
                    true
                );
                if ($oRes) {
                    while ($o = sqlDAL::fetchAssoc($oRes)) {
                        $baseAmt = (int) ($o['expected_amount'] ?? 0);
                        $cur = strtoupper(trim((string) ($o['currency'] ?? 'RWF'))) ?: 'RWF';
                        $feeVal = MullaGateway::parseNullableFloat($o['fee_amount'] ?? null);
                        $addVal = MullaGateway::parseNullableFloat($o['additional_fee'] ?? null);
                        $netVal = MullaGateway::parseNullableFloat($o['net_amount'] ?? null);
                        $previewO = MullaGateway::calculateDisplayPricing($baseAmt, $cur);
                        $recO = MullaGateway::reconcileChargeAmounts($baseAmt, $feeVal, $addVal, $netVal, $previewO, (string) ($o['tx_ref'] ?? ''), $cur, false);
                        $feeDisplay = $recO['from_gateway']
                            ? ($recO['merchant_covered'] ? '0 ' . $cur . ' (merchant)' : MullaGateway::formatRwf($recO['fee_amount'] + $recO['additional_fee'], $cur))
                            : '—';
                        $totalDisplay = $recO['from_gateway']
                            ? $recO['total_label']
                            : MullaGateway::formatRwf((float) $baseAmt, $cur);
                        $orders[] = [
                            'ref' => trim((string) (($o['provider_reference'] ?? '') !== '' ? $o['provider_reference'] : ($o['tx_ref'] ?? ''))),
                            'user' => trim(strip_tags((string) (($o['display_name'] ?? '') !== '' ? $o['display_name'] : (($o['username'] ?? '') !== '' ? '@' . $o['username'] : ('#' . (int) ($o['users_id'] ?? 0)))))),
                            'plan_code' => strtoupper(trim((string) ($o['plan_code'] ?? ''))),
                            'plan_amount' => MullaGateway::formatRwf((float) $baseAmt, $cur),
                            'mulla_fee' => $feeDisplay,
                            'total_charged' => $totalDisplay,
                            'provider' => strtoupper(trim((string) ($o['provider'] ?? ''))),
                            'status' => strtolower(trim((string) ($o['status'] ?? 'pending'))),
                            'created_at' => (string) ($o['created_at'] ?? ''),
                        ];
                    }
                    sqlDAL::close($oRes);
                }

                $response['users'] = $users;
                $response['payments'] = $events;
                $response['orders'] = $orders;
                break;

            case 'user_history':
                $targetUserId = (int) ($_GET['users_id'] ?? 0);
                if ($targetUserId <= 0) {
                    throw new Exception('Invalid user ID');
                }
                $hRes = sqlDAL::readSql(
                    "SELECT vs.videos_id, v.title, vs.lastVideoTime, vs.seconds_watching_video, vs.modified "
                    . "FROM videos_statistics vs LEFT JOIN videos v ON v.id = vs.videos_id "
                    . "WHERE vs.users_id = ? ORDER BY vs.modified DESC LIMIT 30",
                    'i',
                    [$targetUserId],
                    true
                );
                $history = [];
                if ($hRes) {
                    while ($h = sqlDAL::fetchAssoc($hRes)) {
                        $history[] = [
                            'videos_id' => (int) ($h['videos_id'] ?? 0),
                            'title' => trim(strip_tags((string) ($h['title'] ?? 'Untitled'))),
                            'watched_sec' => max((int) ($h['lastVideoTime'] ?? 0), (int) ($h['seconds_watching_video'] ?? 0)),
                            'modified' => (string) ($h['modified'] ?? ''),
                        ];
                    }
                    sqlDAL::close($hRes);
                }
                $response['history'] = $history;
                break;

            default:
                throw new Exception('Unknown action');
        }
    } else {
        // POST state-changing admin actions (CSRF already verified above)
        switch ($action) {
            case 'save_video':
                $videoId = (int) ($_POST['videos_id'] ?? 0);
                $title = trim(strip_tags((string) ($_POST['title'] ?? '')));
                $description = trim(strip_tags((string) ($_POST['description'] ?? '')));
                $categoryId = (int) ($_POST['categories_id'] ?? 1);
                $translator = trim(strip_tags((string) ($_POST['translator_name'] ?? '')));
                $accessTier = CustomPlatformVideoMeta::normalizeAccessTier((string) ($_POST['access_tier'] ?? 'premium'));
                $introStart = max(0, (int) ($_POST['intro_start_sec'] ?? 0));
                $introEnd = max(0, (int) ($_POST['intro_end_sec'] ?? 0));
                $top10Rank = CustomPlatformVideoMeta::cleanTop10Rank($_POST['top10_rank'] ?? null);
                $isHero = !empty($_POST['is_featured_hero']) ? 1 : 0;

                if ($title === '' || mb_strlen($title) > 220) {
                    throw new Exception('Title is required (max 220 characters).');
                }

                $cleanTitle = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $title), '-'));
                if ($cleanTitle === '') {
                    $cleanTitle = 'title-' . bin2hex(random_bytes(4));
                }

                $filename = '';
                if ($videoId > 0) {
                    $exRes = sqlDAL::readSql('SELECT filename FROM videos WHERE id = ? LIMIT 1', 'i', [$videoId], true);
                    $exRow = $exRes ? sqlDAL::fetchAssoc($exRes) : null;
                    if ($exRes) {
                        sqlDAL::close($exRes);
                    }
                    if (!is_array($exRow)) {
                        throw new Exception('Video not found');
                    }
                    $filename = trim((string) ($exRow['filename'] ?? ''));
                }

                if ($filename === '') {
                    $filename = 'qm_' . date('Ymd_His') . '_' . bin2hex(random_bytes(5));
                }
                $filename = CustomPlatformVideoMeta::sanitizeMediaKey($filename);
                if ($filename === '' || strlen($filename) < 3) {
                    throw new Exception('Invalid internal media identifier');
                }

                $videosReal = realpath($videosDir);
                if ($videosReal === false) {
                    throw new Exception('Videos storage directory unavailable');
                }
                $targetDir = $videosReal . DIRECTORY_SEPARATOR . $filename;
                // $filename is strictly allowlisted via sanitizeMediaKey() inside realpath($videosDir)
                // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
                if (!is_dir($targetDir)) {
                    // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
                    @mkdir($targetDir, 0775, true);
                }

                // Validate optional poster upload strictly (JPG/PNG/WEBP via finfo MIME + extension, max 10 MB)
                if (!empty($_FILES['poster']) && is_array($_FILES['poster']) && (int) ($_FILES['poster']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    if ((int) $_FILES['poster']['error'] !== UPLOAD_ERR_OK) {
                        throw new Exception('Poster upload failed.');
                    }
                    $posterSize = (int) ($_FILES['poster']['size'] ?? 0);
                    if ($posterSize <= 0 || $posterSize > 10 * 1024 * 1024) {
                        throw new Exception('Poster image must be under 10 MB.');
                    }
                    $origPosterName = (string) ($_FILES['poster']['name'] ?? '');
                    $posterExt = strtolower(pathinfo($origPosterName, PATHINFO_EXTENSION));
                    if (!in_array($posterExt, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                        throw new Exception('Poster must be JPG, PNG, or WebP.');
                    }
                    $tmpPoster = (string) ($_FILES['poster']['tmp_name'] ?? '');
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $mime = (string) $finfo->file($tmpPoster);
                    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                        throw new Exception('Invalid poster image MIME type.');
                    }

                    $destJpg = $targetDir . DIRECTORY_SEPARATOR . $filename . '.jpg';
                    $destPortrait = $targetDir . DIRECTORY_SEPARATOR . $filename . '_portrait.jpg';
                    $imgRes = null;
                    if ($mime === 'image/jpeg' && function_exists('imagecreatefromjpeg')) {
                        $imgRes = @imagecreatefromjpeg($tmpPoster);
                    } elseif ($mime === 'image/png' && function_exists('imagecreatefrompng')) {
                        $imgRes = @imagecreatefrompng($tmpPoster);
                    } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
                        $imgRes = @imagecreatefromwebp($tmpPoster);
                    }
                    if ($imgRes) {
                        imagejpeg($imgRes, $destJpg, 88);
                        imagejpeg($imgRes, $destPortrait, 88);
                        imagedestroy($imgRes);
                    } elseif ($mime === 'image/jpeg') {
                        move_uploaded_file($tmpPoster, $destJpg);
                        @copy($destJpg, $destPortrait);
                    } else {
                        throw new Exception('Unable to process poster image format.');
                    }
                }

                // Validate optional MP4 video upload strictly (.mp4 + finfo video/mp4)
                $uploadedFileSize = 0;
                $durationStr = '00:00:00';
                $durationSec = 0;
                if (!empty($_FILES['video_file']) && is_array($_FILES['video_file']) && (int) ($_FILES['video_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    if ((int) $_FILES['video_file']['error'] !== UPLOAD_ERR_OK) {
                        throw new Exception('Video upload failed.');
                    }
                    $vidSize = (int) ($_FILES['video_file']['size'] ?? 0);
                    $maxAllowed = function_exists('file_upload_max_size') ? (int) file_upload_max_size() : (2 * 1024 * 1024 * 1024);
                    if ($vidSize <= 0 || ($maxAllowed > 0 && $vidSize > $maxAllowed)) {
                        throw new Exception('Video file exceeds server upload limit.');
                    }
                    $origVidName = (string) ($_FILES['video_file']['name'] ?? '');
                    $vidExt = strtolower(pathinfo($origVidName, PATHINFO_EXTENSION));
                    if ($vidExt !== 'mp4') {
                        throw new Exception('Only .mp4 video uploads are permitted.');
                    }
                    $tmpVid = (string) ($_FILES['video_file']['tmp_name'] ?? '');
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $vMime = (string) $finfo->file($tmpVid);
                    if (!in_array($vMime, ['video/mp4', 'application/octet-stream'], true)) {
                        throw new Exception('Invalid MP4 video MIME type.');
                    }
                    $destMp4 = $targetDir . DIRECTORY_SEPARATOR . $filename . '.mp4';
                    if (!move_uploaded_file($tmpVid, $destMp4)) {
                        throw new Exception('Failed to save uploaded video.');
                    }
                    $uploadedFileSize = $vidSize;

                    // Probe duration quickly with ffprobe (adaptive 720p/480p HLS encoding runs asynchronously via avideo-encoder)
                    $ffprobeBin = is_executable('/usr/bin/ffprobe') ? '/usr/bin/ffprobe' : '';
                    if ($ffprobeBin !== '') {
                        $probeCmd = [
                            $ffprobeBin, '-v', 'error',
                            '-show_entries', 'format=duration',
                            '-of', 'default=noprint_wrappers=1:nokey=1',
                            $destMp4,
                        ];
                        // Fixed /usr/bin/ffprobe binary + argv array (no shell invocation; $destMp4 allowlisted in realpath($videosDir))
                        // nosemgrep: php.lang.security.tainted-exec.tainted-exec, php.lang.security.exec-use
                        $p2 = proc_open($probeCmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
                        if (is_resource($p2)) {
                            $durOut = trim((string) stream_get_contents($pipes2[1]));
                            stream_get_contents($pipes2[2]);
                            fclose($pipes2[1]);
                            fclose($pipes2[2]);
                            proc_close($p2);
                            if (is_numeric($durOut) && (float) $durOut > 0) {
                                $durationSec = (int) round((float) $durOut);
                                $durationStr = sprintf(
                                    '%02d:%02d:%02d',
                                    intdiv($durationSec, 3600),
                                    intdiv($durationSec % 3600, 60),
                                    $durationSec % 60
                                );
                            }
                        }
                    }
                }

                if ($videoId > 0) {
                    if ($uploadedFileSize > 0) {
                        sqlDAL::writeSql(
                            'UPDATE videos SET title = ?, clean_title = ?, description = ?, categories_id = ?, duration = ?, duration_in_seconds = ?, filesize = ?, isSuggested = ?, modified = NOW() WHERE id = ?',
                            'sssisiiii',
                            [$title, $cleanTitle, $description, $categoryId, $durationStr, $durationSec, $uploadedFileSize, $isHero, $videoId]
                        );
                    } else {
                        sqlDAL::writeSql(
                            'UPDATE videos SET title = ?, clean_title = ?, description = ?, categories_id = ?, isSuggested = ?, modified = NOW() WHERE id = ?',
                            'sssiii',
                            [$title, $cleanTitle, $description, $categoryId, $isHero, $videoId]
                        );
                    }
                    $response['msg'] = 'Movie updated successfully.';
                } else {
                    $adminId = (int) User::getId();
                    sqlDAL::writeSql(
                        "INSERT INTO videos (title, clean_title, description, views_count, likes, status, created, modified, users_id, categories_id, filename, duration, duration_in_seconds, type, isSuggested, can_download, can_share, filesize) "
                        . "VALUES (?, ?, ?, 0, 0, 'a', NOW(), NOW(), ?, ?, ?, ?, ?, 'video', ?, 0, 1, ?)",
                        'sssiissiii',
                        [$title, $cleanTitle, $description, $adminId, $categoryId, $filename, $durationStr, $durationSec, $isHero, $uploadedFileSize]
                    );
                    $idRes = sqlDAL::readSql('SELECT id FROM videos WHERE filename = ? ORDER BY id DESC LIMIT 1', 's', [$filename], true);
                    $idRow = $idRes ? sqlDAL::fetchAssoc($idRes) : null;
                    if ($idRes) {
                        sqlDAL::close($idRes);
                    }
                    $videoId = is_array($idRow) ? (int) ($idRow['id'] ?? 0) : 0;
                    $response['msg'] = 'Movie published successfully.';
                }

                if ($videoId > 0) {
                    CustomPlatformVideoMeta::upsert($videoId, [
                        'translator_name' => $translator,
                        'is_sample' => 0, // Real admin-published movie is never flagged sample
                        'is_featured_hero' => $isHero,
                        'top10_rank' => $top10Rank,
                        'intro_start_sec' => $introStart,
                        'intro_end_sec' => $introEnd,
                        'access_tier' => $accessTier,
                    ]);
                    if ($uploadedFileSize > 0) {
                        $jobId = CustomPlatformVideoMeta::enqueueEncodeJob($videoId, $filename, $filename . '.mp4');
                        $response['encode_job_id'] = $jobId;
                        $response['encode_status'] = 'queued';
                        $response['msg'] .= ' Queued for background 720p/480p adaptive HLS encoding.';
                    }
                }

                CustomPlatformVideoMeta::clearAVideoFileCache($videosDir);
                $response['videos_id'] = $videoId;
                break;

            case 'set_access_tier':
                $videoId = (int) ($_POST['videos_id'] ?? 0);
                $rawTier = strtolower(trim((string) ($_POST['access_tier'] ?? '')));
                if ($videoId <= 0 || !in_array($rawTier, ['free', 'premium'], true)) {
                    throw new Exception('Invalid video ID or access tier.');
                }
                CustomPlatformVideoMeta::upsert($videoId, ['access_tier' => $rawTier]);
                CustomPlatformVideoMeta::clearAVideoFileCache($videosDir);
                $response['access_tier'] = $rawTier;
                $response['msg'] = $rawTier === 'free'
                    ? 'Updated to FREE (anyone can watch with no account).'
                    : 'Updated to PREMIUM (requires active Daily/Weekly/Monthly pass).';
                break;

            case 'toggle_takedown':
                $videoId = (int) ($_POST['videos_id'] ?? 0);
                $hide = !empty($_POST['hide']) ? 1 : 0;
                if ($videoId <= 0) {
                    throw new Exception('Invalid video ID');
                }
                CustomPlatformVideoMeta::upsert($videoId, ['is_hidden_takedown' => $hide]);
                $newStatus = $hide ? 'i' : 'a';
                sqlDAL::writeSql('UPDATE videos SET status = ?, modified = NOW() WHERE id = ?', 'si', [$newStatus, $videoId]);
                CustomPlatformVideoMeta::clearAVideoFileCache($videosDir);
                $response['msg'] = $hide ? 'Title hidden immediately (takedown active).' : 'Title restored to live catalog.';
                break;

            case 'set_hero':
                $videoId = (int) ($_POST['videos_id'] ?? 0);
                if ($videoId <= 0) {
                    throw new Exception('Invalid video ID');
                }
                CustomPlatformVideoMeta::upsert($videoId, ['is_featured_hero' => 1]);
                sqlDAL::writeSql('UPDATE videos SET isSuggested = 1, modified = NOW() WHERE id = ?', 'i', [$videoId]);
                CustomPlatformVideoMeta::clearAVideoFileCache($videosDir);
                $response['msg'] = 'Featured Hero updated.';
                break;

            case 'set_top10':
                $videoId = (int) ($_POST['videos_id'] ?? 0);
                if ($videoId <= 0) {
                    throw new Exception('Invalid video ID');
                }
                $rank = CustomPlatformVideoMeta::cleanTop10Rank($_POST['top10_rank'] ?? null);
                CustomPlatformVideoMeta::upsert($videoId, ['top10_rank' => $rank]);
                CustomPlatformVideoMeta::clearAVideoFileCache($videosDir);
                $response['msg'] = $rank !== null ? "Pinned to Top 10 (#{$rank})." : 'Removed from Top 10.';
                break;

            case 'delete_video':
                $videoId = (int) ($_POST['videos_id'] ?? 0);
                if ($videoId <= 0) {
                    throw new Exception('Invalid video ID');
                }
                $vRes = sqlDAL::readSql('SELECT filename FROM videos WHERE id = ? LIMIT 1', 'i', [$videoId], true);
                $vRow = $vRes ? sqlDAL::fetchAssoc($vRes) : null;
                if ($vRes) {
                    sqlDAL::close($vRes);
                }
                sqlDAL::writeSql('DELETE FROM playlists_has_videos WHERE videos_id = ?', 'i', [$videoId]);
                sqlDAL::writeSql('DELETE FROM videos_statistics WHERE videos_id = ?', 'i', [$videoId]);
                sqlDAL::writeSql('DELETE FROM custom_platform_encode_jobs WHERE videos_id = ?', 'i', [$videoId]);
                sqlDAL::writeSql('DELETE FROM custom_platform_video_meta WHERE videos_id = ?', 'i', [$videoId]);
                sqlDAL::writeSql('DELETE FROM videos WHERE id = ?', 'i', [$videoId]);

                $fn = is_array($vRow) ? CustomPlatformVideoMeta::sanitizeMediaKey((string) ($vRow['filename'] ?? '')) : '';
                if ($fn !== '' && strlen($fn) >= 3) {
                    CustomPlatformVideoMeta::safeDeleteMediaDirectory($videosDir, $fn);
                }
                CustomPlatformVideoMeta::clearAVideoFileCache($videosDir);
                $response['msg'] = 'Title deleted.';
                break;

            case 'purge_samples':
                $confirm = trim((string) ($_POST['confirm_phrase'] ?? ''));
                if ($confirm !== 'REMOVE SAMPLES') {
                    throw new Exception('Confirmation phrase mismatch.');
                }
                $resPurge = CustomPlatformVideoMeta::purgeSampleVideos($videosDir);
                $response['result'] = $resPurge;
                $response['msg'] = sprintf(
                    'Removed %d sample videos (%d media files). Real titles were untouched.',
                    $resPurge['deleted_videos'],
                    $resPurge['deleted_files']
                );
                break;

            case 'subscriber_action':
                $targetUserId = (int) ($_POST['users_id'] ?? 0);
                $subOp = trim((string) ($_POST['sub_action'] ?? ''));
                $notes = mb_substr(trim(strip_tags((string) ($_POST['notes'] ?? ''))), 0, 240);
                if ($targetUserId <= 0 || !in_array($subOp, ['grant_30d', 'revoke'], true)) {
                    throw new Exception('Invalid subscriber request.');
                }

                // Ensure Active Subscribers group exists
                $grpId = 0;
                $gRes = sqlDAL::readSql("SELECT id FROM users_groups WHERE group_name = 'Active Subscribers' LIMIT 1", '', [], true);
                if ($gRes) {
                    $gRow = sqlDAL::fetchAssoc($gRes);
                    if (is_array($gRow) && !empty($gRow['id'])) {
                        $grpId = (int) $gRow['id'];
                    }
                    sqlDAL::close($gRes);
                }
                if ($grpId <= 0) {
                    sqlDAL::writeSql("INSERT INTO users_groups (group_name, created, modified) VALUES ('Active Subscribers', NOW(), NOW())");
                    $gRes2 = sqlDAL::readSql("SELECT id FROM users_groups WHERE group_name = 'Active Subscribers' LIMIT 1", '', [], true);
                    if ($gRes2) {
                        $gRow2 = sqlDAL::fetchAssoc($gRes2);
                        if (is_array($gRow2)) {
                            $grpId = (int) $gRow2['id'];
                        }
                        sqlDAL::close($gRes2);
                    }
                }

                $adminId = (int) User::getId();
                if ($subOp === 'grant_30d') {
                    $chkRes = sqlDAL::readSql(
                        'SELECT 1 FROM users_has_users_groups WHERE users_id = ? AND users_groups_id = ? LIMIT 1',
                        'ii',
                        [$targetUserId, $grpId],
                        true
                    );
                    $hasGrp = $chkRes && sqlDAL::fetchAssoc($chkRes);
                    if ($chkRes) {
                        sqlDAL::close($chkRes);
                    }
                    if (!$hasGrp) {
                        sqlDAL::writeSql(
                            'INSERT INTO users_has_users_groups (users_id, users_groups_id) VALUES (?, ?)',
                            'ii',
                            [$targetUserId, $grpId]
                        );
                    }

                    // Extend from existing expiry if still in the future, else from now
                    $curExpRes = sqlDAL::readSql(
                        'SELECT expires_at FROM custom_platform_user_subscriptions WHERE users_id = ? LIMIT 1',
                        'i',
                        [$targetUserId],
                        true
                    );
                    $curExpRow = $curExpRes ? sqlDAL::fetchAssoc($curExpRes) : null;
                    if ($curExpRes) {
                        sqlDAL::close($curExpRes);
                    }
                    $baseTs = time();
                    if (is_array($curExpRow) && !empty($curExpRow['expires_at'])) {
                        $prevTs = strtotime((string) $curExpRow['expires_at']);
                        if ($prevTs !== false && $prevTs > $baseTs) {
                            $baseTs = $prevTs;
                        }
                    }
                    $newExpiry = date('Y-m-d H:i:s', $baseTs + 30 * 86400);
                    $noteVal = $notes !== '' ? $notes : 'Manual +30 Days admin grant';
                    sqlDAL::writeSql(
                        'INSERT INTO custom_platform_user_subscriptions (users_id, plan_code, max_devices, status, expires_at, notes, updated_by, updated_at) '
                        . "VALUES (?, 'monthly', 2, 'active', ?, ?, ?, NOW()) "
                        . "ON DUPLICATE KEY UPDATE plan_code = 'monthly', max_devices = 2, status = 'active', expires_at = VALUES(expires_at), notes = VALUES(notes), updated_by = VALUES(updated_by), updated_at = NOW()",
                        'issi',
                        [$targetUserId, $newExpiry, $noteVal, $adminId]
                    );
                    $response['msg'] = "Granted +30 days Monthly Pass (2 devices, expires {$newExpiry}).";
                } else {
                    sqlDAL::writeSql(
                        'DELETE FROM users_has_users_groups WHERE users_id = ? AND users_groups_id = ?',
                        'ii',
                        [$targetUserId, $grpId]
                    );
                    CustomPlatformVideoMeta::clearAllUserStreams($targetUserId);
                    sqlDAL::writeSql('DELETE FROM custom_platform_offline_keys WHERE users_id = ?', 'i', [$targetUserId]);
                    $revokedAt = date('Y-m-d H:i:s', time() - 60);
                    $noteVal = $notes !== '' ? $notes : 'Revoked by admin';
                    sqlDAL::writeSql(
                        'INSERT INTO custom_platform_user_subscriptions (users_id, plan_code, max_devices, status, expires_at, notes, updated_by, updated_at) '
                        . "VALUES (?, NULL, 1, 'revoked', ?, ?, ?, NOW()) "
                        . "ON DUPLICATE KEY UPDATE status = 'revoked', expires_at = VALUES(expires_at), notes = VALUES(notes), updated_by = VALUES(updated_by), updated_at = NOW()",
                        'issi',
                        [$targetUserId, $revokedAt, $noteVal, $adminId]
                    );
                    $response['msg'] = 'Subscriber access revoked.';
                }
                CustomPlatformVideoMeta::clearAVideoFileCache($videosDir);
                break;

            case 'save_brand_settings':
                $heroId = (int) ($_POST['featured_hero_id'] ?? 0);
                $rawCats = trim((string) ($_POST['categories_csv'] ?? ''));
                $rawTranslators = trim((string) ($_POST['translators_csv'] ?? ''));
                $reqLogin = !empty($_POST['require_login_to_watch']);
                $allowDl = !empty($_POST['allow_raw_downloads']);

                $catList = array_values(array_filter(array_map(
                    static fn(string $s): string => mb_substr(trim(strip_tags($s)), 0, 50),
                    explode(',', $rawCats)
                )));
                if (empty($catList)) {
                    $catList = ['Agasobanuye', 'Action', 'Series', 'Comedy'];
                }
                $transList = array_values(array_filter(array_map(
                    static fn(string $s): string => mb_substr(trim(strip_tags($s)), 0, 60),
                    explode(',', $rawTranslators)
                )));
                $transCsv = implode(',', $transList);

                if ($heroId > 0) {
                    CustomPlatformVideoMeta::upsert($heroId, ['is_featured_hero' => 1]);
                }

                // Sync configurations.allow_download
                sqlDAL::writeSql(
                    'UPDATE configurations SET allow_download = ?, modified = NOW() WHERE id = 1',
                    'i',
                    [$allowDl ? 1 : 0]
                );

                // Merge into CustomPlatform plugin object_data
                $cpRes = sqlDAL::readSql("SELECT id, object_data FROM plugins WHERE dirName = 'CustomPlatform' LIMIT 1", '', [], true);
                $cpRow = $cpRes ? sqlDAL::fetchAssoc($cpRes) : null;
                if ($cpRes) {
                    sqlDAL::close($cpRes);
                }
                if (is_array($cpRow) && !empty($cpRow['id'])) {
                    $decoded = json_decode((string) ($cpRow['object_data'] ?? '{}'), true);
                    if (!is_array($decoded)) {
                        $decoded = [];
                    }
                    $decoded['requireLoginToWatch'] = $reqLogin;
                    $decoded['disableRawDownloads'] = !$allowDl;
                    $decoded['restrictedCategories'] = implode(',', $catList);
                    $decoded['translatorsList'] = $transCsv;
                    $newJson = json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    sqlDAL::writeSql(
                        'UPDATE plugins SET object_data = ?, modified = NOW() WHERE id = ?',
                        'si',
                        [$newJson !== false ? $newJson : '{}', (int) $cpRow['id']]
                    );
                }

                // Ensure any newly named categories exist in categories table
                $adminId = (int) User::getId();
                foreach ($catList as $catName) {
                    $clean = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $catName), '-'));
                    if ($clean === '') {
                        continue;
                    }
                    $cChk = sqlDAL::readSql('SELECT id FROM categories WHERE clean_name = ? OR name = ? LIMIT 1', 'ss', [$clean, $catName], true);
                    $cExists = $cChk && sqlDAL::fetchAssoc($cChk);
                    if ($cChk) {
                        sqlDAL::close($cChk);
                    }
                    if (!$cExists) {
                        sqlDAL::writeSql(
                            "INSERT INTO categories (name, clean_name, description, iconClass, users_id, created, modified) VALUES (?, ?, ?, 'fas fa-film', ?, NOW(), NOW())",
                            'sssi',
                            [$catName, $clean, "{$catName} catalog", $adminId]
                        );
                    }
                }

                // Update brand.json if writable (read-only mount in local dev is handled gracefully)
                $brandPath = $sysRoot . 'brand.json';
                if (is_writable($brandPath)) {
                    $curBrand = CustomPlatform::loadBrandConfig();
                    $curBrand['categories'] = $catList;
                    $curBrand['require_login_to_watch'] = $reqLogin;
                    $curBrand['allow_raw_downloads'] = $allowDl;
                    @file_put_contents(
                        $brandPath,
                        json_encode($curBrand, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
                    );
                }

                CustomPlatformVideoMeta::clearAVideoFileCache($videosDir);
                $response['msg'] = 'Homepage & brand settings saved.';
                break;

            default:
                throw new Exception('Unknown POST action');
        }
    }
} catch (Throwable $th) {
    _error_log('CustomPlatform admin API error: ' . $th->getMessage(), AVideoLog::$ERROR);
    $response['error'] = true;
    $response['msg'] = $th->getMessage() !== '' && strlen($th->getMessage()) < 160
        ? $th->getMessage()
        : 'An error occurred processing the request.';
}

$encodedResponse = json_encode($response, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
// Safe JSON API response: Content-Type is application/json with X-Content-Type-Options: nosniff and JSON_HEX_* escaping.
// nosemgrep: php.lang.security.injection.echoed-request.echoed-request
echo $encodedResponse === false ? '{"error":true,"msg":"Encoding error"}' : $encodedResponse;
