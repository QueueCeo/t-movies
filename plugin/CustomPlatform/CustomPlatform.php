<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/Plugin.abstract.php';
require_once __DIR__ . '/config/plans.php';
require_once __DIR__ . '/Objects/VideoMeta.php';

/**
 * CustomPlatform AVideo Plugin (Zero Upstream Core Modifications):
 * - Reads centralized brand.json (never hardcodes brand names/colors/categories).
 * - Injects branded favicons, view/css/brand-theme.css (once), bundled hls.js,
 *   view/js/netflix-player.js, and view/js/netflix-ui.js via getHeadCode() / getFooterCode().
 * - Enforces AVideo's PluginAbstract tri-state int playback contract (-1 deny, 0 abstain, 1 allow)
 *   with custom_platform_video_meta (access_tier, instant takedown) and Active Subscribers group.
 */
class CustomPlatform extends PluginAbstract
{
    public const UUID = 'c9a4e7b1-54f2-4a91-9e1d-7b82f3c10a44';
    public const DEFAULT_SUBSCRIBER_GROUP = 'Active Subscribers';

    private static ?array $cachedBrand = null;

    public function getUUID(): string
    {
        return self::UUID;
    }

    public function getName(): string
    {
        return 'CustomPlatform';
    }

    public function getDescription(): string
    {
        $brand = self::loadBrandConfig();
        $appName = (string) ($brand['app_name'] ?? 'Queue Movies');
        return "Netflix-grade UI hooks, Queue Movies Admin Console, subscription access control, HMAC payment webhook, and Translator / Narrator badges for {$appName}.";
    }

    public function getPluginVersion(): string
    {
        return '1.2.0';
    }

    public function getEmptyDataObject()
    {
        $brand = self::loadBrandConfig();
        $categories = is_array($brand['categories'] ?? null)
            ? implode(',', array_map('strval', $brand['categories']))
            : 'Agasobanuye,Action,Series,Comedy';

        $obj = new stdClass();
        $obj->subscriberGroupName = self::DEFAULT_SUBSCRIBER_GROUP;
        $obj->enforceSubscriberOnly = true;
        $obj->requireLoginToWatch = (bool) ($brand['require_login_to_watch'] ?? true);
        $obj->disableRawDownloads = !((bool) ($brand['allow_raw_downloads'] ?? false));
        $obj->restrictedCategories = $categories;
        $obj->translatorsList = 'Rocky,Sankara,PK,Junior Giti';
        $obj->showTranslatorBadge = true;
        $obj->enableNetflixFrontend = true;
        $obj->paywallPath = '/plugin/CustomPlatform/subscribe.php';
        return $obj;
    }

    public static function loadBrandConfig(): array
    {
        if (self::$cachedBrand !== null) {
            return self::$cachedBrand;
        }
        $brandPath = dirname(__DIR__, 2) . '/brand.json';
        if (is_readable($brandPath)) {
            $decoded = json_decode((string) file_get_contents($brandPath), true);
            if (is_array($decoded)) {
                self::$cachedBrand = $decoded;
                return self::$cachedBrand;
            }
        }
        self::$cachedBrand = [];
        return self::$cachedBrand;
    }

    /**
     * AVideo tri-state playback access contract:
     *   -1 = explicitly deny playback
     *    0 = abstain (let core AVideo & other plugins decide)
     *    1 = explicitly allow playback
     */
    public function userCanWatchVideo($users_id, $videos_id)
    {
        $userId = (int) $users_id;
        $videoId = (int) $videos_id;
        $cfg = $this->getDataObject();

        if ($userId > 0 && class_exists('User') && method_exists('User', 'isAdmin') && User::isAdmin($userId)) {
            return 0;
        }

        $meta = $videoId > 0 ? CustomPlatformVideoMeta::getByVideoId($videoId) : null;

        // Instant takedown check: block non-admins immediately
        if (is_array($meta) && !empty($meta['is_hidden_takedown'])) {
            return -1;
        }

        $tier = is_array($meta)
            ? CustomPlatformVideoMeta::normalizeAccessTier($meta['access_tier'] ?? null)
            : CustomPlatformVideoMeta::ACCESS_PREMIUM;

        // Explicit FREE tier: allow zero-login guest streaming when free_requires_login is false
        if ($tier === CustomPlatformVideoMeta::ACCESS_FREE) {
            if (CustomPlatformPlans::freeRequiresLogin() && $userId <= 0) {
                return -1;
            }
            return 0;
        }

        // PREMIUM tier: strictly require authenticated user + active unexpired pass
        if ($userId <= 0) {
            return -1;
        }

        if (empty($cfg->enforceSubscriberOnly) || $videoId <= 0) {
            return 0;
        }

        $groupName = trim((string) ($cfg->subscriberGroupName ?? self::DEFAULT_SUBSCRIBER_GROUP));
        $inGroup = $this->userBelongsToGroup($userId, $groupName);
        $activeSub = CustomPlatformVideoMeta::isSubscriptionActive($userId);

        if (!$activeSub && (!$inGroup || CustomPlatformVideoMeta::isSubscriptionExpired($userId))) {
            return -1;
        }

        return 0;
    }

