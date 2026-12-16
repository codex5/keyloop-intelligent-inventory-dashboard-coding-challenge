#!/usr/bin/env bash
# Exercise every endpoint against a running server: ./scripts/curl-examples.sh [base-url]
set -euo pipefail
BASE="${1:-http://localhost:8000}"
D=1
say() { printf '\n\033[1m# %s\033[0m\n' "$*"; }

say "Dealerships"
curl -s "$BASE/api/v1/dealerships"; echo

say "Dashboard summary"
curl -s "$BASE/api/v1/dealerships/$D/summary"; echo

say "Filter options (makes and models in stock)"
curl -s "$BASE/api/v1/dealerships/$D/facets"; echo

say "Inventory filtered by make, 30-120 days old, oldest first"
curl -s "$BASE/api/v1/dealerships/$D/vehicles?make=ford&min_age_days=30&max_age_days=120&page_size=3"; echo

say "Aging stock with no action logged yet (the manager's to-do list)"
curl -s "$BASE/api/v1/dealerships/$D/vehicles?aging=true&action_status=NONE&page_size=3"; echo

VID=$(curl -s "$BASE/api/v1/dealerships/$D/aging-stock?page_size=1" | python3 -c 'import json,sys; print(json.load(sys.stdin)["items"][0]["id"])')
say "Log an action for aging vehicle $VID"
curl -s -X POST "$BASE/api/v1/dealerships/$D/vehicles/$VID/actions" \
  -H 'Content-Type: application/json' \
  -d '{"status":"PRICE_REDUCTION_PLANNED","note":"Reduce by 5% on Friday","created_by":"manager@dealer.example"}'; echo

say "Action history for vehicle $VID"
curl -s "$BASE/api/v1/dealerships/$D/vehicles/$VID/actions"; echo

FRESH=$(curl -s "$BASE/api/v1/dealerships/$D/vehicles?sort=age_asc&page_size=1" | python3 -c 'import json,sys; print(json.load(sys.stdin)["items"][0]["id"])')
say "Rejected: action on non-aging vehicle $FRESH (expect 409)"
curl -s -i -X POST "$BASE/api/v1/dealerships/$D/vehicles/$FRESH/actions" \
  -H 'Content-Type: application/json' -d '{"status":"WHOLESALE","created_by":"manager"}' | sed -n '1p;$p'; echo

say "Health and metrics"
curl -s "$BASE/health/ready"; echo
curl -s "$BASE/metrics" | grep -E '^(http_requests_total|inventory_actions_logged_total)' | head -5
