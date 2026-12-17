# Test cases and recorded evidence

How this stack is tested, every test case, and a screen recording of each run. The API and stack recordings were made against the Docker stack started from an empty database (`docker compose down -v && docker compose up --build`). The UI recordings and the automated-test recording were redone on 17 December 2026 against the current code (auto-refresh included), with the UI cases run against the development servers (`php artisan serve` with freshly seeded demo data, and Vite); the demo data is the same as in Docker.

| Level | What | How to run | Recording |
|---|---|---|---|
| Unit + feature (backend) | 70 PHPUnit tests: aging rules, inventory API, actions API, login and access, DMS import, metrics and tracing | `cd backend && php artisan test` | [automated-tests.mp4](videos/automated-tests.mp4) |
| Component (frontend) | 34 Vitest tests: API client, formatting, Vue components | `cd frontend && npm test` | same video |
| API (black box) | 15 cURL test cases against the running stack | `./scripts/curl-examples.sh` | [api-test-cases.mp4](videos/api-test-cases.mp4) |
| Stack (every Docker node) | 12 checks: web, load balancer over 2 API replicas, synchronous replica, Redis, DMS import, Prometheus, Grafana, Jaeger | `./scripts/check-stack.sh` | [stack-check.mp4](videos/stack-check.mp4) |
| UI (end to end) | 8 user journeys driven in Chrome, each with an asserted result | `node scripts/record-ui-test-cases.js` | [videos/ui/](videos/ui/), one video per case |

All 70 + 34 automated tests pass on SQLite and on PostgreSQL, the 15 API cases return the expected status codes, every stack check passes, and all 8 UI cases pass.

---

## 1. Automated tests

Video: [videos/automated-tests.mp4](videos/automated-tests.mp4) (Pint style check, PHPUnit on SQLite with every test name, PHPUnit on PostgreSQL, Vitest).

### Requirement 1: inventory, filterable by make, model and age (`tests/Feature/VehiclesApiTest.php`)

| Test | Checks |
|---|---|
| Lists only the requested dealership's stock | No vehicle from another dealership leaks into the list |
| Unknown dealership is a 404 problem | `application/problem+json` with a 404 |
| Each vehicle reports days in stock and aging flag | `days_in_stock`, `is_aging`, `current_action` on every item |
| Default sort is oldest first; price sorts | All four sort orders |
| Make and model filters are case insensitive | `make=ford` finds Ford |
| Age range is inclusive | `min_age_days` and `max_age_days` include their boundaries |
| Sold vehicles are hidden unless asked for | `include_sold=true` brings them back |
| Pagination | `page`, `page_size`, `total` |
| Invalid query parameters are rejected | 422 problem+json for page 0, page size over 100, negative age, unknown sort, aging or action status |
| Single vehicle is scoped to its dealership | Vehicle of dealership 2 asked under dealership 1 is 404 |
| Facets group models by make | Filter dropdown data |

### Requirement 2: aging stock (> 90 days) (`tests/Unit/AgingTest.php`, `VehiclesApiTest.php`)

| Test | Checks |
|---|---|
| Aging means strictly more than the threshold (5 data sets) | 0, 89 and 90 days are not aging; 91 and 365 are |
| Days in stock counts whole days; time of day does not change the age | Whole UTC days |
| Future dated stock is zero days old | No negative ages |
| Threshold is configurable | `INVENTORY_AGING_THRESHOLD_DAYS` |
| Leap year | 29 February counted correctly |
| Filter bounds agree with days in stock; cutoff agrees with is aging | The SQL date cut-offs give exactly the same answer as the per-vehicle rule |
| Aging filter and aging stock endpoint | `aging=true` and `/aging-stock` return only aging vehicles |

### Requirement 3: log and persist an action (`tests/Feature/ActionsApiTest.php`)

| Test | Checks |
|---|---|
| Action on aging vehicle is persisted and becomes current | 201, stored, shown as `current_action` |
| History is kept newest first and latest is current | Append-only history |
| Cannot log action for non aging vehicle / for sold vehicle | 409 with an explanation |
| Cannot log action on another dealer's vehicle | 404 |
| Invalid payloads are rejected | Unknown status, note over 2,000 characters, a `created_by` sent by the client |
| Filter by current action status | Including `NONE` ("no action yet") |
| Summary counts aging stock and open work | Tiles: aging count, aging value, aging without action |
| Summary follows the same filters as the vehicle list | Tiles update to the filtered figures after "Apply" |
| Dashboard auto-refresh (Off, 5s, 10s, 20s, every minute, every 10 minutes) | Tiles and list reload on each tick with the applied filters; paused while the tab is hidden; choice remembered |
| Retry with same key does not duplicate | Same `Idempotency-Key` returns 200 and the original action |
| Reusing a key for a different action is rejected | 422 |
| Same key on different vehicles is independent | Keys are per vehicle |
| Replay still succeeds after the vehicle is sold | A late retry still gets its answer |
| Losing a race on the same key returns the winner | Two simultaneous identical requests make one row |
| Actions without a key are not deduplicated | Two deliberate actions stay two |

