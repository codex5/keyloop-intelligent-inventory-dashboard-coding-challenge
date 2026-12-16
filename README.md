# Smart Inventory: Laravel + Vue

Keyloop technical assessment, **Scenario B: The Intelligent Inventory Dashboard**.

A dashboard for dealership managers: a live view of vehicle stock with filters (make, model, age), automatic flagging of **aging stock** (in stock for more than 90 days), and a way to log and keep a status or proposed action (for example "Price reduction planned") for each aging vehicle.

* **Backend:** Laravel 13 REST API (PHP 8.3) with PostgreSQL, token login (Sanctum), role-based dealership access.
* **Frontend:** Vue 3 single-page app (Vite), served by nginx, which also proxies the API.
* **Design:** [docs/SYSTEM_DESIGN.md](docs/SYSTEM_DESIGN.md): architecture, data flow, technology choices, observability, assumptions.
* **Test cases and videos:** [docs/TEST_CASES.md](docs/TEST_CASES.md) lists every test case with a screen recording of each run ([docs/videos/](docs/videos/)).
* **Requirement map:** [docs/SUBMISSION_CHECKLIST.md](docs/SUBMISSION_CHECKLIST.md) shows where each part of the brief is met. Video plan: [docs/VIDEO_SCRIPT.md](docs/VIDEO_SCRIPT.md).

![Dashboard](docs/screenshots/dashboard.png)

---

## Quick start with Docker (recommended)

Requires Docker Desktop (or any Docker Engine with Compose v2). From the repository root:

```bash
docker compose up --build
```

This starts three containers:

| Service | URL | What it is |
|---|---|---|
| `web` | **http://localhost:8080** | The Vue app (nginx), also proxies `/api` and `/health` to the API |
| `api` | http://localhost:8081 | Laravel API (nginx + PHP-FPM) |
| `db` | `localhost:5433` | PostgreSQL 17 (user, password and database: `smart_inventory`) |

On start the API container runs the migrations, then loads demo data into an empty database (2 dealerships, 120 vehicles, some with actions already logged, 3 demo users). Restarting keeps your data: demo data is never loaded twice. To start again from scratch:

```bash
docker compose down -v && docker compose up --build
```

### Demo users

All demo users have the password `demo-password-123` (set by `DEMO_PASSWORD`; local demo data only). The sign-in screen has one-click buttons for each.

| Email | Role | Sees |
|---|---|---|
| `manager@northside.example` | Manager | Northside Motors only |
| `manager@riverside.example` | Manager | Riverside Auto Group only |
| `admin@group.example` | Group admin | Both dealerships |

### Using the API from the command line

```bash
TOKEN=$(curl -s -X POST http://localhost:8080/api/v1/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"manager@northside.example","password":"demo-password-123"}' \
  | python3 -c 'import json,sys; print(json.load(sys.stdin)["access_token"])')

curl -H "Authorization: Bearer $TOKEN" http://localhost:8080/api/v1/dealerships/1/summary
curl -H "Authorization: Bearer $TOKEN" "http://localhost:8080/api/v1/dealerships/1/aging-stock?page_size=5"

# Log an action on an aging vehicle (use an id from the aging-stock answer)
curl -X POST -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: 6f1c0a52-demo' \
  -d '{"status":"PRICE_REDUCTION_PLANNED","note":"Drop 5% this weekend"}' \
  http://localhost:8080/api/v1/dealerships/1/vehicles/37/actions

curl -X POST -H "Authorization: Bearer $TOKEN" http://localhost:8080/api/v1/auth/logout   # token stops working
```

`./scripts/curl-examples.sh` runs a tour of every endpoint, including the error cases (no token, wrong dealership, non-aging vehicle, retry with the same idempotency key).

Useful commands:

| Command | What it does |
|---|---|
| `docker compose logs -f api` | Follow the API's JSON logs |
| `docker compose exec api php artisan db:seed --force` | Load demo data (skipped if data exists) |
| `docker compose exec db psql -U smart_inventory` | SQL shell |
| `docker compose down` | Stop, keep data |
| `docker compose down -v` | Stop and delete the database volume |

## Running without Docker

Requires PHP 8.3+ (with `pdo_sqlite`, or `pdo_pgsql` for PostgreSQL), Composer 2 and Node.js 22.12+.

```bash
# API on http://127.0.0.1:8000, using SQLite
cd backend
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed
php artisan serve

# Vue app on http://localhost:5173 (in a second terminal); Vite proxies /api to :8000
cd frontend
npm install
npm run dev
```

To point the dev server at another API, set `VITE_API_PROXY` (for example `VITE_API_PROXY=http://localhost:8081 npm run dev` to use the API from Docker).

### Configuration

Set in `backend/.env` or as container environment variables (see [docker-compose.yml](docker-compose.yml)).

