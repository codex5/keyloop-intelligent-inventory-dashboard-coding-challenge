# Smart Inventory (Laravel + Vue): System Design Document

Keyloop technical assessment, Scenario B: the Intelligent Inventory Dashboard.

**Problem.** Dealership managers cannot easily see what is in stock or which vehicles have been sitting too long, and capital is tied up in slow-moving stock.

**Solution.** A web dashboard backed by a REST API. Managers sign in, see their dealership's stock with filters, get aging vehicles (more than 90 days in stock) flagged automatically, and log a status or proposed action for each aging vehicle. Every action is kept as history.

Contents: 1 Requirements · 2 Architecture · 3 Components · 4 Data flow · 5 Technology choices · 6 Non-functional design · 7 Observability · 8 Assumptions · 9 How GenAI was used in the design phase

---

## 1. Requirements and how they are met

| Requirement (from the brief) | How it is met |
|---|---|
| Display the dealership's inventory, filterable by make, model and age | `GET /api/v1/dealerships/{id}/vehicles` with `make`, `model`, `min_age_days`, `max_age_days` (plus aging, action status, sorting and paging); the Vue dashboard's filter bar, with make and model dropdowns filled from `/facets` |
| Automatically identify and highlight aging stock (> 90 days) | Every vehicle carries `days_in_stock` and `is_aging`, computed from the stock date on each request; `/aging-stock` lists only aging vehicles; the dashboard tints aging rows, shows an "Aging" badge and summary tiles (aging count, aging value, aging with no action yet) |
| Log and persist a status or proposed action for aging vehicles | `POST .../vehicles/{vehicle_id}/actions` stores a row in `vehicle_actions` (append-only); the newest row is the vehicle's `current_action`; history at `GET .../actions`; the "Log action" dialog in the dashboard |
| Only authorised users can call the API (added requirement) | Email and password login issues a bearer token; every other endpoint requires it; managers see only their assigned dealerships |

---

## 2. Architecture

### 2.1 Target architecture (production)

```mermaid
flowchart LR
  B[Manager's browser<br/>Vue SPA] -->|static assets| CDN[CDN / static hosting]
  B -->|/api over HTTPS| LB[Load balancer / TLS]
  LB --> API["Laravel API x N replicas<br/>nginx + PHP-FPM, stateless"]
  API -->|writes| PG[(PostgreSQL primary)]
  API -.->|reads| PGR[(Read replica)]
  DMS[Dealer management system] -.->|scheduled import job| API
  API -->|JSON logs, metrics, traces| OBS[Observability platform]
```

The API keeps no session state (tokens live in the database), so any number of API replicas can run behind the load balancer. The SPA is static files and can be served from a CDN.

### 2.2 What is built (Docker Compose)

`docker compose up --build` runs every node of the target architecture on one machine (12 containers plus a one-off migration job):

```mermaid
flowchart LR
  U[Browser] -->|:8080| W["web<br/>nginx + Vue SPA"]
  C[curl / scripts] -->|:8088| LB
  W -->|/api, /health| LB["lb<br/>nginx load balancer"]
  LB --> A1["api replica 1<br/>Laravel 13, nginx + PHP-FPM"]
  LB --> A2["api replica 2<br/>Laravel 13, nginx + PHP-FPM"]
  A1 & A2 -->|writes| P[("db-primary<br/>PostgreSQL 17")]
  A1 & A2 -.->|reads| R[("db-replica<br/>hot standby")]
  P ==>|streaming replication, synchronous| R
  A1 & A2 --> RD[("redis<br/>cache + shared metrics")]
  M["migrate<br/>one-off job"] -->|migrations + seed| P
  S["scheduler<br/>schedule:work"] -->|every minute: inventory:import-dms| DMS["dms<br/>mock dealer system :8090"]
  S -->|upsert by VIN| P
  PR["prometheus :9090"] -->|scrape /metrics| LB
  G["grafana :3300"] --> PR
  G --> J
  A1 & A2 -->|OTLP traces| J["jaeger :16686"]
```