### Sign-in and access (`tests/Feature/AuthTest.php`)

| Test | Checks |
|---|---|
| Login returns token, user and expiry | |
| Wrong password and unknown email get the same answer | No hint which emails exist |
| Inactive user cannot log in | |
| Tokens and passwords are stored only as hashes | Database never holds the raw token or password |
| Account locks after five failures then unlocks | 423 while locked, unlocks after 15 minutes |
| Successful login resets failure count | |
| Login payload is validated | 422 |
| Every API endpoint requires a token; bad tokens are rejected; expired token is rejected | 401 with `WWW-Authenticate: Bearer` |
| Health probes stay public | |
| Logout revokes only that token | Other sessions of the same user keep working |
| Group admin sees every dealership; manager sees only their dealership | Role-based access, 404 for the others |

### Stock import from the dealer system (`tests/Feature/DmsImportTest.php`)

| Test | Checks |
|---|---|
| New vehicles are created for the right dealership | Feed per dealership, upsert by VIN |
| Running twice changes nothing the second time | Import is idempotent ("unchanged") |
| Changes and sales are applied by VIN | Price and status updates; sold vehicles marked sold |
| Vehicles missing from the feed are left alone | A partial feed never deletes stock |
| A VIN owned by another dealership is not moved | Skipped and counted |
| Invalid records are skipped and the rest imported | Bad VIN, missing fields |
| DMS outage fails the run and is counted | Command exits with failure, `dms_import_runs_total{result="failure"}` |
| Without a DMS configured nothing happens | Warns and succeeds |

### Metrics, tracing and read/write split (`tests/Feature/ObservabilityTest.php`)

| Test | Checks |
|---|---|
| Metrics endpoint is public and in Prometheus format | `text/plain; version=0.0.4` |
| Requests are counted by route template, not raw path | No label per vehicle id |
| Business gauges report aging stock per dealership | In stock, aging, aging without action |
| Logins and logged actions are counted | By result and by status |
| Responses say which replica served them | `X-Served-By` header |
| A request produces a server span with SQL child spans | Continues an incoming `traceparent`; query spans carry the DB host |
| Health and metrics are not traced | No noise from probes and scrapes |
| Reads can go to a replica and writes to the primary | `read` / `write` hosts and `sticky` |

### Frontend (`frontend/tests/`)

| Test | Checks |
|---|---|
| API client: sends the bearer token when signed in, none when signed out | |
| API client: passes the filters to the summary, and none when there are none | Tiles match the filtered list |
| API client: on 401 clears the token and shows the sign-in screen; a failed login does not | |
| API client: shows validation errors from problem+json; sends the Idempotency-Key; handles 204 | |
| Format: readable labels for statuses; whole-pound prices | |
| VehicleTable: highlights aging stock and only offers "Log action" for it; emits the vehicle; shows the current action | |
| FiltersBar: lists models for the chosen make and clears the model when the make changes | |
| FiltersBar: shows a spinner and disables Apply while loading; no second apply while loading; plain Apply when idle | |
| Dashboard: dealership picker shows the label then the dropdown on one line when there are several dealerships; switches dealership | |
| Dashboard: hides the picker for an account with one dealership (or none) and still loads its stock | |
| Dashboard: unfiltered summary first, filtered summary after Apply; tiles show the filtered figures; changing page does not reload the summary; loading indicator until summary and list are both back | |
| LoginView: stores the token on success; shows the error and clears the password on failure; shows why the user was signed out | |

---

## 2. API test cases (cURL)

Video: [videos/api-test-cases.mp4](videos/api-test-cases.mp4). Script: [`scripts/curl-examples.sh`](../scripts/curl-examples.sh), run against `http://localhost:8080` (through the nginx proxy, as the browser does).

| ID | Case | Expected | Result |
|---|---|---|---|
| API-01 | Call the API without a token | 401 problem+json | Pass |
| API-02 | Sign in with a wrong password | 401 | Pass |
| API-03 | Sign in as the group admin | Token, expiry and user | Pass |
| API-04 | Who am I | User, role, visible dealerships | Pass |
| API-05 | List dealerships | Both dealerships | Pass |
| API-06 | Dashboard summary | Totals, aging count and value, counts by action | Pass |
| API-07 | Filter options | Makes with their models | Pass |
| API-08 | Filter by make and an age range of 30-120 days | Only Fords in that range | Pass |
| API-09 | Aging stock with no action yet | Only aging vehicles with `current_action: null` | Pass |
| API-10 | Log an action on an aging vehicle | 201 | Pass |
| API-11 | Same request with the same Idempotency-Key | 200, `Idempotent-Replayed: true`, no duplicate | Pass |
| API-12 | Action history | Newest first, logged by the signed-in user | Pass |
| API-13 | Action on a vehicle that is not aging; unknown status | 409; 422 | Pass |
| API-14 | Riverside manager asks for Northside data | 404 | Pass |
| API-15 | Log out, then reuse the token; health probes | 204 then 401; health `ok` without a token | Pass |

