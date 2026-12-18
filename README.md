# Smart Inventory: Laravel + Vue

Keyloop technical assessment, **Scenario B: The Intelligent Inventory Dashboard**.

A dashboard for dealership managers: a live view of vehicle stock with filters (make, model, age), automatic flagging of **aging stock** (in stock for more than 90 days), and a way to log and keep a status or proposed action (for example "Price reduction planned") for each aging vehicle.

* **Backend:** Laravel 13 REST API (PHP 8.3) with PostgreSQL, token login (Sanctum), role-based dealership access.
* **Frontend:** Vue 3 single-page app (Vite), served by nginx.
* **iOS app:** native SwiftUI app in [ios/](ios/) that signs in with a bearer token and manages stock through the same API ([below](#ios-app)).
* **Infrastructure (Docker Compose):** load balancer, two API replicas, PostgreSQL primary with a streaming read replica, Redis, a scheduler that imports stock from a mock dealer management system (DMS), and Prometheus, Grafana and Jaeger for metrics and traces.
* **Design:** [docs/SYSTEM_DESIGN.md](docs/SYSTEM_DESIGN.md): architecture, data flow, technology choices, observability, assumptions.
* **Test cases and videos:** [docs/TEST_CASES.md](docs/TEST_CASES.md) lists every test case with a screen recording of each run ([docs/videos/](docs/videos/)).
* **Submission video:** [https://youtu.be/lKCdRM1uLco](https://youtu.be/lKCdRM1uLco) (walkthrough of the design, implementation, AI collaboration and a demo).
* **Requirement map:** [docs/SUBMISSION_CHECKLIST.md](docs/SUBMISSION_CHECKLIST.md) shows where each part of the brief is met. Video plan: [docs/VIDEO_SCRIPT.md](docs/VIDEO_SCRIPT.md).

![Dashboard](docs/screenshots/dashboard.png)

![What docker compose up runs](docs/diagrams/02-docker-compose-topology.svg)

---

## Quick start with Docker (recommended)

Requires Docker Desktop (or any Docker Engine with Compose v2). From the repository root:

```bash
docker compose up --build
```

This starts the whole system, every node of the architecture in [docs/SYSTEM_DESIGN.md](docs/SYSTEM_DESIGN.md#22-what-is-built-docker-compose):

| Service | URL | What it is |
|---|---|---|
| `web` | **http://localhost:8080** | The Vue app (nginx); sends `/api` and `/health` to the load balancer |
| `lb` | http://localhost:8088 | nginx load balancer, round robin over the API replicas, rate limit 20 req/s per IP |
| `api` (x2) | (behind `lb`) | Laravel API replicas (nginx + PHP-FPM); each response says which replica served it (`X-Served-By`) |
| `db-primary` | `localhost:5433` | PostgreSQL 17, takes every write (user, password and database: `smart_inventory`) |
| `db-replica` | (internal) | PostgreSQL streaming replica, serves the API's reads; synchronous, so reads always see committed writes |
| `redis` | (internal) | Shared metrics counters and cache for all replicas |
| `migrate` | (runs once) | Applies migrations and loads demo data, then exits, so replicas never race on the schema |
| `scheduler` | (internal) | Laravel scheduler: imports stock from the DMS every minute (`php artisan inventory:import-dms`) |
| `dms` | http://localhost:8090/dealers/1/stock | Mock dealer management system: a stock feed where vehicles arrive and sell over time |
| `prometheus` | http://localhost:9090 | Scrapes `/metrics`: request rate, errors, latency, logins, actions, aging stock, DMS imports |
| `grafana` | http://localhost:3300 | "Smart Inventory" dashboard (no login needed locally) |
| `jaeger` | http://localhost:16686 | Traces: one span per request with a child span per SQL query, labelled primary or replica. Light/dark theme button at the top right |

Demo data is 2 dealerships, 120 vehicles (some with actions already logged) and 3 demo users; vehicles from the DMS are added every few minutes. Restarting keeps your data: demo data is never loaded twice. To start again from scratch:

```bash
docker compose down -v && docker compose up --build
```

Check every node at once (load balancing, replication, DMS import, metrics, traces):

```bash
./scripts/check-stack.sh
```

**Port already in use?** Every host port can be changed: `WEB_PORT`, `LB_PORT`, `DB_PORT`, `DMS_PORT`, `PROMETHEUS_PORT`, `GRAFANA_PORT`, `JAEGER_PORT`. For example `WEB_PORT=9080 docker compose up --build`. To see what holds a port on macOS: `lsof -nP -iTCP:8080 -sTCP:LISTEN`.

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
| `docker compose logs -f api` | Follow the API replicas' JSON logs |
| `docker compose logs -f scheduler` | See each DMS import run |
| `docker compose up -d --scale api=3` | Run three API replicas; the load balancer picks them up |
| `docker compose exec api php artisan db:seed --force` | Load demo data (skipped if data exists) |
| `docker compose exec db-primary psql -U smart_inventory` | SQL shell |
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

To point the dev server at another API, set `VITE_API_PROXY` (for example `VITE_API_PROXY=http://localhost:8088 npm run dev` to use the API from Docker).

### Configuration

Set in `backend/.env` or as container environment variables (see [docker-compose.yml](docker-compose.yml)).

| Variable | Default | Meaning |
|---|---|---|
| `INVENTORY_AGING_THRESHOLD_DAYS` | `90` | A vehicle is aging when its days in stock are **more than** this |
| `SANCTUM_EXPIRATION_MINUTES` | `480` | Lifetime of a login token |
| `DEMO_PASSWORD` | `demo-password-123` | Password given to the seeded demo users |
| `DEMO_VEHICLES_PER_DEALER` | `60` | Vehicles seeded per dealership |
| `SEED_DEMO_DATA` | `true` in Docker | With `RUN_MIGRATIONS=true` (the `migrate` service), load demo data when the database is empty |
| `DB_CONNECTION`, `DB_HOST`, ... | SQLite | Standard Laravel database settings; `DB_HOST` takes the writes |
| `DB_READ_HOST` | same as `DB_HOST` | Database node for reads (the replica in Docker) |
| `METRICS_STORE` | `memory` | `redis` to share Prometheus counters across replicas (needs `REDIS_HOST`) |
| `OTEL_EXPORTER_OTLP_ENDPOINT` | not set (no tracing) | OTLP/HTTP endpoint for traces, e.g. `http://jaeger:4318` |
| `DMS_BASE_URL` | not set (no import) | Dealer management system feed for `inventory:import-dms` |

Sign-in lockout (5 wrong passwords, then 15 minutes) and page sizes (25 by default, 100 at most) are in [backend/config/inventory.php](backend/config/inventory.php).

## iOS app

A native iPhone and iPad app (SwiftUI, iOS 18+) in [ios/](ios/). It uses the same REST API as the web app:

* **Sign in** with email and password (`POST /api/v1/auth/login`). The bearer token is kept in the Keychain, checked with `GET /auth/me` at launch, and revoked on the server when you sign out. Any 401 (token expired or revoked) returns to the sign-in screen. One-tap buttons for the demo users.
* **Overview:** the dashboard tiles (vehicles, stock value, aging vehicles and value, aging without action, oldest vehicle), a chart of actions on aging stock and a chart of stock by make. Group admins switch dealership from the toolbar.
* **Vehicles** and **Aging stock:** paged lists with the web app's filters (make, model, days in stock, aging only, current action, sort), pull to refresh and the filtered totals.
* **Vehicle detail:** details, the current action and the action history; **Log action** on an aging vehicle (status and note), sent with an `Idempotency-Key` so a retry never logs it twice.

### Run it on the iOS Simulator

Requires a Mac with Xcode 16 or later. Start the API first (`docker compose up --build`); the app talks to the load balancer at `http://localhost:8088`.

```bash
open ios/SmartInventory.xcodeproj
```

In Xcode pick the **SmartInventory** scheme and an iPhone simulator, then press Run (⌘R). Sign in with one of the demo users, for example **Group admin**.

From the command line instead:

```bash
cd ios
xcodebuild -project SmartInventory.xcodeproj -scheme SmartInventory \
  -destination 'platform=iOS Simulator,name=iPhone 17' -derivedDataPath build build
xcrun simctl boot 'iPhone 17' 2>/dev/null; open -a Simulator
xcrun simctl install booted build/Build/Products/Debug-iphonesimulator/SmartInventory.app
xcrun simctl launch booted com.example.smartinventory.app
```

Use any simulator name that `xcrun simctl list devices available` shows. Unit tests (JSON decoding, error messages, filter query strings):

```bash
cd ios && xcodebuild test -project SmartInventory.xcodeproj -scheme SmartInventory \
  -destination 'platform=iOS Simulator,name=iPhone 17'
```

**Another API address.** The sign-in screen has a **Server** field (default `http://localhost:8088`). The simulator shares the Mac's network, so `localhost` works there. On a real iPhone, enter the Mac's local address, for example `http://192.168.1.20:8088`, and run it from Xcode with your own signing team. Plain HTTP is allowed only for local addresses (`NSAllowsLocalNetworking`); any other server needs HTTPS.

The Xcode project is generated from [ios/project.yml](ios/project.yml) with [XcodeGen](https://github.com/yonaskolb/XcodeGen). After adding or removing files, run `cd ios && xcodegen generate`.

## Tests

```bash
cd backend && php artisan test          # 70 PHPUnit tests (unit + HTTP feature tests)
cd backend && vendor/bin/pint --test     # code style
cd frontend && npm test                  # 34 Vitest tests (API client, formatting, components)
cd frontend && npm run build             # production build
cd ios && xcodebuild test -project SmartInventory.xcodeproj -scheme SmartInventory \
  -destination 'platform=iOS Simulator,name=iPhone 17'   # 6 iOS unit tests
```

The PHPUnit suite uses in-memory SQLite by default. It also passes against PostgreSQL, for example against the Docker database:

```bash
docker compose exec db-primary psql -U smart_inventory -c 'create database si_test'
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
| `backend/tests/Feature/DmsImportTest.php` | Stock import from the DMS: create by VIN, second run changes nothing, price changes and sales applied, vehicles missing from the feed untouched, VIN of another dealership not moved, bad records skipped, DMS outage fails the run |
| `backend/tests/Feature/ObservabilityTest.php` | `/metrics` format, counters by route template, aging gauges, login and action counters, one trace span per request with SQL child spans, continuing the caller's trace, read/write split settings |
| `frontend/tests/*.spec.js` | Token storage and 401 handling in the API client, idempotency key header, filters sent to the summary, money and label formatting, the login form, filters (incl. the Apply loading state) and vehicle table, the dashboard's dealership picker (hidden for a single dealership) and tiles that follow the applied filters |

Every test case, with its expected result and a screen recording, is in [docs/TEST_CASES.md](docs/TEST_CASES.md): the automated suites, 15 API cases run with cURL, 8 end-to-end UI cases driven in Chrome, and a check of every node of the Docker stack.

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
| GET | `/dealerships/{id}/summary` | Totals, aging count and value, aging vehicles with no action yet, counts by action. Takes the same filters as `/vehicles`, so the tiles match the filtered list |
| GET | `/dealerships/{id}/facets` | Makes and models in stock, for the filter dropdowns |
| GET | `/dealerships/{id}/vehicles/{vehicle_id}` | One vehicle with its current action |
| GET | `/dealerships/{id}/vehicles/{vehicle_id}/actions` | Action history, newest first |
| POST | `/dealerships/{id}/vehicles/{vehicle_id}/actions` | Log an action: `{"status": "PRICE_REDUCTION_PLANNED", "note": "..."}`. Who logged it comes from the token. Optional `Idempotency-Key` header: a retry with the same key returns the original action (200, `Idempotent-Replayed: true`) instead of a duplicate |
| GET | `/health/live`, `/health/ready` | Liveness, and readiness (checks the database) |

Action statuses: `UNDER_REVIEW`, `PRICE_REDUCTION_PLANNED`, `PROMOTION_PLANNED`, `TRANSFER_TO_BRANCH`, `SEND_TO_AUCTION`, `WHOLESALE`, `NO_ACTION_REQUIRED`.

Every vehicle in a response includes `days_in_stock`, `is_aging` and `current_action`.

## Project layout

```
docker-compose.yml              The whole system: web, lb, api x2, db-primary, db-replica, redis,
                                migrate, scheduler, dms, prometheus, grafana, jaeger
backend/                        Laravel API
  app/Domain/Aging.php            Pure aging rules (days in stock, is aging, date cut-offs)
  app/Services/InventoryService   Business rules: filters, summary, logging actions, dealership access
  app/Services/AuthService        Login, lockout, token issue
  app/Services/DmsImporter        Stock import from the DMS, upsert by VIN
  app/Console/Commands/           inventory:import-dms
  app/Http/Controllers/Api/       Thin HTTP layer
  app/Http/Requests/              Input validation (the request contract)
  app/Http/Resources/             JSON shapes (the response contract)
  app/Http/Middleware/RequestContext.php  Request ids, access log, metrics, trace span
  app/Support/Metrics.php         Prometheus counters and histograms (Redis-backed in Docker)
  app/Support/Tracing.php         OpenTelemetry spans for requests and SQL queries
  app/Models/, app/Enums/         Eloquent models and enums
  bootstrap/app.php               Routing, middleware, problem+json error rendering
  config/inventory.php            Aging threshold, paging, lockout, metrics, tracing, DMS settings
  config/database.php             Read/write split: reads on DB_READ_HOST, writes on DB_HOST
  database/migrations/            Schema
  database/seeders/               Deterministic demo data
  routes/api.php, routes/health.php (health and /metrics), routes/console.php (schedule)
  tests/                          PHPUnit
  Dockerfile, docker/60-smart-inventory.sh   Image and start-up hook (migrate only in the migrate job)
frontend/                       Vue app
  src/api.js                      API client: token, errors, idempotency keys
  src/components/                 LoginView, DashboardView, SummaryTiles, FiltersBar, VehicleTable, ActionDialog
  tests/                          Vitest
  Dockerfile, nginx.conf          Build, then serve with nginx and pass the API to the load balancer
ios/                            Native iOS app (SwiftUI)
  project.yml                     XcodeGen spec; SmartInventory.xcodeproj is generated from it
  SmartInventory/Networking/      API client (bearer token, problem+json errors) and session (Keychain)
  SmartInventory/Models/          API types, filters, formatting
  SmartInventory/Views/           Sign-in, overview, vehicle lists, filters, vehicle detail, log action, account
  SmartInventoryTests/            XCTest unit tests
dms-mock/index.php              Mock dealer management system (stock feed)
docker/
  lb/nginx.conf                   Load balancer
  postgres/                       Primary set-up (replication role, synchronous commit) and replica start-up
  prometheus/, grafana/           Scrape config, data sources and the dashboard
scripts/
  check-stack.sh                  Checks every node of the running stack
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

1. Analyze the coding challenge requirements
2. Design project infrastructure
3. Implement docker stack and all service nodes
4. Write test cases, screen recording
5. Make a new IOS application connecting to the api nodes via loadbalancer

### Strategy

The stack was built with an AI coding agent (Claude, in Claude Code), directed the way I would direct a colleague: agree the behaviour first, then build in small layers and verify each one.

1. **Behaviour first.** The business rules (aging boundary, who may see which dealership, which vehicles can take an action, retry safety) were written down before any code, then expressed as tests named after the behaviour.
2. **Layered build.** Pure aging rules, then schema and models, then the service, then the HTTP layer and error format, then login, then the Vue app, then Docker.
3. **Use the framework, not around it.** Sanctum for tokens, FormRequests for validation, API Resources for response shapes, `ofMany` for "current action": less custom code to review.

### Verification

* **Ran everything and read the output.** Every endpoint was called by hand against a running server, and the answers were read, not just the status codes. This found two problems the first version had: an unauthenticated call returned 500 (Laravel tried to redirect to a login page that an API does not have) and the health check failed once the web middleware was removed. Both were fixed and are now covered by tests.
* **Mutation checks on the tests.** To prove the tests guard the rules, rules were broken on purpose and the suite run again: changing the aging rule from "more than" to "at least" failed 4 tests; not saving the failed-login counter failed the lockout test; skipping the dealership access check failed the access test; inverting the "no action yet" filter failed its test. Each was reverted.
* **Both databases.** The PHPUnit suite passes on SQLite and on PostgreSQL.
* **Docker from empty.** The full stack (12 containers) was started from empty volumes and every node checked with `scripts/check-stack.sh`: requests spread over both API replicas, the replica streams synchronously and already holds a row written a moment before through the API, traces show reads on the replica and writes on the primary, the scheduler imports DMS stock, Prometheus and Grafana show the aging gauges. Two problems were found this way and fixed: the image's web server tried to listen on IPv6, which some Docker hosts lack; and on a developer machine the old API port 8081 was already taken by another project's dev server, so the stack failed to start. The API is now only reached through the load balancer, and every host port can be changed.
* **Real browser.** The Vue app was driven in headless Chrome: wrong password, sign-in as a manager who sees only one dealership, filters, aging stock, logging an action and checking it survives a reload, logout. Each journey asserts its result and is recorded in `docs/videos/ui`.

### Owning the result

* Decisions I can explain: age computed from the stock date rather than stored; append-only action history; 404 rather than 403 for another dealership's data; idempotency keys so a double click or retry cannot log an action twice.
* Left out on purpose: user administration and password reset (see the assumptions in the design document). Stock import from a dealer management system is built against a mock DMS; a real DMS integration would replace the mock.
