<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/videos/configuration.php';
require_once dirname(__DIR__) . '/CustomPlatform.php';
require_once __DIR__ . '/layout.php';

$appName = (string) (CustomPlatform::loadBrandConfig()['app_name'] ?? 'Queue Movies');

cp_render_legal_page('Refund & Cancellation Policy', 'Billing', [
    [
        'heading' => '1. Cancellation',
        'body' => "[OWNER: review/replace with final legal text] You may cancel your {$appName} subscription at any time. Access remains active through the end of your current paid billing window.",
    ],
    [
        'heading' => '2. Duplicate Charges & Technical Issues',
        'body' => "[OWNER: review/replace with final legal text] If you were charged twice or experienced a verified billing error, contact support within 7 days with your transaction reference for a full review and refund.",
    ],
]);
