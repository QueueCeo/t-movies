<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/videos/configuration.php';
require_once dirname(__DIR__) . '/CustomPlatform.php';
require_once __DIR__ . '/layout.php';

$appName = (string) (CustomPlatform::loadBrandConfig()['app_name'] ?? 'Queue Movies');

cp_render_legal_page("About {$appName}", 'Platform', [
    [
        'heading' => "Welcome to {$appName}",
        'body' => "{$appName} delivers curated Agasobanuye releases, Action hits, Series, and Comedy in adaptive HD across web, mobile, and living-room screens.",
    ],
    [
        'heading' => 'Support & Inquiries',
        'body' => '[OWNER: review/replace with final legal text] For subscription help, partnerships, or rights inquiries, reach out anytime via our Contact page.',
    ],
], false);