    public function userCanWatchVideoWithAds($users_id, $videos_id)
    {
        return $this->userCanWatchVideo($users_id, $videos_id);
    }

    public static function extractTranslatorFromVideo(?array $video): ?string
    {
        if (empty($video)) {
            return null;
        }

        if (!empty($video['id'])) {
            $meta = CustomPlatformVideoMeta::getByVideoId((int) $video['id']);
            if (is_array($meta) && !empty($meta['translator_name'])) {
                return trim((string) $meta['translator_name']);
            }
        }

        foreach (['translator', 'narrator', 'interpreter'] as $field) {
            if (!empty($video[$field]) && is_string($video[$field])) {
                $clean = trim($video[$field]);
                if ($clean !== '') {
                    return $clean;
                }
            }
        }

        $haystack = implode("\n", array_filter([
            is_string($video['description'] ?? null) ? strip_tags($video['description']) : '',
            is_string($video['title'] ?? null) ? $video['title'] : '',
        ]));

        if (preg_match('/(?:translator|narrator|agasobanuye|interpreter)\s*[:\-]\s*([^\r\n|,;]+)/i', $haystack, $m)) {
            $candidate = trim($m[1]);
            if ($candidate !== '' && strlen($candidate) <= 60) {
                return $candidate;
            }
        }

        return null;
    }

