# Smart Inventory API

Keyloop technical assessment, **Scenario B: The Intelligent Inventory Dashboard**.

A backend service that gives dealership managers a real-time view of their vehicle stock, automatically identifies **aging stock** (in inventory for more than 90 days), and lets managers log and persist a status or proposed action (for example "Price reduction planned") for each aging vehicle.

* **Implemented layer:** backend (REST API + persistent database).
* **Stubbed layer:** frontend, as a single static page that calls the real API, plus cURL examples and the OpenAPI contract.
* **Design:** [docs/SYSTEM_DESIGN.md](docs/SYSTEM_DESIGN.md) (also as [PDF](docs/SYSTEM_DESIGN.pdf); diagrams in [docs/diagrams](docs/diagrams/)): architecture, data flow, technology choices, observability, assumptions.
* **Submission map:** [docs/SUBMISSION_CHECKLIST.md](docs/SUBMISSION_CHECKLIST.md) shows where each requirement of the brief is met.
* **Performance:** [docs/load-test-results.md](docs/load-test-results.md), measured on 10,000 vehicles.

![Demo harness](docs/dashboard-harness.png)

---

## Quick start with Docker (recommended)

Requires Docker Desktop (or any Docker Engine with Compose v2). All commands in this README run from the `python-fastapi/` folder.

```bash
docker compose up --build        # or: make up
```

This starts PostgreSQL and the API, applies the database migrations, loads demo data (2 dealerships, 120 vehicles, some with actions, and 3 demo users), and serves everything at **http://localhost:8000**. Restarting keeps your data; demo data is only loaded into an empty database.

### Signing in

Every API call needs a login. Demo users (all with password `demo-password-123`, set by `SI_DEMO_PASSWORD`; local demo data only):

| Email | Role | Sees |
|---|---|---|
| `manager@northside.example` | Manager | Northside Motors only |
| `manager@riverside.example` | Manager | Riverside Auto Group only |
| `admin@group.example` | Group admin | Both dealerships |

The dashboard at http://localhost:8000 shows a sign-in screen (with one-click demo users) and a **Log out** button. From the command line:

```bash
TOKEN=$(curl -s -X POST http://localhost:8000/api/v1/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"manager@northside.example","password":"demo-password-123"}' \
  | python3 -c 'import json,sys; print(json.load(sys.stdin)["access_token"])')

curl -H "Authorization: Bearer $TOKEN" http://localhost:8000/api/v1/dealerships/1/aging-stock
curl -X POST -H "Authorization: Bearer $TOKEN" http://localhost:8000/api/v1/auth/logout   # token stops working
```

In Swagger (`/docs`), call `POST /api/v1/auth/login`, copy `access_token`, click **Authorize** and paste it.

