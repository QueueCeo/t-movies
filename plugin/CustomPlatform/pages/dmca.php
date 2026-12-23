<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/videos/configuration.php';
require_once dirname(__DIR__) . '/CustomPlatform.php';
require_once __DIR__ . '/layout.php';

$appName = (string) (CustomPlatform::loadBrandConfig()['app_name'] ?? 'Queue Movies');

cp_render_legal_page('Copyright & DMCA Takedown Policy', 'Intellectual Property', [
    [
        'heading' => '1. Reporting Copyright Infringement',
        'body' => "[OWNER: review/replace with final legal text] {$appName} respects intellectual property rights and supports immediate takedown of unauthorized titles. Rights holders should submit a notice via our Contact page identifying the exact title URL, proof of ownership, and contact details.",
    ],
    [
        'heading' => '2. Rapid Removal & Counter-Notice',
        'body' => "[OWNER: review/replace with final legal text] Valid takedown notices are actioned immediately by hiding the disputed title from catalog and stream delivery pending review.",
    ],
]);
