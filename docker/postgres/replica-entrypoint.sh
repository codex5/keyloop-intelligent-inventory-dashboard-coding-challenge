#!/bin/sh
# Read replica: on first start, clone the primary with pg_basebackup (which also
# writes the standby settings), then run PostgreSQL as a hot standby that streams
# every change from the primary.
set -e
if [ ! -s "$PGDATA/PG_VERSION" ]; then
  echo "replica: cloning $PRIMARY_HOST"
  rm -rf "${PGDATA:?}"/*
  until PGPASSWORD="$REPLICATION_PASSWORD" pg_basebackup -h "$PRIMARY_HOST" -U "$REPLICATION_USER" \
      -D "$PGDATA" -R -X stream -C -S replica_1 2>/tmp/basebackup.err; do
    # The slot survives if a previous attempt got that far; drop it by using a fresh clone.
    if grep -q 'already exists' /tmp/basebackup.err; then
      PGPASSWORD="$REPLICATION_PASSWORD" pg_basebackup -h "$PRIMARY_HOST" -U "$REPLICATION_USER" \
        -D "$PGDATA" -R -X stream -S replica_1 && break
    fi
    cat /tmp/basebackup.err; echo "replica: primary not ready, retrying"; sleep 2; rm -rf "${PGDATA:?}"/*
  done
  chmod 700 "$PGDATA"
fi
exec postgres -c hot_standby=on
