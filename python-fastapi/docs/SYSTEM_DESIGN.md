# Smart Inventory: System Design Document

**Scenario B: The Intelligent Inventory Dashboard** (Keyloop domain: Supply)

A service that gives dealership managers a live view of their vehicle stock, flags vehicles that have been in stock for more than 90 days ("aging stock"), and lets managers record what they plan to do about each one.

| | |
|---|---|
| Layer implemented | **Backend** (REST API and persistent database) |
| Layer stubbed | Frontend: a single static HTML page served by the API (`/`), plus cURL examples and an OpenAPI contract |
| Security | Every API call needs a bearer token from `POST /api/v1/auth/login`; managers only see their own dealerships |
| Stack | Python 3.11+, FastAPI, SQLAlchemy 2, Alembic, PostgreSQL (SQLite for zero-setup runs), Prometheus, OpenTelemetry, Docker Compose, GitHub Actions |
| Diagrams as images | [`docs/diagrams/`](diagrams/) (PNG and SVG of every diagram below) |

---

## 1. Requirements and how they are met

| # | Requirement | How it is met |
|---|---|---|
| 1 | **Inventory visualisation**: filterable list of all vehicles in a dealership's inventory (make, model, age) | `GET /api/v1/dealerships/{id}/vehicles` with `make`, `model`, `min_age_days`, `max_age_days`, `aging`, `action_status`, `vehicle_status`, sorting and pagination. `GET /facets` feeds filter dropdowns. |
| 2 | **Aging stock identification**: automatically identify and prominently display vehicles in stock > 90 days | Every vehicle response carries computed `days_in_stock` and `is_aging`. `GET /aging-stock` returns aging stock oldest first. `GET /summary` returns aging counts and value for headline tiles. The threshold is configuration (`SI_AGING_THRESHOLD_DAYS`). |
| 3 | **Actionable insights**: log and persist a status / proposed action for each aging vehicle | `POST /vehicles/{id}/actions` appends to an action log; the newest entry is the vehicle's `current_action`. `GET /vehicles/{id}/actions` returns full history. Managers can filter by current action, including `NONE` ("aging, nobody has acted yet"). |

---

**Beyond the brief: authentication.** Dealership stock and pricing are commercially sensitive, so the API requires a login: `POST /api/v1/auth/login` returns a bearer token, `POST /api/v1/auth/logout` revokes it, and `GET /api/v1/auth/me` says who is signed in. A manager only sees the dealerships assigned to them; a group admin sees all. Actions record the signed-in user, not a name typed by the client. See sections 3, 4.1 and 6.

---

## 2. Architecture

### 2.1 Target architecture (production)

```mermaid
flowchart LR
    subgraph Client
        UI["Dashboard SPA<br/>(React, stubbed here)"]
    end

    subgraph Edge
        GW["API Gateway / Ingress<br/>TLS, authN (OIDC), rate limit"]
    end

    subgraph "Smart Inventory Service (stateless, N replicas)"
        API["REST API layer<br/>FastAPI routes + validation"]
        SVC["Domain services<br/>aging rules, action rules"]
        REPO["Repository<br/>SQLAlchemy, dealership-scoped queries"]
        OBS["Observability<br/>JSON logs, metrics, traces"]
    end

    DB[("PostgreSQL<br/>primary + read replica")]
    DMS["Dealer Management System<br/>(stock source of truth)"]
    BUS[["Event bus<br/>(Kafka / SNS+SQS)"]]
    MON["Prometheus / Grafana<br/>Loki, Tempo / OTel collector"]

    UI -->|HTTPS JSON| GW --> API --> SVC --> REPO --> DB
    DMS -->|"VehicleStocked / VehicleSold events"| BUS -->|ingest consumer| REPO
    SVC -.->|"AgingActionLogged (future)"| BUS
    OBS -.-> MON
```

### 2.2 What is built for this challenge