---

## 3. Stack check (every Docker node)

Video: [videos/stack-check.mp4](videos/stack-check.mp4). Script: [`scripts/check-stack.sh`](../scripts/check-stack.sh), run after `docker compose up --build -d --wait`. It prints PASS or FAIL per check and exits with 1 if any fails.

| ID | Check | Result |
|---|---|---|
| STK-01 | The SPA is served on :8080 | Pass |
| STK-02 | Requests through the load balancer are answered by 2 different API replicas (`X-Served-By`) | Pass |
| STK-03 | The replica is streaming and synchronous (`pg_stat_replication`) | Pass |
| STK-04 | The replica is read-only (in recovery) | Pass |
| STK-05 | An action logged through the API is on the primary and already on the replica | Pass |
| STK-06 | Redis answers | Pass |
| STK-07 | The mock DMS serves a feed and the scheduler has imported its vehicles | Pass |
| STK-08 | Prometheus scrapes the API and holds the aging stock gauge | Pass |
| STK-09 | Grafana has the "Smart Inventory" dashboard | Pass |
| STK-10 | Jaeger has traces with reads on `db-replica` and writes on `db-primary` | Pass |

Screenshots: [Grafana dashboard](screenshots/grafana.png), [Jaeger trace](screenshots/jaeger.png).

---

## 4. UI test cases (end to end)

Each case runs in Chrome against the app on http://localhost:8080 (the Docker stack, or the development servers) and checks its expected result in the page; the caption bar in the video shows each step and turns green when the check passes. Script: [`scripts/record-ui-test-cases.js`](../scripts/record-ui-test-cases.js).

| ID | Case | Steps | Expected result | Result | Video |
|---|---|---|---|---|---|
| UI-01 | Sign in | Open the app; sign in with a wrong password; then with the right one | Wrong password refused with "Email or password is incorrect."; right one opens the dashboard | Pass | [UI-01](videos/ui/UI-01-sign-in.mp4) |
| UI-02 | Manager with one dealership sees no picker | Sign in as the Riverside manager | Dealership picker is hidden; Riverside stock is shown | Pass | [UI-02](videos/ui/UI-02-manager-sees-own-dealership.mp4) |
| UI-03 | Filter by make, model and age | Make = Ford; then a Ford model; then clear and set minimum age 120 days | Only Fords, and the "Vehicles in stock" tile drops to the same count as the list; only that model; only vehicles of 120 days or more, with tiles and list counting the same vehicles | Pass | [UI-03](videos/ui/UI-03-filter-make-model-age.mp4) |
| UI-04 | Aging stock highlighted | Read the aging tile; tick "Aging stock only" | Tile shows the aging count; every row listed has the Aging badge and more than 90 days | Pass | [UI-04](videos/ui/UI-04-aging-stock-highlighted.mp4) |
| UI-05 | Log an action and keep it | "Log action" on the oldest vehicle; choose "Send to auction" with a note; save; reload; reopen | Row shows the new current action; after reload the history lists it with the manager's email and the note | Pass | [UI-05](videos/ui/UI-05-log-action-persisted.mp4) |
| UI-06 | Group admin switches dealership | Sign in as the group admin; switch dealership | Both dealerships listed; tiles and list reload for the other one | Pass | [UI-06](videos/ui/UI-06-group-admin-switches-dealership.mp4) |
| UI-07 | Log out | Click "Log out"; reload | Back on the sign-in screen and still signed out after reload | Pass | [UI-07](videos/ui/UI-07-logout.mp4) |
| UI-08 | Auto-refresh | Choose Auto-refresh 5s; another user logs an action through the API; wait without reloading | "Aging, no action yet" drops by one and the "Updated" time changes on its own | Pass | [UI-08](videos/ui/UI-08-auto-refresh.mp4) |

### Recording the videos again

With the stack running on fresh data (`docker compose down -v && docker compose up --build -d --wait`):

```bash
npm install --no-save puppeteer            # once, anywhere on your machine
node scripts/record-ui-test-cases.js /tmp/ui-videos      # one .webm per case, prints PASS/FAIL
for f in /tmp/ui-videos/*.webm; do ffmpeg -i "$f" -c:v libx264 -crf 28 -pix_fmt yuv420p "${f%.webm}.mp4"; done
```

The terminal videos were recorded with a screen recorder while running the commands in the table at the top (Pint, PHPUnit on SQLite and on PostgreSQL, Vitest).
