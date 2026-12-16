#!/bin/sh
# Bring the database to the latest schema, optionally load demo data, then start the app.
set -e

echo "entrypoint: applying migrations"
alembic upgrade head

if [ "${SI_SEED_DEMO_DATA:-false}" = "true" ]; then
  echo "entrypoint: loading demo data (skipped if data already exists)"
  python -m app.seed
fi

exec "$@"