```mermaid
flowchart LR
    H["Demo harness<br/>static index.html at /"] --> R
    C["cURL script / Swagger UI at /docs"] --> R
    T["pytest suite<br/>(TestClient)"] --> R
    subgraph A["FastAPI app (app/)"]
        R["api/routes.py"] --> S["services.py"] --> P["repository.py"]
        S --> D["domain/aging.py<br/>(pure functions)"]
        M["observability.py + tracing.py<br/>JSON logs, /metrics, OTel spans"]
    end
    P --> DB[("PostgreSQL (Docker)<br/>or SQLite file")]
    M -.->|OTLP| J["Jaeger"]
    PR["Prometheus"] -.->|scrape /metrics| M
```

The code follows the same layering as the target. `docker compose up` already runs it against PostgreSQL with Alembic migrations, so moving to production is mainly putting the service behind the gateway. No layer has to be rewritten.

### 2.3 Local Docker stack

```mermaid
flowchart LR
    Dev["Developer browser<br/>localhost:8000"] --> API
    subgraph compose["docker compose"]
        API["api container<br/>entrypoint: alembic upgrade head<br/>then seed demo data (if empty)<br/>then uvicorn"] --> PG[("db container<br/>postgres:17<br/>volume db-data")]
    end
```

The API waits for the database health check, applies migrations, loads demo data only when the database is empty (so restarts keep your changes), then starts. Demo data is deliberately **not** an Alembic migration: migrations must be safe to run in production, and demo rows must never reach a real database. Seeding is a separate, opt-in step (`SI_SEED_DEMO_DATA=true`).

---

## 3. Components

| Component | Role |
|---|---|
| **Dashboard client** (stubbed) | Shows headline tiles, the filterable table with aging rows highlighted, and a dialog to log an action and view history. For the challenge it is one static HTML file that calls the real API, so the full journey can be demoed. |
| **API gateway** (production) | TLS termination and rate limiting (especially on `/auth/login`). If the business already has single sign-on, the gateway can do OIDC and pass the identity through; the service's own login would then be replaced by validating that identity, and dealership access stays as built. |
| **API layer** (`app/api/`) | HTTP concerns only: routing, query/body validation (Pydantic), status codes, OpenAPI generation. Errors are returned as RFC 9457 `application/problem+json` with the request id. |
| **Domain services** (`app/services.py`) | Business rules: what counts as aging, that actions may only be logged for aging, unsold vehicles, mapping to response models, emitting business metrics and logs. |
| **Aging rules** (`app/domain/aging.py`) | Pure functions (`days_in_stock`, `is_aging`, cut-off dates). No I/O, so the core definition is unit tested in isolation. |
| **Repository** (`app/repository.py`) | All SQL. Every query is scoped by `dealership_id`. Age filters are converted to `stocked_on` date ranges so they hit an index instead of computing age per row. |
| **Authentication** (`app/auth.py`, `app/security.py`) | Login with email and password, lockout after repeated failures, opaque bearer tokens stored only as hashes, logout by revoking the session, and the signed-in user's dealership access. Every inventory route depends on it, so no route can forget the check. |
| **Database** | `dealerships`, `vehicles`, `vehicle_actions` (append-only), `users`, `user_dealerships`, `auth_sessions`. SQLite locally, PostgreSQL in Docker and production. |
| **Observability** (`app/observability.py`) | Request-id middleware, structured JSON logs, Prometheus metrics, health probes. |
| **Stock ingestion** (production, not built) | Consumes stock events from the DMS so this service's copy stays current. |

### 3.1 Data model

