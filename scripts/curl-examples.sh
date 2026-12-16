#!/usr/bin/env bash
# Exercise every endpoint against a running stack: ./scripts/curl-examples.sh [base-url]
# Default base URL is the Vue app's nginx, which proxies /api and /health to the API.
set -euo pipefail
BASE="${1:-http://localhost:8080}"
EMAIL="${DEMO_EMAIL:-admin@group.example}"
PASSWORD="${DEMO_PASSWORD:-demo-password-123}"
D=1
say() { printf '\n\033[1m# %s\033[0m\n' "$*"; }
json() { python3 -c 'import json,sys; print(json.dumps(json.load(sys.stdin))[:400])'; }
login() {
  curl -s -X POST "$BASE/api/v1/auth/login" -H 'Content-Type: application/json' \
    -d "{\"email\":\"$1\",\"password\":\"$2\"}"
}

say "Without a token every API call is refused (expect 401)"
curl -s -w " -> %{http_code}\n" "$BASE/api/v1/dealerships"

say "Wrong password (expect 401)"
curl -s -o /dev/null -w "%{http_code}\n" -X POST "$BASE/api/v1/auth/login" -H 'Content-Type: application/json' \
  -d '{"email":"manager@riverside.example","password":"not-the-password"}'

say "Log in as $EMAIL"
LOGIN=$(login "$EMAIL" "$PASSWORD")
echo "$LOGIN" | python3 -c 'import json,sys; d=json.load(sys.stdin); print({k: d[k] for k in ("token_type", "expires_at", "user")})'
TOKEN=$(echo "$LOGIN" | python3 -c 'import json,sys; print(json.load(sys.stdin)["access_token"])')
AUTH="Authorization: Bearer $TOKEN"

say "Who am I"
curl -s -H "$AUTH" "$BASE/api/v1/auth/me"; echo

say "Dealerships"
curl -s -H "$AUTH" "$BASE/api/v1/dealerships"; echo

say "Dashboard summary"
curl -s -H "$AUTH" "$BASE/api/v1/dealerships/$D/summary"; echo

say "Filter options (makes and models in stock)"
curl -s -H "$AUTH" "$BASE/api/v1/dealerships/$D/facets" | json

say "Inventory filtered by make, 30-120 days old, oldest first"
curl -s -H "$AUTH" "$BASE/api/v1/dealerships/$D/vehicles?make=Ford&min_age_days=30&max_age_days=120&page_size=2" | json

say "Aging stock with no action logged yet (the manager's to-do list)"
curl -s -H "$AUTH" "$BASE/api/v1/dealerships/$D/vehicles?aging=true&action_status=NONE&page_size=2" | json

VID=$(curl -s -H "$AUTH" "$BASE/api/v1/dealerships/$D/vehicles?aging=true&action_status=NONE&page_size=1" | python3 -c 'import json,sys; print(json.load(sys.stdin)["items"][0]["id"])')
KEY="demo-$VID-$(date +%s)"
say "Log an action for aging vehicle $VID (expect 201)"
curl -s -w " -> %{http_code}\n" -H "$AUTH" -X POST "$BASE/api/v1/dealerships/$D/vehicles/$VID/actions" \
  -H 'Content-Type: application/json' -H "Idempotency-Key: $KEY" \
  -d '{"status":"PRICE_REDUCTION_PLANNED","note":"Reduce by 5% on Friday"}'

say "Same request again with the same Idempotency-Key: no duplicate (expect 200, Idempotent-Replayed)"
curl -s -D - -o /dev/null -H "$AUTH" -X POST "$BASE/api/v1/dealerships/$D/vehicles/$VID/actions" \
  -H 'Content-Type: application/json' -H "Idempotency-Key: $KEY" \
  -d '{"status":"PRICE_REDUCTION_PLANNED","note":"Reduce by 5% on Friday"}' | grep -iE '^HTTP|^idempotent'

say "Action history for vehicle $VID (newest first)"
curl -s -H "$AUTH" "$BASE/api/v1/dealerships/$D/vehicles/$VID/actions" | json

FRESH=$(curl -s -H "$AUTH" "$BASE/api/v1/dealerships/$D/vehicles?sort=age_asc&page_size=1" | python3 -c 'import json,sys; print(json.load(sys.stdin)["items"][0]["id"])')
say "Rejected: action on non-aging vehicle $FRESH (expect 409)"
curl -s -w " -> %{http_code}\n" -H "$AUTH" -X POST "$BASE/api/v1/dealerships/$D/vehicles/$FRESH/actions" \
  -H 'Content-Type: application/json' -d '{"status":"WHOLESALE"}'

say "Rejected: unknown status (expect 422)"
curl -s -w " -> %{http_code}\n" -H "$AUTH" -X POST "$BASE/api/v1/dealerships/$D/vehicles/$VID/actions" \
  -H 'Content-Type: application/json' -d '{"status":"SELL_IT_TOMORROW"}'

say "A Riverside manager cannot see Northside (dealership 1) data (expect 404)"
RTOKEN=$(login manager@riverside.example "$PASSWORD" | python3 -c 'import json,sys; print(json.load(sys.stdin)["access_token"])')
curl -s -w " -> %{http_code}\n" -H "Authorization: Bearer $RTOKEN" "$BASE/api/v1/dealerships/$D/summary"
curl -s -o /dev/null -X POST -H "Authorization: Bearer $RTOKEN" "$BASE/api/v1/auth/logout"

say "Log out, then the same token is refused (expect 204 then 401)"
curl -s -o /dev/null -w "%{http_code}\n" -X POST -H "$AUTH" "$BASE/api/v1/auth/logout"
curl -s -o /dev/null -w "%{http_code}\n" -H "$AUTH" "$BASE/api/v1/auth/me"

say "Health (public)"
curl -s "$BASE/health/live"; echo
curl -s "$BASE/health/ready"; echo