| Variable | Default | Meaning |
|---|---|---|
| `INVENTORY_AGING_THRESHOLD_DAYS` | `90` | A vehicle is aging when its days in stock are **more than** this |
| `SANCTUM_EXPIRATION_MINUTES` | `480` | Lifetime of a login token |
| `DEMO_PASSWORD` | `demo-password-123` | Password given to the seeded demo users |
| `DEMO_VEHICLES_PER_DEALER` | `60` | Vehicles seeded per dealership |
| `SEED_DEMO_DATA` | `true` in Docker | Load demo data on container start when the database is empty |
| `DB_CONNECTION`, `DB_HOST`, ... | SQLite | Standard Laravel database settings |

Sign-in lockout (5 wrong passwords, then 15 minutes) and page sizes (25 by default, 100 at most) are in [backend/config/inventory.php](backend/config/inventory.php).

## Tests

```bash
cd backend && php artisan test          # 53 PHPUnit tests (unit + HTTP feature tests)
cd backend && vendor/bin/pint --test     # code style
cd frontend && npm test                  # 16 Vitest tests (API client, formatting, components)
cd frontend && npm run build             # production build
```

The PHPUnit suite uses in-memory SQLite by default. It also passes against PostgreSQL, for example against the Docker database:

```bash
docker compose exec db psql -U smart_inventory -c 'create database si_test'
cd backend && DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5433 DB_DATABASE=si_test \
  DB_USERNAME=smart_inventory DB_PASSWORD=smart_inventory php artisan test
```

What the tests cover:

| File | Covers |
|---|---|
| `backend/tests/Unit/AgingTest.php` | The aging rule at its boundaries (90 days is not aging, 91 is), future stock dates, date cut-offs |
| `backend/tests/Feature/VehiclesApiTest.php` | Filters (make, model, age range, aging, action status incl. "none yet"), sorting, paging, sold vehicles, summary, facets, validation errors |
| `backend/tests/Feature/ActionsApiTest.php` | Logging actions, history order, "current action", only aging unsold vehicles, who logged it comes from the token, idempotent retries (incl. a concurrent duplicate) |
| `backend/tests/Feature/AuthTest.php` | Login, wrong password, lockout, token expiry, logout revokes only that token, managers see only their dealerships (404 for others), group admin sees all |
| `frontend/tests/*.spec.js` | Token storage and 401 handling in the API client, idempotency key header, money and label formatting, the login form, filters and vehicle table |

Every test case, with its expected result and a screen recording, is in [docs/TEST_CASES.md](docs/TEST_CASES.md): the automated suites, 15 API cases run with cURL, and 7 end-to-end UI cases driven in Chrome.

Continuous integration runs all of the above plus a Docker smoke test on every push ([.github/workflows/ci.yml](.github/workflows/ci.yml)).

## API overview

All under `/api/v1`. Everything except login needs `Authorization: Bearer <token>`. Errors are `application/problem+json` with a `request_id`. A dealership the user may not see answers 404, the same as one that does not exist.

| Method | Path | Purpose |
|---|---|---|
| POST | `/auth/login` | `{"email", "password"}` → `{access_token, token_type, expires_at, user}`. 401 for bad credentials, 423 when locked |
| POST | `/auth/logout` | Revoke the token used for the call (204) |
| GET | `/auth/me` | The signed-in user, role and visible dealership ids |
| GET | `/dealerships` | Dealerships the signed-in user can see |
| GET | `/dealerships/{id}/vehicles` | Filterable, sortable, paginated inventory. Query: `make`, `model`, `min_age_days`, `max_age_days`, `aging`, `action_status` (a status, or `NONE` for "no action yet"), `vehicle_status`, `include_sold`, `sort` (`age_desc`, `age_asc`, `price_desc`, `price_asc`), `page`, `page_size` |
| GET | `/dealerships/{id}/aging-stock` | Aging vehicles only, oldest first (same filters) |
| GET | `/dealerships/{id}/summary` | Totals, aging count and value, aging vehicles with no action yet, counts by action |
| GET | `/dealerships/{id}/facets` | Makes and models in stock, for the filter dropdowns |
| GET | `/dealerships/{id}/vehicles/{vehicle_id}` | One vehicle with its current action |
| GET | `/dealerships/{id}/vehicles/{vehicle_id}/actions` | Action history, newest first |
| POST | `/dealerships/{id}/vehicles/{vehicle_id}/actions` | Log an action: `{"status": "PRICE_REDUCTION_PLANNED", "note": "..."}`. Who logged it comes from the token. Optional `Idempotency-Key` header: a retry with the same key returns the original action (200, `Idempotent-Replayed: true`) instead of a duplicate |
| GET | `/health/live`, `/health/ready` | Liveness, and readiness (checks the database) |

Action statuses: `UNDER_REVIEW`, `PRICE_REDUCTION_PLANNED`, `PROMOTION_PLANNED`, `TRANSFER_TO_BRANCH`, `SEND_TO_AUCTION`, `WHOLESALE`, `NO_ACTION_REQUIRED`.

