<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/Plugin.abstract.php';

/**
 * CustomPlatform AVideo Plugin:
 * - Reads centralized brand.json (never hardcodes brand names/colors/categories).
 * - Implements AVideo's PluginAbstract tri-state int contract (-1 deny, 0 abstain, 1 allow)
 *   to restrict paid categories and videos to the "Active Subscribers" User Group.
 * - Renders a clean "Translator / Narrator" badge on video cards and watch pages.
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
        return "Subscription access control, HMAC payment webhook integration, and Translator / Narrator badges for {$appName}.";
    }

    public function getPluginVersion(): string
    {
        return '1.0.0';
    }

    /**
     * Defines editable plugin parameters persisted in plugins.object_data.
     * PluginAbstract::getDataObject() merges DB values over this template.
     */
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
        $obj->showTranslatorBadge = true;
        $obj->paywallPath = '/user';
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

        // Administrators always retain access (abstain so core admin check approves)
        if ($userId > 0 && class_exists('User') && method_exists('User', 'isAdmin') && User::isAdmin($userId)) {
            return 0;
        }

        if (!empty($cfg->requireLoginToWatch) && $userId <= 0) {
            return -1;
        }

        if (empty($cfg->enforceSubscriberOnly) || $videoId <= 0) {
            return 0;
        }

        if (!$this->isVideoRestricted($videoId, (string) ($cfg->restrictedCategories ?? ''))) {
            return 0;
        }

        if ($userId <= 0) {
            return -1;
        }

        $groupName = trim((string) ($cfg->subscriberGroupName ?? self::DEFAULT_SUBSCRIBER_GROUP));
        return $this->userBelongsToGroup($userId, $groupName) ? 0 : -1;
    }

    public function userCanWatchVideoWithAds($users_id, $videos_id)
    {
        return $this->userCanWatchVideo($users_id, $videos_id);
    }

    /**
     * Extracts Translator / Narrator name from video metadata, tags, or description.
     */
    public static function extractTranslatorFromVideo(?array $video): ?string
    {
        if (empty($video)) {
            return null;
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

    public function getHeadCode(): string
    {
        global $global;
        $cfg = $this->getDataObject();
        if (empty($cfg->showTranslatorBadge)) {
            return '';
        }

        $rootUrl = rtrim((string) ($global['webSiteRootURL'] ?? '/'), '/') . '/';
        $translator = self::extractTranslatorFromVideo($this->resolveCurrentVideo());
        $jsonTranslator = json_encode($translator, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);

        $html = '<script>window.CUSTOM_PLATFORM_TRANSLATOR = ' . ($jsonTranslator !== false ? $jsonTranslator : 'null') . ';</script>' . "\n";
        $html .= '<script defer src="' . htmlspecialchars($rootUrl . 'plugin/CustomPlatform/translator-badge.js', ENT_QUOTES, 'UTF-8') . '"></script>' . "\n";
        return $html;
    }

    public function getFooterCode(): string
    {
        $cfg = $this->getDataObject();
        if (empty($cfg->showTranslatorBadge)) {
            return '';
        }

        $translator = self::extractTranslatorFromVideo($this->resolveCurrentVideo());
        if ($translator === null) {
            return '';
        }

        return '<div id="custom-platform-watch-translator" data-translator="'
            . htmlspecialchars($translator, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '" style="display:none;">'
            . self::renderTranslatorBadge($translator, true)
            . '</div>';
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