    public static function renderTranslatorBadge(string $translator, bool $watchPage = false): string
    {
        $safe = htmlspecialchars(trim($translator), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $variant = $watchPage ? 'custom-platform-translator-badge--watch' : 'custom-platform-translator-badge--card';
        $prefix = $watchPage ? 'Translator / Narrator: ' : '';
        return '<span class="custom-platform-translator-badge ' . $variant . '">' . $prefix . $safe . '</span>';
    }

    private function resolveCurrentVideo(): ?array
    {
        global $video;
        if (is_array($video ?? null) && !empty($video['id'])) {
            return $video;
        }
        if (function_exists('getVideos_id') && class_exists('Video')) {
            $vid = (int) getVideos_id();
            if ($vid > 0) {
                $loaded = Video::getVideoLight($vid);
                if (is_array($loaded)) {
                    return $loaded;
                }
            }
        }
        return null;
    }

    private function isLiveHomePage(): bool
    {
        global $isFirstPage;
        if (!empty($isFirstPage) && empty($_GET['search']) && empty($_GET['catName']) && empty($_GET['videoName']) && empty($_GET['v'])) {
            return true;
        }
        $uriPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $normalized = rtrim($uriPath, '/');
        if (($normalized === '' || $normalized === '/index.php') && empty($_GET['search']) && empty($_GET['catName']) && empty($_GET['videoName']) && empty($_GET['v'])) {
            return true;
        }
        return false;
    }

    public function getHeadCode(): string
    {
        global $global;
        $cfg = $this->getDataObject();
        $brand = self::loadBrandConfig();
        $sysRoot = rtrim((string) ($global['systemRootPath'] ?? dirname(__DIR__, 2)), '/\\') . DIRECTORY_SEPARATOR;
        $rootUrl = rtrim((string) ($global['webSiteRootURL'] ?? '/'), '/') . '/';
        $html = '';

        // Branded PWA icons & favicons injected strictly from plugin hook (zero edits to view/include/head.php)
        if (file_exists($sysRoot . 'view/img/brand/apple-touch-icon.png')) {
            $appleHref = htmlspecialchars($rootUrl . 'view/img/brand/apple-touch-icon.png', ENT_QUOTES, 'UTF-8');
            $html .= '<link rel="apple-touch-icon" sizes="180x180" href="' . $appleHref . '" />' . "\n";
        }
        if (file_exists($sysRoot . 'view/img/brand/icon-192.png')) {
            $icon192Href = htmlspecialchars($rootUrl . 'view/img/brand/icon-192.png', ENT_QUOTES, 'UTF-8');
            $html .= '<link rel="icon" type="image/png" sizes="192x192" href="' . $icon192Href . '" />' . "\n";
            $html .= '<meta name="msapplication-TileImage" content="' . $icon192Href . '" />' . "\n";
        }
        if (file_exists($sysRoot . 'view/img/brand/favicon.ico')) {
            $favHref = htmlspecialchars($rootUrl . 'view/img/brand/favicon.ico', ENT_QUOTES, 'UTF-8');
            $html .= '<link rel="shortcut icon" href="' . $favHref . '" sizes="16x16,24x24,32x32,48x48,144x144" />' . "\n";
        }

        // Inject centralized brand-theme.css exactly once from plugin hook with filemtime cache-buster
        $cssFile = $sysRoot . 'view/css/brand-theme.css';
        if (file_exists($cssFile)) {
            $cssVer = (string) (@filemtime($cssFile) ?: '1');
            $cssHref = htmlspecialchars($rootUrl . 'view/css/brand-theme.css?v=' . $cssVer, ENT_QUOTES, 'UTF-8');
            $html .= '<link class="doNotSepareteTag" rel="stylesheet" type="text/css" href="' . $cssHref . '" id="customPlatformBrandCSS" />' . "\n";
        }

        // Hand-written overrides (phone bar, footer, login). Kept out of brand-theme.css because
        // scripts/apply_brand.py regenerates that file on every deploy. Loaded after it so it wins.
        $siteCssFile = $sysRoot . 'view/css/qm-site.css';
        if (file_exists($siteCssFile)) {
            $siteCssVer = (string) (@filemtime($siteCssFile) ?: '1');
            $siteCssHref = htmlspecialchars($rootUrl . 'view/css/qm-site.css?v=' . $siteCssVer, ENT_QUOTES, 'UTF-8');
            $html .= '<link class="doNotSepareteTag" rel="stylesheet" type="text/css" href="' . $siteCssHref . '" id="customPlatformSiteCSS" />' . "\n";
        }

        // Dark browser bar on phones / installed app
        $html .= '<meta name="theme-color" content="#0B0F17" />' . "\n";

        $isHomePage = $this->isLiveHomePage();
        $isLoggedIn = class_exists('User') && User::isLogged();
        $isAdmin = $isLoggedIn && User::isAdmin();

        if (!empty($cfg->enableNetflixFrontend)) {
            $currentVideo = $this->resolveCurrentVideo();
            $currentMeta = (is_array($currentVideo) && !empty($currentVideo['id']))
                ? CustomPlatformVideoMeta::getByVideoId((int) $currentVideo['id'])
                : null;

            $frontendConfig = [
                'appName' => (string) ($brand['app_name'] ?? 'Queue Movies'),
                'categories' => is_array($brand['categories'] ?? null)
                    ? array_values(array_map('strval', $brand['categories']))
                    : ['Agasobanuye', 'Action', 'Series', 'Comedy'],
                'isHomePage' => $isHomePage,
                'isLoggedIn' => $isLoggedIn,
                'isAdmin' => $isAdmin,
                'userName' => $isLoggedIn ? trim(strip_tags((string) User::getNameIdentification())) : '',
                'requireLoginToWatch' => !empty($cfg->requireLoginToWatch),
                'logoUrl' => $rootUrl . 'view/img/brand/logo-navbar.png',
                'fallbackLogoUrl' => $rootUrl . 'brand/logo.png',
                'loginUrl' => $rootUrl . 'user',
                'subscribeUrl' => $rootUrl . ltrim((string) ($cfg->paywallPath ?? '/plugin/CustomPlatform/subscribe.php'), '/'),
                'logoutUrl' => $rootUrl . 'logoff',
                'uploadUrl' => $rootUrl . 'mvideos',
                'adminUrl' => $isAdmin ? ($rootUrl . 'plugin/CustomPlatform/admin/') : '',
                'catalogEndpoint' => $rootUrl . 'plugin/CustomPlatform/api/catalog.php',
                'metaEndpoint' => $rootUrl . 'plugin/CustomPlatform/api/frontend_meta.php',
                'myListEndpoint' => $rootUrl . 'plugin/CustomPlatform/api/mylist.json.php',
                'heartbeatEndpoint' => $rootUrl . 'plugin/CustomPlatform/api/stream_heartbeat.php',
                'offlineKeyEndpoint' => $rootUrl . 'plugin/CustomPlatform/api/offline_key.php',
                'swUrl' => $rootUrl . 'sw-queue.js',
                'freeRequiresLogin' => CustomPlatformPlans::freeRequiresLogin(),
                'offlineMaxTitles' => CustomPlatformPlans::offlineMaxTitles(),
                'offlineMaxDays' => CustomPlatformPlans::offlineMaxDays(),
                'showTranslatorBadge' => !empty($cfg->showTranslatorBadge),
                'watchIntroStart' => is_array($currentMeta) ? (int) ($currentMeta['intro_start_sec'] ?? 0) : 0,
                'watchIntroEnd' => is_array($currentMeta) ? (int) ($currentMeta['intro_end_sec'] ?? 0) : 0,
            ];
            $jsonCfg = json_encode($frontendConfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
            $html .= '<script class="doNotSepareteTag">window.CUSTOM_PLATFORM_FRONTEND = ' . ($jsonCfg !== false ? $jsonCfg : '{}') . ';</script>' . "\n";

            if ($isHomePage) {
                $html .= '<style>html.qm-netflix-home-init body{background:#0B0F17!important;margin:0!important;padding:0!important;}html.qm-netflix-home-init body>*:not(#nf-live-root):not(.nf-portal):not(.nf-modal-backdrop):not(.nf-player-overlay):not(.nf-toast){display:none!important;}</style>' . "\n";
                $html .= '<script class="doNotSepareteTag">document.documentElement.classList.add("qm-netflix-home-init");</script>' . "\n";
            }
        }

        if (!empty($cfg->showTranslatorBadge)) {
            $translator = self::extractTranslatorFromVideo($this->resolveCurrentVideo());
            $jsonTranslator = json_encode($translator, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
            $html .= '<script class="doNotSepareteTag">window.CUSTOM_PLATFORM_TRANSLATOR = ' . ($jsonTranslator !== false ? $jsonTranslator : 'null') . ';</script>' . "\n";
        }

        return $html;
    }

    public function getFooterCode(): string
    {
        global $global;
        $cfg = $this->getDataObject();
        $sysRoot = rtrim((string) ($global['systemRootPath'] ?? dirname(__DIR__, 2)), '/\\') . DIRECTORY_SEPARATOR;
        $rootUrl = rtrim((string) ($global['webSiteRootURL'] ?? '/'), '/') . '/';
        $html = '';

        $netflixEnabled = !empty($cfg->enableNetflixFrontend);
        if ($netflixEnabled) {
            // Load already-bundled local hls.js so local .m3u8 streams play natively inside the Cinema Player
            $hlsFile = $sysRoot . 'node_modules/hls.js/dist/hls.min.js';
            if (file_exists($hlsFile)) {
                $hlsVer = (string) (@filemtime($hlsFile) ?: '1');
                $hlsSrc = htmlspecialchars($rootUrl . 'node_modules/hls.js/dist/hls.min.js?v=' . $hlsVer, ENT_QUOTES, 'UTF-8');
                $html .= '<script class="doNotSepareteTag" defer src="' . $hlsSrc . '"></script>' . "\n";
            }
            $vaultFile = $sysRoot . 'view/js/offline-vault.js';
            if (file_exists($vaultFile)) {
                $vaultVer = (string) (@filemtime($vaultFile) ?: '1');
                $vaultSrc = htmlspecialchars($rootUrl . 'view/js/offline-vault.js?v=' . $vaultVer, ENT_QUOTES, 'UTF-8');
                $html .= '<script class="doNotSepareteTag" defer src="' . $vaultSrc . '"></script>' . "\n";
            }
            $playerFile = $sysRoot . 'view/js/netflix-player.js';
            $uiFile = $sysRoot . 'view/js/netflix-ui.js';
            $playerVer = (string) (@filemtime($playerFile) ?: '1');
            $uiVer = (string) (@filemtime($uiFile) ?: '1');
            $playerSrc = htmlspecialchars($rootUrl . 'view/js/netflix-player.js?v=' . $playerVer, ENT_QUOTES, 'UTF-8');
            $uiSrc = htmlspecialchars($rootUrl . 'view/js/netflix-ui.js?v=' . $uiVer, ENT_QUOTES, 'UTF-8');
            $html .= '<script class="doNotSepareteTag" defer src="' . $playerSrc . '"></script>' . "\n";
            $html .= '<script class="doNotSepareteTag" defer src="' . $uiSrc . '"></script>' . "\n";
        }

        if (!empty($cfg->showTranslatorBadge)) {
            if (!$netflixEnabled) {
                $badgeFile = __DIR__ . '/translator-badge.js';
                $badgeVer = (string) (@filemtime($badgeFile) ?: '1');
                $badgeSrc = htmlspecialchars($rootUrl . 'plugin/CustomPlatform/translator-badge.js?v=' . $badgeVer, ENT_QUOTES, 'UTF-8');
                $html .= '<script class="doNotSepareteTag" defer src="' . $badgeSrc . '"></script>' . "\n";
            }

            $translator = self::extractTranslatorFromVideo($this->resolveCurrentVideo());
            if ($translator !== null) {
                $html .= '<div id="custom-platform-watch-translator" data-translator="'
                    . htmlspecialchars($translator, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                    . '" style="display:none;">'
                    . self::renderTranslatorBadge($translator, true)
                    . '</div>' . "\n";
            }
        }

        return $html;
    }

    private function isVideoRestricted(int $videoId, string $restrictedCsv): bool
    {
        $restricted = array_values(array_filter(array_map(
            static fn(string $item): string => strtolower(trim($item)),
            explode(',', $restrictedCsv)
        )));

        if (empty($restricted)) {
            return true;
        }

        if (!class_exists('sqlDAL')) {
            return true;
        }

        $sql = 'SELECT c.name, c.clean_name FROM videos v INNER JOIN categories c ON c.id = v.categories_id WHERE v.id = ? LIMIT 1';
        $res = sqlDAL::readSql($sql, 'i', [$videoId]);
        $row = sqlDAL::fetchAssoc($res);
        sqlDAL::close($res);

        if (!is_array($row)) {
            return false;
        }

        return in_array(strtolower(trim((string) ($row['name'] ?? ''))), $restricted, true)
            || in_array(strtolower(trim((string) ($row['clean_name'] ?? ''))), $restricted, true);
    }

    private function userBelongsToGroup(int $userId, string $groupName): bool
    {
        if (class_exists('UserGroups') && method_exists('UserGroups', 'getUserGroups')) {
            $groups = UserGroups::getUserGroups($userId);
            if (is_array($groups)) {
                foreach ($groups as $grp) {
                    $name = is_array($grp) ? ($grp['group_name'] ?? '') : ($grp->group_name ?? '');
                    if (strcasecmp(trim((string) $name), $groupName) === 0) {
                        return true;
                    }
                }
            }
        }

        if (!class_exists('sqlDAL')) {
            return false;
        }

        $sql = 'SELECT 1 AS found FROM users_has_users_groups uhg '
            . 'INNER JOIN users_groups ug ON ug.id = uhg.users_groups_id '
            . 'WHERE uhg.users_id = ? AND ug.group_name = ? LIMIT 1';
        $res = sqlDAL::readSql($sql, 'is', [$userId, $groupName]);
        $row = sqlDAL::fetchAssoc($res);
        sqlDAL::close($res);
        return is_array($row);
    }
}
