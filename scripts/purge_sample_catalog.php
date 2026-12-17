<?php
declare(strict_types=1);

/**
 * Safe 1-Click Purge for Temporary Sample Catalog Titles.
 *
 * Deletes ONLY videos flagged is_sample = 1 in custom_platform_video_meta
 * along with their generated sample media folders, stats, and empty sample playlists.
 * Leaves all real uploaded videos 100% untouched.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "CLI access only.\n";
    exit(1);
}

$repoRoot = dirname(__DIR__);
require_once $repoRoot . '/videos/configuration.php';
require_once $repoRoot . '/plugin/CustomPlatform/Objects/VideoMeta.php';

$videosDir = rtrim((string) ($global['systemRootPath'] ?? $repoRoot . '/'), '/\\') . DIRECTORY_SEPARATOR . 'videos';
$result = CustomPlatformVideoMeta::purgeSampleVideos($videosDir);

echo sprintf(
    "[purge_sample_catalog] Removed %d sample videos, %d sample media files, and %d empty sample playlists. Real videos untouched.\n",
    $result['deleted_videos'],
    $result['deleted_files'],
    $result['deleted_playlists']
);
