# Submission checklist (Laravel + Vue)

Each requirement in the brief's "Challenge Structure" and "Deliverables" sections, and where this stack meets it. Items marked **You** can only be done by the candidate.

## Part 1: System Design Document

Delivered as [`docs/SYSTEM_DESIGN.md`](SYSTEM_DESIGN.md) (architecture, Docker topology, start-up, read/write and observability diagrams are SVG files in [`diagrams/`](diagrams/); the data model and sequence diagrams are Mermaid, rendered by GitHub).

| Requirement | Where | Status |
|---|---|---|
| An architecture diagram | Section 2.1 (production target), 2.2 (as built, Docker); data model in 3.1 | Done |
| A brief description of each component's role | Section 3 | Done |
| An explanation of the data flow | Section 4: sign in and out, viewing the dashboard, logging an action, stock ingestion | Done |
| Chosen technologies with justifications | Section 5 | Done |
| Strategy for observability (logging, metrics, tracing) | Section 7: structured logs, Prometheus metrics with a Grafana dashboard, and OpenTelemetry traces in Jaeger, all running in Docker | Done |
| A section on how GenAI assisted the design phase | Section 9 (draft) | **You:** rewrite in your own words |
| Ambiguities resolved with documented assumptions | Section 8 | Done |

## Part 2: Service implementation (full stack)

| Requirement | Where | Status |
|---|---|---|
| Inventory filterable by make, model and age | `GET /dealerships/{id}/vehicles`; dashboard filter bar; `tests/Feature/VehiclesApiTest.php` | Done |
| Aging stock (> 90 days) identified and highlighted | `is_aging`, `days_in_stock`, `/aging-stock`, summary tiles, highlighted rows; `tests/Unit/AgingTest.php` | Done |
| Log and persist an action per aging vehicle | `POST .../actions`, history, "Log action" dialog; `tests/Feature/ActionsApiTest.php` | Done |
| RESTful API | `backend/routes/api.php`; table in the README | Done |
| Persistent database | PostgreSQL in Docker (SQLite for local development), schema via migrations | Done |
| Client side | Full Vue 3 app in `frontend/`, a native iOS app (SwiftUI) in `ios/` on the same API, plus cURL examples in the README | Done |
| Build for the future: scalability | Load balancer over 2 stateless API replicas (scalable with `--scale api=N`), reads on a PostgreSQL replica, Redis, paginated dealership-scoped indexed queries; design doc sections 2.2 and 6 | Done |
| Build for the future: reliability | Health checks, synchronous replication, one-off migration job, idempotent action logging and DMS import, container start-up order | Done |
| Build for the future: maintainability | Layered code, validation and response shapes in one place, Pint, CI | Done |
| Security (added: login and logout) | Sanctum bearer tokens with expiry, lockout, role-based dealership access; `tests/Feature/AuthTest.php` | Done |

## Part 3: Quality and deliverables

| Requirement | Where | Status |
|---|---|---|
| Git repository with a clear README (build, run, test) | [`../README.md`](../README.md) | Done |
| Tests | 70 PHPUnit tests (pass on SQLite and PostgreSQL), 34 Vitest tests, 15 API cases, 12 stack checks, 8 UI cases: [TEST_CASES.md](TEST_CASES.md) | Done |
| Test evidence | Screen recordings of every test run in [`videos/`](videos/) | Done |
| One-command local run | `docker compose up --build` (12 containers: web, load balancer, 2 API replicas, PostgreSQL primary and replica, Redis, scheduler, mock DMS, Prometheus, Grafana, Jaeger) | Done |
| AI Collaboration Narrative | README, last section, written by the candidate | Done |
| Video walkthrough (5-10 minutes) | [https://youtu.be/lKCdRM1uLco](https://youtu.be/lKCdRM1uLco); plan in [VIDEO_SCRIPT.md](VIDEO_SCRIPT.md) | Done |

## Before you submit

- [x] Rewrite the AI Collaboration Narrative (README) as your own account.
- [ ] Rewrite design doc section 9 (GenAI in the design phase) as your own account; it is still the draft.
- [ ] Push the `master` branch to GitHub and check the CI workflow passes (Actions tab).
- [ ] Run through the demo once from a clean start: `docker compose down -v && docker compose up --build`.
- [x] Record the video (see the script).
