#!/bin/sh
# Bring the database to the latest schema, optionally load demo data, then cache config.
set -e
cd /var/www/html

echo "smart-inventory: applying migrations"
php artisan migrate --force --no-interaction

if [ "${SEED_DEMO_DATA:-false}" = "true" ]; then
  echo "smart-inventory: loading demo data (skipped if data already exists)"
  php artisan db:seed --force --no-interaction
fi

php artisan config:cache
php artisan route:cache
