# Load test results

Run on 2026-12-16 with `scripts/load_test.py` against the Docker stack (PostgreSQL 17, one API container with a single uvicorn worker). The load generator ran on the same 4-vCPU machine, so these are conservative numbers.

**Dataset:** 2 dealerships x 5,000 vehicles (`python -m app.seed --reset --vehicles 5000`); dealership 1 has 4,781 in stock, 2,221 of them aging.

## Single client (latency of one request)

Tracing on (Jaeger), 200 requests per scenario, concurrency 1.

| Scenario | Requests | Req/s | p50 ms | p95 ms | p99 ms | 5xx |
|---|---|---|---|---|---|---|
| List, default sort | 200 | 74 | 12.3 | 17.5 | 42.8 | 0 |
| List, make + age filter | 200 | 75 | 12.5 | 15.5 | 39.1 | 0 |
| Aging, no action yet | 200 | 69 | 13.4 | 17.5 | 38.1 | 0 |
| Summary | 200 | 78 | 11.6 | 15.8 | 40.4 | 0 |
| Log action (POST) | 200 | 101 | 9.1 | 12.4 | 35.3 | 0 |

## Under load (16 concurrent clients)

400 requests per scenario.

| Scenario | Tracing on: req/s, p95 ms | Tracing off: req/s, p95 ms |
|---|---|---|
| List, default sort | 99, 227 | 127, 185 |
| List, make + age filter | 98, 231 | 118, 200 |
| Aging, no action yet | 100, 218 | 125, 202 |
| Summary | 110, 266 | 142, 153 |
| Log action (POST) | 97, 242 | 114, 187 |

No errors in any run.

## What the numbers say

* **The database is not the bottleneck.** `EXPLAIN ANALYZE` of the aging-stock list query on this dataset: 0.2 ms execution, using the `(dealership_id, stocked_on)` index.
* **One Python worker is.** Every scenario saturates at about the same rate, whatever the query, which is the signature of a CPU-bound single process (JSON serialisation, validation, ORM mapping) and not of a slow query. Under 16 concurrent clients the p95 rises because requests queue for that worker.
* **Tracing costs roughly 15-25% throughput** at saturation with the batch exporter. That is normal for full SQL-level spans; production would sample (e.g. 10% of traces plus all errors).
* **Scaling path:** the service is stateless, so add replicas behind the load balancer (Kubernetes HPA on CPU). One worker per container keeps Prometheus metrics simple; multiple workers per container would need `prometheus_client` multiprocess mode. For a dealership-sized dataset (hundreds to low thousands of vehicles), one replica comfortably serves a busy showroom: 12 ms per request is well inside an interactive budget.