```mermaid
erDiagram
    DEALERSHIP ||--o{ VEHICLE : stocks
    VEHICLE ||--o{ VEHICLE_ACTION : "has history of"
    USER ||--o{ USER_DEALERSHIP : "may see"
    DEALERSHIP ||--o{ USER_DEALERSHIP : "visible to"
    USER ||--o{ AUTH_SESSION : "logs in as"
    DEALERSHIP { int id PK
                 string name }
    VEHICLE { int id PK
              int dealership_id FK
              string vin UK
              string make
              string model
              int year
              string trim
              string colour
              int mileage
              int list_price
              date stocked_on
              enum status "AVAILABLE | RESERVED | SOLD" }
    VEHICLE_ACTION { int id PK
                     int vehicle_id FK
                     enum status
                     text note
                     string created_by
                     timestamptz created_at
                     int days_in_stock_at_action
                     string idempotency_key }
    USER { int id PK
           string email UK
           string display_name
           string password_hash "scrypt"
           enum role "MANAGER | GROUP_ADMIN"
           bool is_active
           int failed_login_count
           timestamptz locked_until }
    USER_DEALERSHIP { int user_id PK
                      int dealership_id PK }
    AUTH_SESSION { int id PK
                   int user_id FK
                   string token_hash UK "SHA-256"
                   timestamptz created_at
                   timestamptz expires_at
                   timestamptz revoked_at }
```

Design choices:

* **Age is computed, not stored.** Storing `days_in_stock` would go stale every midnight and need a batch job. Computing it from `stocked_on` and "today" is always correct and cheap.
* **Actions are an append-only log**; the newest row is the current status. This gives an audit trail ("who decided to send this to auction, and when?") at no extra cost, and avoids lost updates when two managers act at once: both entries are kept.
* **`days_in_stock_at_action`** is snapshotted so the business can later analyse how quickly aging stock is acted on.
* **Sessions are rows, not JWTs.** Logout must really end access. Revoking a stored session is one update; a signed JWT stays valid until it expires. The cost is one indexed lookup per request (measured: no visible change in throughput).
* Indexes: `(dealership_id, stocked_on)` covers the default sort and every age/aging filter; `(dealership_id, make, model)` covers make/model filters; `(vehicle_id, id)` on actions makes "latest action per vehicle" an index lookup.

---

## 4. Data flow

### 4.1 Signing in, calling the API, signing out

```mermaid
sequenceDiagram
    participant U as Manager (browser)
    participant API as Smart Inventory API
    participant DB as Database
    U->>API: POST /auth/login {email, password}
    API->>DB: find user by email (lower-cased)
    Note over API: unknown email: hash anyway, same 401 (no account probing)<br/>locked: 423. Wrong password: count++, lock after 5, 401
    API->>DB: INSERT auth_sessions (sha256(token), expires_at = now + 8h)
    API-->>U: 200 {access_token, expires_at, user, dealership_ids}
    U->>API: GET /dealerships/1/vehicles<br/>Authorization: Bearer token
    API->>DB: session by sha256(token): not revoked, not expired
    Note over API: dealership 1 not in the user's list → 404 (same as not existing)
    API-->>U: 200 vehicles
    U->>API: POST /auth/logout (Bearer token)
    API->>DB: UPDATE auth_sessions SET revoked_at = now
    API-->>U: 204. The token now gets 401 everywhere
```

### 4.2 Viewing the dashboard

```mermaid
sequenceDiagram
    participant U as Manager (browser)
    participant API as Smart Inventory API
    participant DB as Database
    U->>API: GET /dealerships/1/summary
    API->>DB: COUNT / SUM with CASE stocked_on < cutoff
    API-->>U: totals, aging count and value, aging with no action
    U->>API: GET /dealerships/1/vehicles?make=Ford&aging=true&page=1
    Note over API: today = clock.today()<br/>cutoff = today - 90 days
    API->>DB: SELECT vehicles LEFT JOIN latest action<br/>WHERE dealership_id=1 AND make='ford' AND stocked_on < cutoff<br/>ORDER BY stocked_on LIMIT 25
    DB-->>API: rows + total
    API-->>U: items with days_in_stock, is_aging, current_action
```

### 4.3 Logging an action

