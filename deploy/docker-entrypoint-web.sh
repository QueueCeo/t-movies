#!/usr/bin/env sh
set -eu

mkdir -p /var/www/html/videos/userPhoto /var/www/html/videos/cache /var/www/html/cache /var/www/tmp

# Provision environment-driven configuration.php if missing on persistent storage
if [ ! -f /var/www/html/videos/configuration.php ] && [ -f /var/www/html/videos/configuration.template.php ]; then
    cp /var/www/html/videos/configuration.template.php /var/www/html/videos/configuration.php
    chmod 640 /var/www/html/videos/configuration.php
fi

# Mirror brand logos & favicons into videos/ for AVideo navbar & OG metadata
if [ -f /var/www/html/view/img/brand/logo-navbar.png ]; then
    cp /var/www/html/view/img/brand/logo-navbar.png /var/www/html/videos/userPhoto/logo.png
fi
if [ -f /var/www/html/view/img/brand/logo-small.png ]; then
    cp /var/www/html/view/img/brand/logo-small.png /var/www/html/videos/userPhoto/logo_small.png
fi
if [ -f /var/www/html/view/img/brand/favicon.ico ]; then
    cp /var/www/html/view/img/brand/favicon.ico /var/www/html/videos/favicon.ico
fi
if [ -f /var/www/html/view/img/brand/icon-192.png ]; then
    cp /var/www/html/view/img/brand/icon-192.png /var/www/html/videos/favicon.png
fi

chown -R www-data:www-data /var/www/html/videos /var/www/html/cache /var/www/tmp 2>/dev/null || true

exec apache2-foreground
