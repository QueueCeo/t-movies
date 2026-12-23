<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/videos/configuration.php';
require_once dirname(__DIR__) . '/CustomPlatform.php';
require_once __DIR__ . '/layout.php';

$appName = (string) (CustomPlatform::loadBrandConfig()['app_name'] ?? 'Queue Movies');

cp_render_legal_page('Privacy Policy', 'Data & Privacy', [
    [
        'heading' => '1. Information We Collect',
        'body' => "[OWNER: review/replace with final legal text] {$appName} collects only the account information needed to authenticate you (username, email, password hash), sync your Continue Watching progress and My List, and verify payment webhook confirmations.",
    ],
    [
        'heading' => '2. Payment Data Security',
        'body' => "[OWNER: review/replace with final legal text] Mobile Money and card payments are processed by licensed payment gateways. {$appName} never stores full card numbers, CVVs, or Mobile Money PINs.",
    ],
    [
        'heading' => '3. Data Retention & Deletion',
        'body' => "[OWNER: review/replace with final legal text] You may request export or deletion of your account data at any time through our Contact page.",
    ],
]);