```mermaid
sequenceDiagram
    participant U as Manager
    participant API as API layer
    participant S as InventoryService
    participant DB as Database
    U->>API: POST /dealerships/1/vehicles/58/actions {status, note}<br/>Authorization: Bearer token, Idempotency-Key: k1 (optional)
    API->>API: token → signed-in user (401 if missing, expired or revoked)
    API->>API: validate body (enum status, note ≤ 2000, no other fields) → 422 if invalid
    API->>S: log_action(1, 58, cmd, key=k1, user)
    S->>DB: dealership 1 visible to user? vehicle 58 in it? → 404 if not
    S->>DB: action with key k1 already on vehicle 58?
    Note over S,DB: found + same body → 200 replay<br/>found + different body → 422
    S->>S: SOLD? → 409. Not aging? → 409
    S->>DB: INSERT vehicle_actions (created_by = user's email, days_in_stock_at_action, ...)
    S->>S: metric inventory_actions_logged_total++, JSON log line
    DB-->>API: commit
    API-->>U: 201 Created + action
```

### 4.4 Stock ingestion (production, not built)

The DMS remains the system of record for stock. A consumer subscribes to `VehicleStocked`, `VehiclePriceChanged` and `VehicleSold` events and upserts by VIN. Upserts are idempotent (keyed on VIN plus event version) so redelivery is safe. Until that exists, `python -m app.seed` loads demo stock.

---

## 5. Technology choices

| Technology | Why |
|---|---|
| **Python 3.11+ / FastAPI** | Type-hinted request/response models give validation and an OpenAPI contract for free, which is the client contract this challenge asks for. Fast to build, easy to read, mature ecosystem. |
| **Pydantic v2** | Single source of truth for validation and the API schema; strict enums for action statuses. |
| **SQLAlchemy 2.x** | Portable between SQLite (zero setup for reviewers) and PostgreSQL (production) with no code change. Typed ORM models. Queries are composed, not string-built, so no SQL injection surface. |
| **Alembic** | Versioned schema migrations. A test checks the migrations produce exactly the schema the ORM models describe, so the two cannot drift. |
| **Docker Compose** | One command starts PostgreSQL and the API with migrated schema and demo data, matching production more closely than SQLite. |
| **SQLite (local) → PostgreSQL (Docker, prod)** | SQLite means `pip install` then run, nothing else. Postgres in production for concurrency, read replicas and managed backups. Queries avoid dialect-specific date maths (age is converted to date bounds in Python) so they run unchanged on both. |
| **Opaque session tokens + scrypt** | Real logout and server-side revocation, which plain JWTs cannot do; scrypt is a recommended password hash and ships in Python's standard library. |
| **OpenTelemetry** | Vendor-neutral tracing standard; auto-instrumentation for FastAPI and SQLAlchemy gives request and SQL spans with no hand-written span code. Jaeger locally, any OTLP backend in production. |
| **GitHub Actions** | CI on every push and pull request: lint, tests on SQLite and PostgreSQL, migrations up and down, Docker smoke test. |
| **prometheus-client** | De facto standard metrics format; scraped by Prometheus, Grafana Agent, Datadog, etc. |
| **pytest + FastAPI TestClient** | Fast in-process API tests against a real (temporary) SQLite database, not mocks, so SQL is exercised too. |
| **Ruff** | Lint and format in one fast tool. |
| **Static HTML harness** | The brief asks to mock the other layer. A dependency-free page that calls the real API makes the demo visual without adding a JS build. |

---

## 6. Non-functional design

**Scalability.** The service is stateless; scale horizontally behind the gateway. Reads dominate (dashboards refresh often, actions are rare), so production routes list/summary queries to a read replica. All lists are paginated (max page size 100). A dealership holds hundreds to low thousands of vehicles, so dealership-scoped indexed queries stay in single-digit milliseconds; a group-wide view across many dealerships would add a materialised summary table refreshed on stock events.

**Performance.** Measured, not assumed: see [load-test-results.md](load-test-results.md). With 10,000 vehicles in PostgreSQL a single request takes about 12 ms (p50) end to end, the aging-stock query executes in 0.2 ms, and one single-worker container serves about 100-140 requests/s before queueing, with zero errors. The limit is Python CPU per worker, not the database, so the scaling lever is more replicas. Age filters become `stocked_on` range predicates on `(dealership_id, stocked_on)`. "Latest action" uses `MAX(id) GROUP BY vehicle_id` over an index instead of N+1 queries. If summary becomes hot, cache it per dealership for ~60 seconds (aging only changes daily and on writes).

