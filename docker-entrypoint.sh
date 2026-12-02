#!/bin/sh
set -e

# Fix permissions for storage and bootstrap/cache
mkdir -p /var/www/storage/framework/views /var/www/storage/framework/sessions /var/www/storage/framework/cache
chown -R www-data:www-data /var/www/storage /var/www/bootstrap/cache 2>/dev/null || true
chmod -R 777 /var/www/storage /var/www/bootstrap/cache 2>/dev/null || true

# Cache konfigurasi, route, view, dan event hanya di produksi (dev tetap segar).
if [ "$1" = "php-fpm" ] && [ "$APP_ENV" = "production" ]; then
    cd /var/www
    php artisan optimize || true
    php artisan filament:cache-components || true
    chown -R www-data:www-data /var/www/storage /var/www/bootstrap/cache 2>/dev/null || true
fi

exec "$@"
