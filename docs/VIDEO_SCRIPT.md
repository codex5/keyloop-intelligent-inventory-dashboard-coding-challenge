# Video script (target 8 minutes)

A suggested structure that covers the five points the brief asks for. Speak in your own words; the bullets are prompts, not lines to read.

**Before recording:** `docker compose down -v && docker compose up --build -d --wait` for fresh demo data. Open: the app (http://localhost:8080), the design document (`docs/SYSTEM_DESIGN.md` on GitHub, so the diagrams render), the repository in your editor, and a terminal in the repository root. The recordings in `docs/videos/` can be used as a fallback for any live part.

## 1. Introduction (0:00 to 0:45)

- Who you are, in one or two sentences.
- Scenario B, the Intelligent Inventory Dashboard. The problem: vehicles that sit in stock lose value every day, and managers need to see which ones and decide what to do.
- You built both layers: a Laravel API with PostgreSQL and a Vue dashboard, all started with one Docker command.

## 2. System design (0:45 to 2:45)

- Target architecture (section 2.1): stateless API replicas behind a load balancer, PostgreSQL with a read replica, the SPA on a CDN, a scheduled import from the dealer management system.
- What is built (2.2): the same nodes in Docker Compose: the load balancer in front of 2 API replicas, a PostgreSQL primary with a synchronous read replica, Redis, a scheduler importing from a mock DMS, and Prometheus, Grafana and Jaeger. Run `./scripts/check-stack.sh` to show every node working.
- Two decisions worth explaining:
  - **Age is computed, not stored**: a stored age goes stale every midnight. Age filters become date ranges on an indexed column.
  - **Actions are an append-only history**: an audit trail for free, and no lost updates when two managers act at once.
- Data flow (section 4): show the "log an action" sequence, including the idempotency key.
- Assumptions (section 8): pick two, for example "more than 90" is strict, and actions only for aging, unsold vehicles.

## 3. Implementation highlights (2:45 to 4:15)

- `app/Domain/Aging.php`: the rule in one small pure class, tested at its boundaries.
- `app/Services/InventoryService.php`: dealership access (404 for another dealership's data), filters, logging an action with idempotency.
- `bootstrap/app.php`: one error format (problem+json with a request id) for every failure.
- Security: Sanctum tokens stored as hashes with an expiry, lockout after five failures, the logged-by email taken from the token.
- Tests: show `docs/TEST_CASES.md` and play part of `docs/videos/automated-tests.mp4` or run `php artisan test`.

## 4. AI collaboration story (4:15 to 6:00)

- How you directed the agent: rules and assumptions first, then small layers, framework features before custom code.
- How you verified: ran everything and read the output, mutation checks (broke the aging rule on purpose and watched 4 tests fail), both databases, Docker from an empty volume, the UI driven in a real browser.
- One concrete bug found by verification, not by reading code (for example the 500 for an unauthenticated call, or the IPv6 listen error in Docker).
- What you changed or pushed back on yourself.

## 5. Demo (6:00 to 7:30)

Follow the UI test cases in `docs/TEST_CASES.md` section 4:

1. Wrong password, then sign in as the Northside manager (one dealership, so no dealership picker).
2. Summary tiles; filter by make and age and press Apply: the tiles change to the filtered figures; tick "Aging stock only".
3. Log "Price reduction planned" on the oldest vehicle; reload; show the history.
4. Sign in as the group admin and switch dealership. Log out.
5. Open Grafana (http://localhost:3300) for the live dashboard and Jaeger (http://localhost:16686) for the trace of the action you just logged: reads on `db-replica`, the write on `db-primary`.

## 6. Learnings and challenges (7:30 to 8:30)

- What you learned, for example where the agent needed tight direction and where it was fastest.
- Challenges: keeping tests honest, making Docker work on any host (a port already in use, no IPv6), the synchronous replication trade-off, choosing what to leave out (user administration).
- What you would do next: a second replica with `ANY 1` quorum, alerts on the Grafana metrics, a CDN for the SPA, a real DMS integration.
