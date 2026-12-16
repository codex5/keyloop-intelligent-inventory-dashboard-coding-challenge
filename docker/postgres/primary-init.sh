#!/bin/sh
# Runs once, when the primary's data volume is first created:
#  - a role and an access rule for the streaming read replica;
#  - synchronous replication with remote_apply, so a write is acknowledged only once the
#    replica has applied it. Reads sent to the replica therefore always see committed
#    writes (no replication lag in the app), at the cost of writes waiting for the replica.
#    Set with ALTER SYSTEM so it takes effect at the next start, not during this init.
set -e
psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<SQL
CREATE ROLE ${REPLICATION_USER} WITH REPLICATION LOGIN PASSWORD '${REPLICATION_PASSWORD}';
ALTER SYSTEM SET synchronous_standby_names = '*';
ALTER SYSTEM SET synchronous_commit = 'remote_apply';
SQL
echo "host replication ${REPLICATION_USER} all scram-sha-256" >> "$PGDATA/pg_hba.conf"
