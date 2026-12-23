<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/videos/configuration.php';
require_once dirname(__DIR__) . '/CustomPlatform.php';
require_once __DIR__ . '/layout.php';

$appName = (string) (CustomPlatform::loadBrandConfig()['app_name'] ?? 'Queue Movies');

cp_render_legal_page('Terms of Service', 'Legal & Usage', [
    [
        'heading' => '1. Acceptance of Terms',
        'body' => "[OWNER: review/replace with final legal text] By creating an account or streaming content on {$appName}, you agree to these Terms of Service and all applicable laws.",
    ],
    [
        'heading' => '2. Subscriptions & Account Sharing',
        'body' => "[OWNER: review/replace with final legal text] Paid subscriptions grant a personal, non-transferable license to stream titles while your Active Subscriber pass is current. Redistributing stream URLs, downloading raw media, or bypassing access controls is strictly prohibited and may result in immediate termination.",
    ],
    [
        'heading' => '3. Content Availability & Changes',
        'body' => "[OWNER: review/replace with final legal text] Catalog availability, translator editions, and subscription pricing may change with notice.",
    ],
]);