**Reliability.** Liveness (`/health/live`) and readiness (`/health/ready`, checks the DB) probes for Kubernetes. Each request runs in one transaction that rolls back on error. Writes are append-only inserts, so retries cannot corrupt state. **Retry safety is implemented:** `POST .../actions` accepts an `Idempotency-Key` header. A retry with the same key and body returns the original action (`200`, `Idempotent-Replayed: true`) instead of a duplicate; the same key with a different body is rejected (`422`). A unique constraint on `(vehicle_id, idempotency_key)` makes this hold even when two identical requests race; the loser's insert is rolled back to a savepoint and it returns the winner's action. The Docker stack waits on database health checks before starting the API, and the API container has its own health check.

**Security.**
* *Authentication:* every `/api/v1` endpoint except login needs `Authorization: Bearer <token>`; missing, invalid, expired or revoked tokens get `401` with `WWW-Authenticate: Bearer`. Health, metrics and the OpenAPI document stay public for platform tooling.
* *Passwords* are hashed with scrypt (memory-hard; standard library, so no extra dependency) with a per-user salt; the cost factor is stored in each hash so it can be raised later.
* *Tokens* are 256 random bits shown to the client once; the database keeps only their SHA-256, so a database leak does not yield usable tokens. Sessions last 8 hours (`SI_SESSION_TTL_MINUTES`). Logout revokes just that session, so signing out on one device leaves the others signed in.
* *Guessing:* 5 wrong passwords lock the account for 15 minutes (`423`). Wrong email and wrong password give the same message and take the same time, so the API cannot be used to discover accounts.
* *Authorisation:* a manager only sees assigned dealerships; a dealership they may not see answers `404`, exactly like one that does not exist, so ids cannot be probed. Every query is also scoped by `dealership_id`.
* *Audit:* `created_by` on actions comes from the token, never the request body (extra body fields are rejected), and access logs carry `user_id`.
* *Not done here, needed in production:* HTTPS (terminated at the gateway), rate limiting by IP on login, password reset and user administration, and an HttpOnly cookie instead of browser storage for a real web client.

**Maintainability.** Clear layers (routes → service → repository, plus pure domain rules); config via environment; strict typing; Ruff; tests describe behaviour in business language. Schema changes go through versioned Alembic migrations, and a test fails if migrations and models drift. **CI** (`.github/workflows/ci.yml` at the repository root) runs lint and the test suite on SQLite, the suite plus an upgrade/downgrade of all migrations on PostgreSQL, and a Docker Compose smoke test that starts the stack and calls every endpoint.

---

## 7. Observability strategy

| Signal | Implementation now | Production |
|---|---|---|
| **Logs** | One JSON object per line on stdout: timestamp, level, logger, message, `request_id`, plus context (route, status, `duration_ms`, `user_id`, `dealership_id`, `vehicle_id`, `action_status`). Login failures and lockouts are logged with the user id, never the password or token. Access log per request; business log per action. | Shipped by the platform (Fluent Bit → Loki/ELK/CloudWatch). No PII beyond the acting user's id. |
| **Correlation** | `X-Request-ID` taken from the caller or generated, echoed in the response header, included in every log line and in error bodies. When tracing is on, every log line also carries `trace_id` and `span_id`, so a log line links straight to its trace. | Same; `traceparent` propagates across services. |
| **Metrics** | `/metrics` (Prometheus): `http_requests_total{method,route,status}`, `http_request_duration_seconds{method,route}` histogram, `inventory_actions_logged_total{status}`, `auth_logins_total{result}` (success, failure, locked). Labels use the route template (`/dealerships/{dealership_id}/...`) so cardinality stays bounded. | Dashboards: RED per route, p95 latency, 5xx rate. Business: aging stock count and value per dealership (exported from summary as a gauge), actions per day. |
| **Tracing** | OpenTelemetry (`app/tracing.py`), enabled with `SI_TRACING_ENABLED=true`: one server span per request (named by route) with a child span for every SQL statement, exported over OTLP. `make up-obs` starts Jaeger (UI on :16686) and Prometheus (:9090) alongside the stack. Health and metrics endpoints are not traced. | Export to an OTel Collector then Tempo/Jaeger; sample about 10% of traces plus all errors (tracing costs about 15-25% throughput at saturation unsampled, see load test). |
| **Health** | `/health/live`, `/health/ready`. | Kubernetes probes; synthetic check on `/summary`. |
| **Alerts** | Not configured locally. | 5xx rate > 1% for 5 min; p95 > 500 ms; readiness failing; business alert when a dealership's aging-without-action count grows for 3 days. |