| Target node (2.1) | Container | Host port |
|---|---|---|
| Static hosting / CDN | `web` (nginx serving the built SPA, proxying `/api` and `/health` to `lb`) | 8080 |
| Load balancer | `lb` (nginx, round robin over every `api` container found by Docker DNS, rate limit 20 req/s per IP, `X-Upstream` response header) | 8088 |
| Laravel API x N | `api` with `deploy.replicas: 2`; `docker compose up --scale api=3` adds more. `X-Served-By` shows which replica answered | none (only via `lb`) |
| PostgreSQL primary | `db-primary` | 5433 |
| Read replica | `db-replica` (cloned with `pg_basebackup`, replication slot `replica_1`, hot standby) | none |
| Cache | `redis` (Laravel cache, and the metric counters shared by all replicas) | none |
| Scheduled import job | `scheduler` (same image as the API, runs `php artisan schedule:work`) | none |
| Dealer management system | `dms` (small PHP mock that produces a changing stock feed) | 8090 |
| Observability platform | `prometheus`, `grafana` (dashboard provisioned), `jaeger` (OpenTelemetry traces) | 9090, 3300, 16686 |

Start-up order is driven by health checks: `db-primary` healthy, then `db-replica` and `redis`; then `migrate` runs migrations and seeds demo data once and exits; only after it succeeds do the `api` replicas and the `scheduler` start; `lb` waits for healthy API replicas and `web` waits for `lb`. `scripts/check-stack.sh` checks every node end to end (see the README).

---

## 3. Components

| Component | Role |
|---|---|
| **Vue SPA** (`frontend/src`) | Sign-in screen; dashboard with dealership picker, summary tiles, filter bar, vehicle table and "Log action" dialog with history. `api.js` attaches the bearer token, turns `problem+json` errors into readable messages, sends an `Idempotency-Key` per dialog, and returns to the sign-in screen on 401. |
| **nginx (web)** | Serves the built SPA, falls back to `index.html` for client routes, caches hashed assets, proxies `/api` and `/health` to the API so the browser sees one origin (no CORS). |
| **Routes and controllers** (`routes/api.php`, `app/Http/Controllers/Api`) | Map URLs to service calls. Thin: no business rules. |
| **Form requests** (`app/Http/Requests`) | Validate input: filters, sort values, action status, note length; reject unknown fields such as `created_by`. |
| **API resources** (`app/Http/Resources`) | Define the JSON shapes, including `days_in_stock`, `is_aging` and `current_action`. |
| **InventoryService** (`app/Services`) | The business rules: dealership access (404 when not visible), filtering, summary, facets, logging an action (only for aging, unsold vehicles; idempotent retries). |
| **AuthService** | Login with lockout after repeated failures, token issue with an expiry, constant-time behaviour for unknown emails. |
| **Aging** (`app/Domain/Aging.php`) | Pure functions: days in stock, is aging, and the date cut-offs that turn "age > N days" into an indexable `stocked_on` condition. |
| **Models** (`app/Models`) | Eloquent models; `Vehicle::currentAction()` is a `hasOne ... ofMany` that picks the newest action in one query. |
| **RequestContext middleware** | Request id (taken from `X-Request-ID` or generated), added to every log line and the response, plus one access log line per request. |
| **Error rendering** (`bootstrap/app.php`) | Every API error is `application/problem+json` with `type`, `title`, `status`, `detail` and `request_id`; 401 carries `WWW-Authenticate: Bearer`. |
| **PostgreSQL primary** | System of record; schema owned by Laravel migrations. All writes go here. |
| **PostgreSQL read replica** | Streaming replica used for reads. Laravel's `read` / `write` connection split sends `SELECT` to the replica and everything else to the primary; `sticky` keeps reads after a write in the same request on the primary. Replication is synchronous (`remote_apply`), so a read on the replica always sees a committed write. |
| **Load balancer** (`docker/lb/nginx.conf`) | Spreads requests over the API replicas, re-resolves Docker DNS so scaled replicas join automatically, retries the next replica on a connection error, limits request rate. |
| **migrate job** | Runs `migrate --force` and the seeder once per `docker compose up`, so replicas never race on migrations. |
| **Redis** | Shared cache and the store for metric counters, so `/metrics` gives the same totals whichever replica answers. |
| **DmsImporter + `inventory:import-dms`** (`app/Services/DmsImporter.php`) | Pulls each dealership's stock feed, validates every record, upserts by VIN in a transaction, marks vehicles sold, skips bad records and VINs owned by another dealership, and returns created / updated / sold / unchanged / skipped counts. The scheduler runs it every minute without overlap. |
| **Mock DMS** (`dms-mock/index.php`) | Stands in for the dealer management system: a deterministic feed where a few vehicles arrive every couple of minutes and some are later sold. |
| **Metrics** (`app/Support/Metrics.php`) | Counters and histograms in Prometheus text format, served at `/metrics` with live business gauges. |
| **Tracing** (`app/Support/Tracing.php`) | OpenTelemetry SDK: one server span per request (continuing an incoming `traceparent`) and a child span per SQL query tagged with the database host (primary or replica), exported over OTLP to Jaeger. |
| **Seeder** | Deterministic demo data (fixed random seed) so the demo looks the same every time. |

