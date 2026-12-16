# Submission checklist

Every requirement in the brief's "Challenge Structure" and "Deliverables" sections, and where it is met. Items marked **You** can only be done by the candidate.

## Part 1: System Design Document

Delivered as [`docs/SYSTEM_DESIGN.md`](SYSTEM_DESIGN.md) and [`docs/SYSTEM_DESIGN.pdf`](SYSTEM_DESIGN.pdf); diagrams also as PNG/SVG in [`docs/diagrams/`](diagrams/).

| Requirement | Where | Status |
|---|---|---|
| An architecture diagram | Section 2.1 (target), 2.2 (as built), 2.3 (Docker); also data model 3.1 | Done |
| A brief description of each component's role | Section 3 | Done |
| An explanation of the data flow | Section 4: sequence diagrams for viewing and for logging an action, plus stock ingestion | Done |
| Chosen technologies with justifications | Section 5 | Done |
| Strategy for observability (logging, metrics, tracing) | Section 7; all three implemented and tested | Done |
| A section on how GenAI assisted the design phase | Section 9 (draft) | **You:** rewrite in your own words |
| Ambiguities resolved with documented assumptions | Section 8 (11 assumptions) | Done |

## Part 2: Service implementation (Backend chosen)

| Requirement | Where | Status |
|---|---|---|
| Fulfils the scenario's acceptance criteria | Requirements table in design doc section 1; tests in `tests/test_vehicles_api.py`, `tests/test_actions_api.py` | Done |
| Expose a RESTful API | `app/api/routes.py`; contract in `docs/openapi.json`; live at `/docs` | Done |
| Use a persistent database | PostgreSQL (Docker) or SQLite, schema via Alembic migrations | Done |
| Mock/stub the client side: test harness, cURL examples or API contract | All three: `app/static/index.html` (at `/`), `scripts/curl-examples.sh`, `docs/openapi.json` | Done |
| Build for the future: scalability | Stateless service, paginated, dealership-scoped indexed queries; design doc section 6 | Done |
| Build for the future: performance | Measured with `scripts/load_test.py` on 10,000 vehicles: [`load-test-results.md`](load-test-results.md) | Done |
| Build for the future: reliability | Health checks, transactions, `Idempotency-Key` retry safety (race-safe), container health checks | Done |
| Build for the future: maintainability | Layered code, typed, Ruff, migrations with drift test, CI workflow | Done |
| Security (added at your request) | Login/logout with bearer tokens on every API call, lockout, hashed passwords and tokens, per-dealership access: design doc section 6, `tests/test_auth.py` | Done |
| Build for the future: observability | JSON logs with request and trace ids, Prometheus metrics, OpenTelemetry traces; `make up-obs` adds Jaeger and Prometheus | Done |

## Deliverables

| Deliverable | Where | Status |
|---|---|---|
| 1. System Design Document | `docs/SYSTEM_DESIGN.md` / `.pdf` | Done |
| 2. Git repository | Local repo in your project folder | **You:** push it to GitHub (or ask me to create a private repo and push) |
| 2a. README with build, run and test instructions | `README.md` | Done |
| 2b. README section: AI Collaboration Narrative | `README.md`, "AI Collaboration Narrative" (draft) | **You:** rewrite in your own words; add what you checked yourself |
| 2c. Test suite validating core business logic | `tests/` (80 tests, run on SQLite and PostgreSQL, also in CI) | Done |
| 3. Video, 5-10 minutes | Script and demo plan: [`VIDEO_SCRIPT.md`](VIDEO_SCRIPT.md) | **You:** record it |

## Before you submit

- [ ] Rewrite the AI Collaboration Narrative (README) and design doc section 9 as your own account.
- [ ] Re-run `python scripts/build_design_pdf.py` if you edit the design doc, so the PDF matches.
- [ ] Optionally make the commits yours: `git rebase -r --root --exec "git commit --amend --no-edit --reset-author"`.
- [ ] Push to GitHub and check the CI workflow passes on the first run (Actions tab).
- [ ] Run through the demo once from a clean start: `make reset`.
- [ ] Record the video (see the script).
