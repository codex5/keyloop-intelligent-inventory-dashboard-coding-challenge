#!/usr/bin/env bash
# Exercise every endpoint against a running server: ./scripts/curl-examples.sh [base-url]
set -euo pipefail
BASE="${1:-http://localhost:8000}"
EMAIL="${SI_DEMO_EMAIL:-admin@group.example}"
PASSWORD="${SI_DEMO_PASSWORD:-demo-password-123}"
D=1
say() { printf '\n\033[1m# %s\033[0m\n' "$*"; }

say "Without a token every API call is refused (expect 401)"
curl -s -o /dev/null -w "%{http_code}\n" "$BASE/api/v1/dealerships"

say "Log in as $EMAIL"
LOGIN=$(curl -s -X POST "$BASE/api/v1/auth/login" -H 'Content-Type: application/json' \
  -d "{\"email\":\"$EMAIL\",\"password\":\"$PASSWORD\"}")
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
curl -s -H "$AUTH" "$BASE/api/v1/dealerships/$D/facets"; echo

say "Inventory filtered by make, 30-120 days old, oldest first"
curl -s -H "$AUTH" "$BASE/api/v1/dealerships/$D/vehicles?make=ford&min_age_days=30&max_age_days=120&page_size=3"; echo

say "Aging stock with no action logged yet (the manager's to-do list)"
curl -s -H "$AUTH" "$BASE/api/v1/dealerships/$D/vehicles?aging=true&action_status=NONE&page_size=3"; echo

VID=$(curl -s -H "$AUTH" "$BASE/api/v1/dealerships/$D/aging-stock?page_size=1" | python3 -c 'import json,sys; print(json.load(sys.stdin)["items"][0]["id"])')
say "Log an action for aging vehicle $VID"
curl -s -H "$AUTH" -X POST "$BASE/api/v1/dealerships/$D/vehicles/$VID/actions" \
  -H 'Content-Type: application/json' -H "Idempotency-Key: demo-$VID-$(date +%s)" \
  -d '{"status":"PRICE_REDUCTION_PLANNED","note":"Reduce by 5% on Friday"}'; echo

say "Action history for vehicle $VID"
curl -s -H "$AUTH" "$BASE/api/v1/dealerships/$D/vehicles/$VID/actions"; echo

FRESH=$(curl -s -H "$AUTH" "$BASE/api/v1/dealerships/$D/vehicles?sort=age_asc&page_size=1" | python3 -c 'import json,sys; print(json.load(sys.stdin)["items"][0]["id"])')
say "Rejected: action on non-aging vehicle $FRESH (expect 409)"
curl -s -H "$AUTH" -i -X POST "$BASE/api/v1/dealerships/$D/vehicles/$FRESH/actions" \
  -H 'Content-Type: application/json' -d '{"status":"WHOLESALE"}' | sed -n '1p;$p'; echo

say "Log out, then the same token is refused (expect 204 then 401)"
curl -s -o /dev/null -w "%{http_code}\n" -X POST -H "$AUTH" "$BASE/api/v1/auth/logout"
curl -s -o /dev/null -w "%{http_code}\n" -H "$AUTH" "$BASE/api/v1/auth/me"

say "Health and metrics (public)"
curl -s "$BASE/health/ready"; echo
curl -s "$BASE/metrics" | grep -E "^(http_requests_total|inventory_actions_logged_total|auth_logins_total)" | head -5