### 3.1 Data model

```mermaid
erDiagram
  DEALERSHIPS ||--o{ VEHICLES : stocks
  VEHICLES ||--o{ VEHICLE_ACTIONS : "has history"
  USERS }o--o{ DEALERSHIPS : "manages (dealership_user)"
  USERS ||--o{ PERSONAL_ACCESS_TOKENS : "signed in with"
  DEALERSHIPS { bigint id PK
    string name }
  VEHICLES { bigint id PK
    bigint dealership_id FK
    string vin UK
    string make
    string model
    int year
    int list_price
    date stocked_on
    string status "AVAILABLE | RESERVED | SOLD" }
  VEHICLE_ACTIONS { bigint id PK
    bigint vehicle_id FK
    string status
    text note
    string created_by
    timestamptz created_at
    int days_in_stock_at_action
    string idempotency_key "unique per vehicle" }
  USERS { bigint id PK
    string email UK
    string password "bcrypt"
    string role "MANAGER | GROUP_ADMIN"
    int failed_login_count
    timestamptz locked_until }
  PERSONAL_ACCESS_TOKENS { bigint id PK
    string token "SHA-256 of the token"
    timestamp expires_at }
```

Design points:

* **Age is not stored.** It is computed from `stocked_on` and today's date, so it can never be stale and needs no nightly job. Age filters are turned into date ranges (`stocked_on <= today - 91 days`) so the `(dealership_id, stocked_on)` index is used.
* **Actions are append-only.** Logging an action inserts a row; nothing is updated. This gives a full audit trail and avoids lost updates when two managers act on the same vehicle. `days_in_stock_at_action` records how old the vehicle was at the time.
* **Indexes follow the queries.** Every list query is scoped by dealership: `(dealership_id, stocked_on)` for age filters and the default oldest-first sort, `(dealership_id, make, model)` for make and model filters, `(vehicle_id, id)` for "newest action per vehicle".
* **Retry safety in the database.** The unique constraint on `(vehicle_id, idempotency_key)` makes a duplicate impossible even if two identical requests race.

---

## 4. Data flow

### 4.1 Signing in and out

```mermaid
sequenceDiagram
  participant B as Browser (Vue)
  participant A as Laravel API
  participant D as PostgreSQL
  B->>A: POST /api/v1/auth/login {email, password}
  A->>D: find user by email
  alt locked, or wrong password
    A->>D: count the failure (lock after 5)
    A-->>B: 401 (or 423 while locked), problem+json
  else correct
    A->>D: reset failures, store SHA-256 of new token with expiry
    A-->>B: 200 {access_token, expires_at, user}
  end
  Note over B: token kept in sessionStorage,<br/>sent as Authorization: Bearer
  B->>A: POST /api/v1/auth/logout
  A->>D: delete this token only
  A-->>B: 204
```

### 4.2 Viewing the dashboard

```mermaid
sequenceDiagram
  participant B as Browser (Vue)
  participant A as Laravel API
  participant D as PostgreSQL
  B->>A: GET /dealerships
  A->>D: dealerships visible to this user
  B->>A: GET /dealerships/1/facets, /summary, /vehicles?sort=age_desc&page_size=15
  A->>A: check the user may see dealership 1 (else 404)
  A->>D: filtered, indexed, paginated query + newest action per vehicle
  A-->>B: items with days_in_stock, is_aging, current_action, totals
  Note over B: aging rows highlighted,<br/>"Log action" shown only for aging stock
```

### 4.3 Logging an action

