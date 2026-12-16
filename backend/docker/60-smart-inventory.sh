#!/bin/sh
# Container start-up hook (serversideup/php runs /etc/entrypoint.d/* before the main command).
# Only the one-off "migrate" service sets RUN_MIGRATIONS=true, so API replicas never race
# each other on schema changes.
set -e
cd /var/www/html

if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
  echo "smart-inventory: applying migrations"
  php artisan migrate --force --no-interaction
  if [ "${SEED_DEMO_DATA:-false}" = "true" ]; then
    echo "smart-inventory: loading demo data (skipped if data already exists)"
    php artisan db:seed --force --no-interaction
  fi
fi

php artisan config:cache
php artisan route:cache
