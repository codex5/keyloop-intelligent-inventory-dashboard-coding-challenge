# Video script (target 8 minutes)

A suggested structure that covers the five points the brief asks for. Speak in your own words; the bullets are prompts, not lines to read.

**Before recording:** `make reset` then `make up-obs`. Open tabs: the dashboard (http://localhost:8000), Swagger (`/docs`), Jaeger (http://localhost:16686), the design PDF, and the repo in your editor. Run `make seed` if you've been clicking around.

## 1. Introduction (0:00 to 0:45)

- Who you are, your background in one or two sentences.
- Scenario B, the Intelligent Inventory Dashboard. The business problem: cars that sit on the forecourt lose value every day, and managers need to see which ones and decide what to do.
- You built the backend, and stubbed the frontend with a thin harness.

## 2. System design (0:45 to 2:45)

- Target architecture diagram (section 2.1): gateway, stateless service, Postgres, event-driven stock ingestion from the DMS.
- What's built (2.2) uses the same layers, so production is an extension, not a rewrite.
- Two decisions worth explaining:
  - **Age is computed, not stored**: it would go stale every midnight. Filters become date ranges, so they use an index.
  - **Actions are an append-only log**: audit trail for free, no lost updates when two managers act at once.
- Assumptions (section 8): pick two, e.g. "> 90" is strict, and actions only on aging, unsold vehicles.
- Observability (section 7): logs with request and trace ids, Prometheus metrics, OpenTelemetry tracing.

## 3. Implementation highlights (2:45 to 4:15)

- `app/domain/aging.py`: the business rule in pure functions, unit tested at the 90/91-day boundary.
- `app/repository.py`: every query scoped by dealership; latest action via one grouped subquery, no N+1.
- Idempotency-Key: show the race-safe handling and its test.
- Authentication: opaque tokens stored as hashes (real logout), scrypt passwords, lockout, and dealerships a manager can't see answering 404.
- Migrations and the drift test; CI with SQLite, Postgres and a Docker smoke test.
- Load test: about 12 ms per request on 10,000 vehicles; the database query is 0.2 ms; the bottleneck is Python CPU, so scale out with replicas.

## 4. AI collaboration story (4:15 to 6:00)

Tell it in your own words. Points you could cover:

- How you directed the agent: brief first, ambiguities and assumptions before code, small layers.
- How you verified: ran everything, read real output, mutation-tested the tests (broke the aging rule on purpose and 4 tests failed).
- Bugs caught by verification and not by the tests: time zones lost on SQLite read-back; Alembic silently disabling the app's loggers; a false "passes on Postgres" result because an edit hadn't applied; the login lockout never triggering because the failure count was rolled back with the 401.
- What you decided not to let it build (auth, real ingestion) and why.
- Anything you changed or pushed back on yourself.

## 5. Demo (6:00 to 7:30)

1. Sign in as the Northside manager (one-click demo user). Point out that only Northside Motors is in the dealership list.
2. Dashboard: tiles show aging count and value; rows over 90 days are highlighted.
3. Filter by make, then "Aging stock only", then Action "No action yet": the manager's to-do list.
4. Log action on a vehicle ("Price reduction planned" with a note); the tile count drops and the history shows it, logged under the manager's email.
5. Swagger: log in, click Authorize with the token, then try to log an action on a 10-day-old car and get a 409 with a clear message.
6. Retry the same POST with the same `Idempotency-Key` and get a 200 replay, not a duplicate.
7. Log out, then show that the old token now gets 401 (`./scripts/curl-examples.sh` shows this too).
8. Jaeger: open the trace for that request; show the HTTP span and its SQL child spans. Copy the trace id from a log line (`make logs`) to show logs and traces join up.

## 6. Learnings and challenges (7:30 to 8:15)

- What surprised you, what was harder than expected, and what you'd do next (single sign-on via OIDC, user administration, DMS event ingestion, a React frontend, sampling for traces).
