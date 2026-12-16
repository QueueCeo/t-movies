<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/Plugin.abstract.php';

/**
 * CustomPlatform AVideo Plugin:
 * - Reads centralized brand.json (never hardcodes brand names/colors/categories).
 * - Restricts paid categories and videos to the "Active Subscribers" User Group.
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
        $appName = (string) ($brand['app_name'] ?? 'Streaming Platform');
        return "Subscription access control, payment webhook integration, and Translator / Narrator badges for {$appName}.";
    }

    public function getPluginVersion(): string
    {
        return '1.0.0';
    }

    public function getDataObject(): stdClass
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
        $obj->paywallPath = '/subscribe';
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
     * Enforces login + Active Subscribers group membership on restricted categories/videos.
     */
    public function userCanWatchVideo($users_id, $videos_id): bool
    {
        $userId = (int) $users_id;
        $videoId = (int) $videos_id;
        $cfg = $this->getDataObject();

        // Administrators always have access
        if (class_exists('User') && method_exists('User', 'isAdmin') && User::isAdmin()) {
            return true;
        }

        if (!empty($cfg->requireLoginToWatch) && $userId <= 0) {
            return false;
        }

        if (empty($cfg->enforceSubscriberOnly) || $videoId <= 0) {
            return true;
        }

        if (!$this->isVideoRestricted($videoId, (string) ($cfg->restrictedCategories ?? ''))) {
            return true;
        }

        if ($userId <= 0) {
            return false;
        }

        $groupName = trim((string) ($cfg->subscriberGroupName ?? self::DEFAULT_SUBSCRIBER_GROUP));
        return $this->userBelongsToGroup($userId, $groupName);
    }

    public function userCanWatchVideoWithAds($users_id, $videos_id): bool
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

        // 1. Check explicit video fields or tags
        foreach (['translator', 'narrator', 'interpreter'] as $field) {
            if (!empty($video[$field]) && is_string($video[$field])) {
                $clean = trim($video[$field]);
                if ($clean !== '') {
                    return $clean;
                }
            }
        }

        // 2. Parse structured prefix in title or description (e.g. "Translator: Rocky Kirabiranya")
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

    public function getHeadCode(): string
    {
        global $global, $video;
        $cfg = $this->getDataObject();
        if (empty($cfg->showTranslatorBadge)) {
            return '';
        }

        $rootUrl = rtrim((string) ($global['webSiteRootURL'] ?? '/'), '/') . '/';
        $translator = is_array($video ?? null) ? self::extractTranslatorFromVideo($video) : null;
        $jsonTranslator = json_encode($translator, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);

        $html = '<script>window.CUSTOM_PLATFORM_TRANSLATOR = ' . ($jsonTranslator !== false ? $jsonTranslator : 'null') . ';</script>' . "\n";
        $html .= '<script defer src="' . htmlspecialchars($rootUrl . 'plugin/CustomPlatform/translator-badge.js', ENT_QUOTES, 'UTF-8') . '"></script>' . "\n";
        return $html;
    }

    public function getFooterCode(): string
    {
        global $video;
        $cfg = $this->getDataObject();
        if (empty($cfg->showTranslatorBadge) || !is_array($video ?? null)) {
            return '';
        }

        $translator = self::extractTranslatorFromVideo($video);
        if ($translator === null) {
            return '';
        }

        return '<div id="custom-platform-watch-translator" style="display:none;">'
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

        $db = $this->getMysqli();
        if ($db === null) {
            return true;
        }

        $stmt = $db->prepare(
            'SELECT c.name, c.clean_name FROM videos v INNER JOIN categories c ON c.id = v.categories_id WHERE v.id = ? LIMIT 1'
        );
        if ($stmt === false) {
            return true;
        }

        $stmt->bind_param('i', $videoId);
        $stmt->execute();
        $catName = '';
        $cleanName = '';
        $stmt->bind_result($catName, $cleanName);
        $found = $stmt->fetch();
        $stmt->close();

        if (!$found) {
            return false;
        }

        return in_array(strtolower(trim((string) $catName)), $restricted, true)
            || in_array(strtolower(trim((string) $cleanName)), $restricted, true);
    }

    private function userBelongsToGroup(int $userId, string $groupName): bool
    {
        $db = $this->getMysqli();
        if ($db === null) {
            return false;
        }

        $stmt = $db->prepare(
            'SELECT 1 FROM users_has_users_groups uhg '
            . 'INNER JOIN users_groups ug ON ug.id = uhg.users_groups_id '
            . 'WHERE uhg.users_id = ? AND ug.group_name = ? LIMIT 1'
        );
        if ($stmt === false) {
            return false;
        }

        $stmt->bind_param('is', $userId, $groupName);
        $stmt->execute();
        $stmt->store_result();
        $hasGroup = $stmt->num_rows > 0;
        $stmt->close();
        return $hasGroup;
    }

    private function getMysqli(): ?mysqli
    {
        global $global;
        if (isset($global['mysqli']) && $global['mysqli'] instanceof mysqli) {
            return $global['mysqli'];
        }
        return null;
    }
}
