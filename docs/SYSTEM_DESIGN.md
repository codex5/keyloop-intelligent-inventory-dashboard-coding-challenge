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

### 2.2 What is built for this challenge

```mermaid
flowchart LR
  U[Browser] -->|:8080| W["web: nginx<br/>Vue SPA (built by Vite)"]
  W -->|/api, /health proxied| A["api: Laravel 13<br/>nginx + PHP-FPM :8080"]
  A --> D[("db: PostgreSQL 17<br/>volume: db-data")]
  C[curl / scripts] -->|:8081| A
```

`docker compose up --build` starts all three. On start the API container runs the migrations, loads demo data if the database is empty, and caches configuration and routes. Health checks gate start-up order: the API waits for a healthy database, the web container waits for a healthy API.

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
| **PostgreSQL** | System of record; schema owned by Laravel migrations. |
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

### 4.4 Stock ingestion (production, not built)

In production, stock would come from the dealer management system: a scheduled Laravel job (or a queue consumer for change events) would upsert vehicles by VIN and mark vehicles sold. The demo uses the seeder instead.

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
| **Docker Compose** | One command to run the whole system with seeded data. |

---

## 6. Non-functional design

* **Scalability.** The API is stateless; tokens are in the database, so replicas can be added freely. Every query is scoped to one dealership and paginated (25 by default, 100 at most), so response size does not grow with the group. Reads can move to a replica.
* **Performance.** Age filters use date ranges on an indexed column rather than computing age per row. The current action per vehicle is fetched with one grouped query, not one per row. Summary figures are computed in SQL with conditional sums. OPcache is on in the Docker image, and configuration and routes are cached at start-up.
* **Reliability.** Liveness (`/health/live`) and readiness (`/health/ready`, which checks the database) endpoints drive container health checks and start-up order. Logging an action is idempotent with an `Idempotency-Key`, so retries and double clicks are safe, and a database constraint backs this up under concurrency. Migrations run automatically and the seed never runs twice.
* **Security.** Passwords hashed with bcrypt; tokens stored only as SHA-256 hashes and expire after 8 hours; lockout after 5 wrong passwords for 15 minutes; the same response for an unknown email and a wrong password; managers can only see their dealerships, and another dealership's data answers 404 so its existence is not revealed; who logged an action always comes from the token, never from the request body.
* **Maintainability.** Thin controllers, rules in one service, pure aging functions, validation and response shapes declared in one place each, consistent error format, Pint style checks, and tests named after business behaviour.

---

## 7. Observability

| Signal | Built | Production plan |
|---|---|---|
| **Logs** | JSON to stderr (Monolog JSON formatter) in Docker. Every line carries the `request_id`. One access log per request with method, route, status, duration and user id. Errors return the same `request_id` to the client, so a user's report can be matched to the log line. | Ship container logs to the log platform; alert on 5xx rate. |
| **Metrics** | Health endpoints and container health checks. | Request rate, error rate and latency per route (RED), DB query time, and business gauges such as aging vehicles without an action per dealership, exported to Prometheus or the cloud provider's metrics. |
| **Tracing** | `X-Request-ID` is accepted from callers and propagated in responses and logs, which gives correlation across nginx and the API today. | OpenTelemetry PHP auto-instrumentation for Laravel, PDO and outgoing HTTP, exported over OTLP to Jaeger or a vendor; the request id becomes a span attribute. |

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
10. **Stock data** would come from a dealer management system in production; the demo uses seeded data.

---

## 9. How GenAI was used in the design phase

> Fill in with your own account before submitting. Below is what happened during this build, as a starting point.

* **Rules before code.** An AI agent (Claude, via Claude Code) turned the brief into a list of business rules and open questions (the aging boundary, sold vehicles, who can log actions, what happens on a retry). The answers became section 8 and the names of the tests.
* **Design options weighed.** For actions, a mutable status column on the vehicle versus an append-only history: history won for auditability and to avoid lost updates. For age, a stored column versus computing on read: computing won because it never goes stale, and date-range filters keep it indexable.
* **Framework features over custom code.** The agent was asked to prefer Laravel's own tools (Sanctum, FormRequests, API Resources, `ofMany`) so that less custom code needed review.
* **Review.** This document and its diagrams were drafted from the agreed design and checked against the code: every endpoint, index and rule named here exists in the repository and is covered by a test.
