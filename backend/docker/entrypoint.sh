#!/usr/bin/env sh
set -eu

cd /var/www/html

mkdir -p storage/logs storage/framework/cache storage/framework/sessions storage/framework/views bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache

# Production AND staging build the config, route and view caches. Without them every request re-reads the config and parses all the
# routes, which on a 0.5 vCPU task capped the API at about 30 requests a second. Staging must run like production or its load tests
# say nothing about production (and a cache problem would first show up in production).
case "${APP_ENV:-production}" in
  production|staging)
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
    ;;
esac

if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
  php artisan migrate --force
  php artisan ai:sync-pricing-catalog
fi

exec "$@"