---

## 8. Assumptions

The brief is deliberately ambiguous; these are the calls made, all easy to change.

1. **"In inventory for > 90 days"** means `days_in_stock > 90`, strictly. A vehicle at exactly 90 days is not aging; at 91 it is. `days_in_stock = today − stocked_on` in whole days, using the UTC date. The threshold is configurable.
2. **Inventory excludes sold vehicles** by default (`include_sold=true` or `vehicle_status=SOLD` shows them). Reserved vehicles are still in inventory and can age.
3. **Actions can only be logged for aging, unsold vehicles** (otherwise 409). The brief says "for each aging vehicle"; restricting it keeps the data meaningful. A vehicle that gets an action and later sells keeps its history.
4. **Statuses are a fixed list** (`UNDER_REVIEW`, `PRICE_REDUCTION_PLANNED`, `PROMOTION_PLANNED`, `TRANSFER_TO_BRANCH`, `SEND_TO_AUCTION`, `WHOLESALE`, `NO_ACTION_REQUIRED`) plus a free-text note, so they can be reported on. Adding one is a one-line enum change.
5. **Latest action is the current status**; history is kept, never edited or deleted.
6. **Authentication is the service's own email and password login** with two roles: a manager sees assigned dealerships, a group admin sees all. Users are created by the seed script; user administration and password reset are out of scope. If Keyloop's estate has single sign-on, login would move to OIDC at the gateway and the dealership access model stays the same.
7. **The DMS is the source of truth for stock**; this service holds a read model. Ingestion is designed (4.3) but not built; demo data comes from a seed script.
8. **Prices** are whole currency units (GBP in the demo) stored as integers, which avoids float rounding. Multi-currency is out of scope.
9. **"Age" filter** means days in stock, not model year. Model year is returned on every vehicle and could be added as a filter in a few lines.
10. **Make/model filters** are exact, case-insensitive matches (fed by `/facets`), not free-text search.
11. **Time zone**: aging uses the UTC date. A dealership-local date would matter only around midnight; it would come from a `timezone` column on `dealerships`.

---

## 9. How GenAI was used in the design phase

> Fill in with your own account before submitting. Below is what happened during this build, as a starting point.

* **Requirement extraction.** The challenge PDF was given to an AI agent (Claude, via Claude Code), which extracted Scenario B's three requirements and the deliverable checklist, and mapped each requirement to an endpoint (section 1) before any code existed.
* **Ambiguity list.** The agent was asked to list every ambiguous term (aging boundary, sold vehicles, who may log actions, what "age" means) and propose a default for each. Those became section 8. Each was reviewed against the dealership use case: for example, ">90" was kept strict to match the brief's wording.
* **Design alternatives weighed.** For action storage the options were a mutable `status` column on the vehicle versus an append-only log. The log was chosen for auditability and to avoid lost updates. For age, storing a computed column versus computing on read: computing won because it never goes stale.
* **Stack choice.** The agent proposed FastAPI + SQLAlchemy + SQLite for zero-setup review with a Postgres path; this was accepted because the OpenAPI contract doubles as the "stubbed client" deliverable.
* **Review.** Diagrams and this document were generated as a draft from the agreed design and then checked line by line against the code (every endpoint, index and metric named here exists in the repository).