| Command | What it does |
|---|---|
| `make up` | Build and start in the background |
| `make logs` | Follow the API's JSON logs |
| `make seed` | Wipe and reload demo data in the running stack |
| `make psql` | SQL shell on the database |
| `make down` | Stop, keep data |
| `make reset` | Delete the database volume and start fresh |
| `make up-obs` | Same as `up`, plus Jaeger tracing UI (http://localhost:16686) and Prometheus (http://localhost:9090) |

Ports can be changed with `API_PORT=8080 DB_PORT=5433 docker compose up`. The database credentials in `docker-compose.yml` are for local development only.

## Quick start without Docker

Requires **Python 3.11 or newer**. Uses a local SQLite file; the schema is created automatically.

```bash
python3 -m venv .venv
source .venv/bin/activate           # Windows: .venv\Scripts\activate
pip install -r requirements-dev.txt

python -m app.seed                  # 2 dealerships x 60 vehicles, ages 0-240 days
uvicorn app.main:app --reload       # http://localhost:8000
```

Then open:

| URL | What |
|---|---|
| http://localhost:8000/ | Demo dashboard (the stubbed frontend) |
| http://localhost:8000/docs | Swagger UI, try every endpoint |
| http://localhost:8000/openapi.json | API contract (also committed at `docs/openapi.json`) |
| http://localhost:8000/metrics | Prometheus metrics |

Run the scripted tour of every endpoint against the running server:

```bash
./scripts/curl-examples.sh http://localhost:8000
```

`python -m app.seed --reset` deletes all rows and reseeds the database.

### Configuration

Environment variables (or a `.env` file):

| Variable | Default | Meaning |
|---|---|---|
| `SI_DATABASE_URL` | `sqlite:///./smart_inventory.db` | Any SQLAlchemy URL. For Postgres: `postgresql+psycopg://user:pass@host/db` (and `pip install psycopg[binary]`). |
| `SI_AGING_THRESHOLD_DAYS` | `90` | Vehicles in stock for more than this many days are aging. |
| `SI_LOG_LEVEL` | `INFO` | Log level for the JSON logs on stdout. |
| `SI_AUTO_CREATE_SCHEMA` | `true` | Create tables on start-up. Docker sets `false` because Alembic owns the schema. |
| `SI_SEED_DEMO_DATA` | `false` | Docker entrypoint only: load demo data on start if the database is empty. |
| `SI_SESSION_TTL_MINUTES` | `480` | How long a login lasts. |
| `SI_MAX_FAILED_LOGINS` / `SI_LOCKOUT_MINUTES` | `5` / `15` | Wrong passwords before the account is locked, and for how long. |
| `SI_DEMO_PASSWORD` | `demo-password-123` | Password the seed script gives the demo users. |
| `SI_TRACING_ENABLED` | `false` | Send OpenTelemetry traces to `OTEL_EXPORTER_OTLP_ENDPOINT` (e.g. `http://localhost:4318`). |

### Database migrations

```bash
alembic upgrade head                                  # apply
alembic revision --autogenerate -m "describe change"  # after changing app/models.py
```

`tests/test_migrations.py` fails if the migrations and the models ever disagree.

## Tests

```bash
pytest            # 80 tests, ~5 s, against a throwaway SQLite file
ruff check . && ruff format --check .
```

To run the same suite against PostgreSQL (for example the Docker database):

```bash
docker compose exec db psql -U smart_inventory -c "CREATE DATABASE smart_inventory_test"
SI_TEST_DATABASE_URL=postgresql+psycopg://smart_inventory:smart_inventory@localhost:5432/smart_inventory_test pytest
```

The tests run the real app against a temporary SQLite file (no mocked database), with "today" pinned to a fixed date so aging results are deterministic.

| File | Covers |
|---|---|
| `tests/test_aging.py` | The aging rule itself: 90 days is not aging, 91 is; configurable threshold; future dates; leap years; filter bounds agree with the rule. |
| `tests/test_vehicles_api.py` | Requirement 1 and 2: dealership scoping, make/model/age filters, aging filter and endpoint, sold vehicles hidden, sorting, pagination, validation, facets. |
| `tests/test_actions_api.py` | Requirement 3: logging and persisting actions, history order, latest action is current, 409 for non-aging or sold vehicles, 404 across dealerships, payload validation, filtering by action, summary numbers. |
| `tests/test_observability.py` | Request ids, readiness, metrics labelled by route template, published OpenAPI contract. |
| `tests/test_migrations.py` | Alembic migrations upgrade and downgrade cleanly and match the ORM models exactly. |
| `tests/test_auth.py` | Login (email trimmed and case-insensitive), identical answer for wrong email and wrong password, lockout after 5 failures and unlock, tokens and passwords stored only as hashes, every API endpoint refuses missing/bad/expired tokens, logout revokes only that session, managers only see their dealerships (others look like 404), actions record the signed-in user. |
| `tests/test_tracing.py` | Each request yields one HTTP span with SQL child spans in the same trace; health and metrics are not traced; log lines carry the trace id. |

Idempotency tests (in `test_actions_api.py`) cover retries, key reuse with a different body, keys across vehicles, replay after sale, and a simulated race between two identical requests.

CI ([`../.github/workflows/ci.yml`](../.github/workflows/ci.yml)) runs on every push: lint, tests on SQLite, migrations and tests on PostgreSQL, and a Docker Compose smoke test.

## API overview

All under `/api/v1`. Errors use `application/problem+json` with a `request_id`. Everything except login needs `Authorization: Bearer <token>`; a dealership the user may not see answers 404.

| Method | Path | Purpose |
|---|---|---|
| POST | `/auth/login` | `{"email", "password"}` → `{access_token, expires_at, user}`. 401 for bad credentials, 423 when locked |
| POST | `/auth/logout` | Revoke the token used for the call (204) |
| GET | `/auth/me` | The signed-in user, role and visible dealership ids |
| GET | `/dealerships` | Dealerships the signed-in user can see |
| GET | `/dealerships/{id}/vehicles` | Filterable, sortable, paginated inventory. Query: `make`, `model`, `min_age_days`, `max_age_days`, `aging`, `action_status` (a status or `NONE`), `vehicle_status`, `include_sold`, `sort` (`age_desc`, `age_asc`, `price_desc`, `price_asc`), `page`, `page_size` |
| GET | `/dealerships/{id}/aging-stock` | Aging vehicles, oldest first |
| GET | `/dealerships/{id}/summary` | Totals, aging count and value, aging vehicles with no action yet |
| GET | `/dealerships/{id}/facets` | Makes and models in stock, for filter dropdowns |
| GET | `/dealerships/{id}/vehicles/{vehicle_id}` | One vehicle with its current action |
| GET | `/dealerships/{id}/vehicles/{vehicle_id}/actions` | Action history, newest first |
| POST | `/dealerships/{id}/vehicles/{vehicle_id}/actions` | Log an action: `{"status": "PRICE_REDUCTION_PLANNED", "note": "..."}`; who logged it comes from the token. Optional `Idempotency-Key` header: a retry with the same key returns the original action (200) instead of a duplicate. |
| GET | `/health/live`, `/health/ready`, `/metrics` | Operations |

Every vehicle in a response includes `days_in_stock`, `is_aging` and `current_action`.

## Project layout

```
app/
  api/routes.py        HTTP layer: routing, validation, status codes
  api/deps.py          Dependency wiring (session, clock, service)
  services.py          Business rules: aging, who can log actions, dealership access
  auth.py              Login, logout, lockout, token -> signed-in user
  security.py          Password hashing (scrypt) and session tokens
  domain/aging.py      Pure aging functions (unit-tested in isolation)
  repository.py        All SQL, always scoped by dealership
  models.py            SQLAlchemy models: Dealership, Vehicle, VehicleAction
  schemas.py           Pydantic request/response models (the API contract)
  observability.py     JSON logs, request ids, Prometheus metrics
  tracing.py           OpenTelemetry tracing (FastAPI + SQLAlchemy spans)
  seed.py              Deterministic demo data
  static/index.html    Stubbed frontend (demo harness)
migrations/            Alembic migrations (schema history)
docker/entrypoint.sh   Container start-up: migrate, seed if empty, run
docker/prometheus.yml  Prometheus scrape config (observability add-on)
docker-compose.observability.yml  Jaeger + Prometheus add-on
Dockerfile, docker-compose.yml, Makefile
docs/
  SYSTEM_DESIGN.md/.pdf   System design document
  diagrams/               Every diagram as PNG and SVG
  load-test-results.md    Measured performance
  SUBMISSION_CHECKLIST.md Where each requirement of the brief is met
  VIDEO_SCRIPT.md         Suggested structure for the video
  openapi.json            Exported API contract
scripts/
  curl-examples.sh        Tour of every endpoint
  load_test.py            Load test
  build_design_pdf.py     Rebuilds docs/SYSTEM_DESIGN.pdf
tests/
```

## Key assumptions

Full list in [docs/SYSTEM_DESIGN.md, section 8](docs/SYSTEM_DESIGN.md#8-assumptions). The main ones: aging means strictly more than 90 days; sold vehicles are hidden from inventory; actions can only be logged for aging, unsold vehicles; actions are an append-only history where the newest is the current status; users sign in with email and password; managers see only their assigned dealerships, group admins see all.

---

## AI Collaboration Narrative

> **Before submitting:** this section is a draft based on how the build actually went. Rewrite it in your own words, and add what you personally checked, changed or pushed back on. The evaluation weighs *your* direction and verification most.

### Strategy

The work was delegated to an AI coding agent (Claude, running in Claude Code) as a senior engineer would delegate to a capable colleague: give it the full brief, agree the design first, then let it implement in small layers while I verified each one.

1. **Brief first, code second.** The agent read the challenge PDF and restated Scenario B's three requirements and the required deliverables. I checked that restatement before anything was built.
2. **Design and assumptions before implementation.** I had it list every ambiguous point with a proposed default (see the assumptions section). This stopped it from silently guessing.
3. **Layered build.** Pure aging rules first, then models and repository, then service, then routes, then observability. Each layer was small enough to read in full.
4. **Tests as the contract.** Tests are named after business behaviour ("90 days is not aging, 91 is", "actions on another dealer's vehicle are 404") so they read as an executable spec I could review without reading every line of implementation.

### Verification

* **Ran everything, did not trust output.** All tests, lint, the seed script, the server, and the cURL script were run; responses were read, not just status codes.
* **Mutation checks on the tests.** To prove the tests actually guard the rules, the aging rule was deliberately broken (`>` changed to `>=`): 4 tests failed. The "no action yet" filter was deliberately inverted: its test failed. Both were reverted and the suite went green again. This caught nothing wrong in the code but proved the tests were not vacuous.
* **Bug found by inspecting real output.** Running the seeded server showed action timestamps read back from SQLite without a time zone (`2026-12-08T08:32:59`), while fresh ones had `Z`. The tests had passed, because they never read a timestamp back from the database. Fix: a `UTCDateTime` column type that always returns UTC-aware values, plus a regression test.
* **Lint as a second reviewer.** Ruff flagged outdated FastAPI dependency style and unused variables; these were fixed rather than suppressed.
* **Docker stack verified end to end.** Built the image, started the stack from an empty volume, confirmed migrations ran and 120 vehicles loaded, ran the cURL tour against PostgreSQL, restarted to confirm demo data is not loaded twice, and ran the full test suite against PostgreSQL as well as SQLite. A schema-drift test was checked by deliberately adding an index to the model: the test failed as intended. The seed script was also found printing the database password in logs, which was masked.
* **Checking the diff, not just the test result.** The first "tests pass on PostgreSQL" run was a false positive: a scripted edit to `tests/conftest.py` had silently not applied, so the suite was still using SQLite. Reviewing the commit's file list showed `conftest.py` missing; after fixing it, a row count in the test database confirmed the suite really ran on PostgreSQL.
* **Bug found while adding tracing.** The test proving log lines carry the trace id passed alone but failed in the full suite. Cause: running Alembic in-process (the migration test) silently disabled every existing logger, a default of Python's `fileConfig`. Fixed in `migrations/env.py` with `disable_existing_loggers=False`.
* **Performance claims measured, not assumed.** A load test on 10,000 vehicles plus `EXPLAIN ANALYZE` showed the database query takes 0.2 ms and the limit is Python CPU per worker. The design doc's scaling section was written from those numbers.
* **Bug found by a test, not by reading the code.** The lockout test failed: after 5 wrong passwords the account was not locked. The failure counter was being saved in the same transaction as the request, and returning 401 rolled it back, so the count never went up. Fixed by committing the counter before refusing the login. The code looked right; only the test showed it wasn't.
* **Login flow driven in a real browser.** The sign-in screen, a wrong password, a manager seeing only their dealership, logging an action as the signed-in user, and logout were all driven in headless Chrome with no page errors.
* **Visual check.** The demo page was rendered in a headless browser and the screenshot reviewed (`docs/dashboard-harness.png`).
* **Docs checked against code.** Every endpoint, index and metric named in the design document was checked to exist in the code.

### Owning the result

* I can explain every design decision (computed age vs stored, append-only actions, date-range filters for index use, 404 instead of 403 across dealerships).
* Things deliberately left out: a real DMS ingestion pipeline, user administration and password reset. They are designed or noted in the System Design Document instead.
* *(Add here anything you changed after reviewing the code yourself.)*