Every vehicle in a response includes `days_in_stock`, `is_aging` and `current_action`.

## Project layout

```
docker-compose.yml              db + api + web
backend/                        Laravel API
  app/Domain/Aging.php            Pure aging rules (days in stock, is aging, date cut-offs)
  app/Services/InventoryService   Business rules: filters, summary, logging actions, dealership access
  app/Services/AuthService        Login, lockout, token issue
  app/Http/Controllers/Api/       Thin HTTP layer
  app/Http/Requests/              Input validation (the request contract)
  app/Http/Resources/             JSON shapes (the response contract)
  app/Http/Middleware/RequestContext.php  Request ids and access log
  app/Models/, app/Enums/         Eloquent models and enums
  bootstrap/app.php               Routing, middleware, problem+json error rendering
  config/inventory.php            Aging threshold, paging, lockout, demo data settings
  database/migrations/            Schema
  database/seeders/               Deterministic demo data
  routes/api.php, routes/health.php
  tests/                          PHPUnit
  Dockerfile, docker/60-smart-inventory.sh   Image and start-up hook (migrate, seed if empty, cache config)
frontend/                       Vue app
  src/api.js                      API client: token, errors, idempotency keys
  src/components/                 LoginView, DashboardView, SummaryTiles, FiltersBar, VehicleTable, ActionDialog
  tests/                          Vitest
  Dockerfile, nginx.conf          Build, then serve with nginx and proxy the API
scripts/
  curl-examples.sh                API test cases with cURL
  record-ui-test-cases.js         Drives and records the UI test cases
docs/
  SYSTEM_DESIGN.md                System design document
  TEST_CASES.md                   Every test case, with recordings
  videos/                         Screen recordings of the test runs
  SUBMISSION_CHECKLIST.md         Where each requirement of the brief is met
  VIDEO_SCRIPT.md                 Suggested structure for the submission video
  screenshots/
```

## Key assumptions

Full list in [docs/SYSTEM_DESIGN.md](docs/SYSTEM_DESIGN.md#8-assumptions). The main ones: aging means strictly more than 90 days in stock, counted in whole days (UTC); sold vehicles are hidden from inventory unless asked for; actions can only be logged for aging, unsold vehicles; actions are an append-only history and the newest is the current status; managers see only their assigned dealerships, group admins see all.

---

## AI Collaboration Narrative

> **Before submitting:** this section is a draft based on how the build actually went. Rewrite it in your own words, and add what you personally checked, changed or pushed back on.

### Strategy

The stack was built with an AI coding agent (Claude, in Claude Code), directed the way I would direct a colleague: agree the behaviour first, then build in small layers and verify each one.

1. **Behaviour first.** The business rules (aging boundary, who may see which dealership, which vehicles can take an action, retry safety) were written down before any code, then expressed as tests named after the behaviour.
2. **Layered build.** Pure aging rules, then schema and models, then the service, then the HTTP layer and error format, then login, then the Vue app, then Docker.
3. **Use the framework, not around it.** Sanctum for tokens, FormRequests for validation, API Resources for response shapes, `ofMany` for "current action": less custom code to review.

### Verification

* **Ran everything and read the output.** Every endpoint was called by hand against a running server, and the answers were read, not just the status codes. This found two problems the first version had: an unauthenticated call returned 500 (Laravel tried to redirect to a login page that an API does not have) and the health check failed once the web middleware was removed. Both were fixed and are now covered by tests.
* **Mutation checks on the tests.** To prove the tests guard the rules, rules were broken on purpose and the suite run again: changing the aging rule from "more than" to "at least" failed 4 tests; not saving the failed-login counter failed the lockout test; skipping the dealership access check failed the access test; inverting the "no action yet" filter failed its test. Each was reverted.
* **Both databases.** The PHPUnit suite passes on SQLite and on PostgreSQL.
* **Docker from empty.** The stack was started from an empty volume: migrations ran, 120 vehicles and 3 users were loaded, a restart did not load them twice, and the API was exercised through the nginx proxy (login, summary, aging stock, logging an action, retrying with the same key, logout). The first start failed because the image's web server tried to listen on IPv6, which some Docker hosts lack; it now listens on IPv4 only.
* **Real browser.** The Vue app was driven in headless Chrome: wrong password, sign-in as a manager who sees only one dealership, filters, aging stock, logging an action and checking it survives a reload, logout. Each journey asserts its result and is recorded in `docs/videos/ui`.

### Owning the result

* Decisions I can explain: age computed from the stock date rather than stored; append-only action history; 404 rather than 403 for another dealership's data; idempotency keys so a double click or retry cannot log an action twice.
* Left out on purpose: importing stock from a dealer management system, user administration and password reset. They are described in the design document instead.
* *(Add here anything you changed after reviewing the code yourself.)*