```mermaid
sequenceDiagram
  participant B as Browser (Vue)
  participant A as Laravel API
  participant D as PostgreSQL
  B->>A: POST /dealerships/1/vehicles/37/actions<br/>Idempotency-Key: k {status, note}
  A->>A: validate input, check dealership access
  A->>D: action with key k for vehicle 37?
  alt already logged with this key
    A-->>B: 200 original action, Idempotent-Replayed: true
  else new
    A->>A: vehicle unsold and aging? (else 409)
    A->>D: INSERT vehicle_actions (created_by from the token)
    A-->>B: 201 new action
  end
  B->>A: reload summary and list
```

### 4.4 Stock ingestion from the dealer system

```mermaid
sequenceDiagram
  participant S as scheduler
  participant D as DMS (mock)
  participant P as db-primary
  participant R as db-replica
  S->>D: GET /dealers/{id}/stock (each dealership)
  D-->>S: stock records
  S->>S: validate each record, skip invalid ones
  S->>P: transaction, lock rows by VIN, insert or update, mark sold
  P-->>R: stream changes (synchronous)
  S->>S: log counts and update dms_import metrics
```

The import is idempotent: running it twice with the same feed changes nothing the second time ("unchanged"). A failure for one dealership is logged and counted, and the next run tries again. Run it by hand with `docker compose exec scheduler php artisan inventory:import-dms`.

---

## 5. Technology choices

| Choice | Why |
|---|---|
| **Laravel 13 (PHP 8.3)** | Mature, batteries-included framework: routing, validation, migrations, ORM, auth tokens and testing tools come built in, so the code is mostly business rules. Widely known, which helps maintenance. |
| **Laravel Sanctum** | Simple opaque bearer tokens stored hashed in the database, with expiry and per-token revocation. Fits an SPA plus scripts without the weight of OAuth. |
| **PostgreSQL 17** | Reliable relational store; the data is relational (dealerships, vehicles, actions, users) and needs constraints and indexes. SQLite is used for fast local development and tests. |
| **Vue 3 + Vite** | Small, readable single-file components; Vite gives a fast dev server with an API proxy and an optimised build. No UI framework, to keep the bundle small. |
| **nginx** | Serves the SPA and proxies the API from one origin, so no CORS configuration is needed. |
| **serversideup/php image** | Production-ready nginx + PHP-FPM image with the PostgreSQL driver, health-check friendly and running as a non-root user. |
| **PHPUnit, Vitest, Pint** | Standard test runners for each side; Pint enforces Laravel code style. |
| **nginx load balancer** | Same software as the web tier, so one tool to learn. Round robin is enough for a stateless API; Docker DNS re-resolution means scaling needs no config change. In the cloud this becomes the managed load balancer. |
| **PostgreSQL streaming replication** | Built into PostgreSQL, no extra software. Synchronous mode was chosen so dashboards never show stale data right after a manager logs an action; see section 6 for the cost. |
| **Redis** | Standard shared cache for Laravel, and a simple shared store for metric counters across replicas (PHP-FPM keeps no memory between requests). |
| **Prometheus + Grafana** | De facto open-source metrics stack; Grafana reads both metrics and traces, and the dashboard is provisioned from a file so it is versioned with the code. |
| **OpenTelemetry + Jaeger** | OpenTelemetry is vendor neutral: the same OTLP exporter can point at Jaeger locally and at any vendor in production by changing one URL. |
| **Docker Compose** | One command to run the whole system, every node included, with seeded data. |
---

## 6. Non-functional design

* **Scalability.** The API is stateless; tokens are in the database and counters in Redis, so replicas can be added freely (`--scale api=N`) and the load balancer picks them up. Reads go to the replica, which takes most of the load off the primary. Every query is scoped to one dealership and paginated (25 by default, 100 at most), so response size does not grow with the group.
* **Performance.** Age filters use date ranges on an indexed column rather than computing age per row. The current action per vehicle is fetched with one grouped query, not one per row. Summary figures are computed in SQL with conditional sums. OPcache is on in the Docker image, and configuration and routes are cached at start-up.
* **Reliability.** Liveness (`/health/live`) and readiness (`/health/ready`, which checks the database) endpoints drive container health checks and start-up order. The load balancer only sends traffic to running replicas and retries another replica on a connection error. Logging an action is idempotent with an `Idempotency-Key`, so retries and double clicks are safe, and a database constraint backs this up under concurrency. Migrations run in one job before any replica starts, and the seed never runs twice. The DMS import is idempotent and retried every minute. **Trade-off:** synchronous replication means every write waits for the replica, and if the replica is down, writes stop until it is back or `synchronous_standby_names` is cleared. For a single local replica that is acceptable; production would run two replicas with `ANY 1 (...)` so one can fail.
* **Security.** Passwords hashed with bcrypt; tokens stored only as SHA-256 hashes and expire after 8 hours; lockout after 5 wrong passwords for 15 minutes; the same response for an unknown email and a wrong password; managers can only see their dealerships, and another dealership's data answers 404 so its existence is not revealed; who logged an action always comes from the token, never from the request body.
* **Maintainability.** Thin controllers, rules in one service, pure aging functions, validation and response shapes declared in one place each, consistent error format, Pint style checks, and tests named after business behaviour.

