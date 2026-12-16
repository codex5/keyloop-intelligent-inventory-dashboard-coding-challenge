#!/usr/bin/env bash
# Checks every node of the running Docker stack and prints PASS/FAIL per check.
# Usage: ./scripts/check-stack.sh            (run from the repository root, stack up)
set -uo pipefail
WEB="http://localhost:${WEB_PORT:-8080}"; LB="http://localhost:${LB_PORT:-8088}"
PROM="http://localhost:${PROMETHEUS_PORT:-9090}"; GRAFANA="http://localhost:${GRAFANA_PORT:-3300}"
JAEGER="http://localhost:${JAEGER_PORT:-16686}"; DMS="http://localhost:${DMS_PORT:-8090}"
PASSWORD="${DEMO_PASSWORD:-demo-password-123}"
fails=0
say() { printf '\n\033[1m# %s\033[0m\n' "$*"; }
check() {  # check "description" condition-command...
  local what="$1"; shift
  if "$@"; then printf '\033[32mPASS\033[0m %s\n' "$what"; else printf '\033[31mFAIL\033[0m %s\n' "$what"; fails=$((fails+1)); fi
}
psql_p() { docker compose exec -T db-primary psql -U smart_inventory -d smart_inventory -tAc "$1"; }
psql_r() { docker compose exec -T db-replica psql -U smart_inventory -d smart_inventory -tAc "$1"; }

say "Containers"
docker compose ps --format '{{.Service}}\t{{.State}}\t{{.Status}}' | sort

say "web (Vue SPA on nginx)"
check "SPA served at $WEB" test "$(curl -s -o /dev/null -w '%{http_code}' "$WEB/")" = 200

say "lb (load balancer) -> api x2"
servers=$(for i in $(seq 1 8); do curl -s -D - -o /dev/null "$LB/health/live" | tr -d '\r' | awk -F': ' 'tolower($1)=="x-served-by"{print $2}'; done | sort | uniq -c)
echo "$servers"
check "requests are spread over 2 API replicas" test "$(echo "$servers" | wc -l)" -eq 2

say "db-primary -> db-replica (streaming replication)"
psql_p "select 'replica: ' || application_name || ', state ' || state || ', ' || sync_state from pg_stat_replication"
check "replica is streaming synchronously" test "$(psql_p "select count(*) from pg_stat_replication where state='streaming' and sync_state='sync'")" = 1
check "replica is read-only (in recovery)" test "$(psql_r "select pg_is_in_recovery()")" = t

say "A write through the API is on the replica immediately"
TOKEN=$(curl -s -X POST "$WEB/api/v1/auth/login" -H 'Content-Type: application/json' \
  -d "{\"email\":\"admin@group.example\",\"password\":\"$PASSWORD\"}" | python3 -c 'import json,sys; print(json.load(sys.stdin)["access_token"])')
VID=$(curl -s -H "Authorization: Bearer $TOKEN" "$WEB/api/v1/dealerships/1/aging-stock?page_size=1" | python3 -c 'import json,sys; print(json.load(sys.stdin)["items"][0]["id"])')
KEY="stack-check-$(date +%s)"
curl -s -o /dev/null -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -H "Idempotency-Key: $KEY" \
  -X POST "$WEB/api/v1/dealerships/1/vehicles/$VID/actions" -d '{"status":"UNDER_REVIEW","note":"stack check"}'
check "action row present on the primary" test "$(psql_p "select count(*) from vehicle_actions where idempotency_key='$KEY'")" = 1
check "same row already on the replica"   test "$(psql_r "select count(*) from vehicle_actions where idempotency_key='$KEY'")" = 1

say "redis (shared metrics and cache)"
check "redis answers PONG" test "$(docker compose exec -T redis redis-cli ping | tr -d '\r')" = PONG

say "dms (mock dealer management system) -> scheduler import"
check "DMS feed answers" test "$(curl -s -o /dev/null -w '%{http_code}' "$DMS/dealers/1/stock")" = 200
if [ "$(psql_p "select count(*) from vehicles where vin like 'DMS%'")" = 0 ]; then
  echo "scheduler has not run yet (it runs every minute), importing now:"
  docker compose exec -T scheduler php artisan inventory:import-dms
fi
docker compose logs scheduler 2>/dev/null | grep -E "import-dms" | tail -2
check "imported DMS vehicles are in the database" test "$(psql_p "select count(*) from vehicles where vin like 'DMS%'")" -gt 0

say "prometheus scrapes /metrics"
for _ in $(seq 1 20); do  # the first scrape can take up to 10 seconds after start-up
  curl -s "$PROM/api/v1/query?query=inventory_aging_vehicles" | grep -q dealership && break; sleep 2
done
curl -s "$PROM/api/v1/targets" | python3 -c 'import json,sys; [print(t["scrapeUrl"], t["health"]) for t in json.load(sys.stdin)["data"]["activeTargets"]]'
check "aging stock gauge is in Prometheus" sh -c "curl -s '$PROM/api/v1/query?query=inventory_aging_vehicles' | grep -q dealership"

say "grafana dashboard"
check "Smart Inventory dashboard provisioned" sh -c "curl -s '$GRAFANA/api/dashboards/uid/smart-inventory' | grep -q '\"title\":\"Smart Inventory\"'"

say "jaeger traces (OpenTelemetry)"
sleep 2
curl -s "$JAEGER/api/traces?service=smart-inventory-api&limit=50" | python3 -c '
import json,sys
spans=[s for t in json.load(sys.stdin)["data"] for s in t["spans"] if s["operationName"]=="db.query"]
tag=lambda s,k: next((x["value"] for x in s["tags"] if x["key"]==k), None)
nodes=sorted({tag(s,"server.address") for s in spans})
counts={n: sum(1 for s in spans if tag(s, "server.address")==n) for n in nodes}
print("SQL spans by database node:", counts)'
check "traces show reads on db-replica and writes on db-primary" sh -c "curl -s '$JAEGER/api/traces?service=smart-inventory-api&limit=50' | grep -q db-replica && curl -s '$JAEGER/api/traces?service=smart-inventory-api&limit=50' | grep -q db-primary"

say "Result"
if [ "$fails" -eq 0 ]; then printf '\033[32mAll checks passed\033[0m\n'; else printf '\033[31m%s check(s) failed\033[0m\n' "$fails"; exit 1; fi