---

## 7. Observability

| Signal | Built | Production plan |
|---|---|---|
| **Logs** | JSON to stderr (Monolog JSON formatter) in Docker. Every line carries the `request_id`. One access log per request with method, route, status, duration and user id. Errors return the same `request_id` to the client, so a user's report can be matched to the log line. | Ship container logs to the log platform; alert on 5xx rate. |
| **Metrics** | `GET /metrics` (Prometheus format) with request rate, errors and latency histograms per route template (RED), logins by result, actions logged by status, DMS import runs and vehicles imported, plus live gauges per dealership: vehicles in stock, aging vehicles, aging vehicles with no action. Counters live in Redis so all replicas add up. Prometheus scrapes it through the load balancer every 10 seconds; Grafana shows the "Smart Inventory" dashboard at http://localhost:3300. | Same metrics into the cloud provider's Prometheus; alerts on 5xx rate, p95 latency and on aging-without-action per dealership. |
| **Tracing** | OpenTelemetry SDK in the API: a server span per request named after the route, child spans for every SQL query showing whether it went to `db-primary` or `db-replica`, an incoming W3C `traceparent` is continued, and the trace id is written to the logs. Exported over OTLP to Jaeger (http://localhost:16686, service `smart-inventory-api`). | Point `OTEL_EXPORTER_OTLP_ENDPOINT` at the vendor's collector; add outgoing HTTP spans for the DMS import. |

---

## 8. Assumptions

1. **Aging** means strictly more than 90 days in stock (91 days is aging, 90 is not). The threshold is configurable.
2. **Days in stock** are whole calendar days in UTC from `stocked_on` to today. A future stock date counts as 0.
3. **Sold vehicles** are hidden from inventory and the summary unless `include_sold=true` is asked for.
4. **Actions** can only be logged for vehicles that are aging and not sold. Reserved vehicles can take actions.
5. **Action history** is append-only; the newest action is the vehicle's current status. Actions are never edited or deleted.
6. **Action statuses** are a fixed list (under review, price reduction planned, promotion planned, transfer to branch, send to auction, wholesale, no action required) plus an optional free-text note of up to 2,000 characters.
7. **Who logged an action** is the signed-in user's email, taken from the token.
8. **Users** sign in with email and password. A manager is assigned to one or more dealerships; a group admin sees all. User administration and password reset are out of scope.
9. **Prices** are whole pounds; the dashboard formats them as GBP.
10. **Stock data** comes from the dealer management system as a per-dealership feed keyed by VIN. The mock DMS stands in for it; the seeder provides the starting stock. A VIN already held by another dealership is skipped, not moved.

---

## 9. How GenAI was used in the design phase

> Fill in with your own account before submitting. Below is what happened during this build, as a starting point.

* **Rules before code.** An AI agent (Claude, via Claude Code) turned the brief into a list of business rules and open questions (the aging boundary, sold vehicles, who can log actions, what happens on a retry). The answers became section 8 and the names of the tests.
* **Design options weighed.** For actions, a mutable status column on the vehicle versus an append-only history: history won for auditability and to avoid lost updates. For age, a stored column versus computing on read: computing won because it never goes stale, and date-range filters keep it indexable.
* **Framework features over custom code.** The agent was asked to prefer Laravel's own tools (Sanctum, FormRequests, API Resources, `ofMany`) so that less custom code needed review.
* **Review.** This document and its diagrams were drafted from the agreed design and checked against the code: every endpoint, index and rule named here exists in the repository and is covered by a test.
