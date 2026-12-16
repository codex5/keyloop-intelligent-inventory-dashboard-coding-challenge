"""Small, dependency-free load test for the read and write paths.

    python scripts/load_test.py --base-url http://localhost:8000 --requests 400 --concurrency 16

Seed a large dataset first to make it meaningful, e.g. in Docker:
    docker compose exec api python -m app.seed --reset --vehicles 5000
"""

import argparse
import json
import statistics
import time
import urllib.request
import uuid
from concurrent.futures import ThreadPoolExecutor

HEADERS: dict[str, str] = {}  # set to the bearer token after login


def call(url: str, method: str = "GET", body: dict | None = None) -> tuple[float, int]:
    data = json.dumps(body).encode() if body else None
    req = urllib.request.Request(url, data=data, method=method)
    req.add_header("Content-Type", "application/json")
    for k, v in HEADERS.items():
        req.add_header(k, v)
    if method == "POST":
        req.add_header("Idempotency-Key", uuid.uuid4().hex)
    start = time.perf_counter()
    try:
        with urllib.request.urlopen(req, timeout=10) as r:
            r.read()
            code = r.status
    except urllib.error.HTTPError as e:
        code = e.code
    return (time.perf_counter() - start) * 1000, code


def pct(values: list[float], p: float) -> float:
    return statistics.quantiles(values, n=100)[int(p) - 1]


def run(name: str, urls: list[tuple[str, str, dict | None]], concurrency: int) -> None:
    start = time.perf_counter()
    with ThreadPoolExecutor(concurrency) as pool:
        results = list(pool.map(lambda u: call(*u), urls))
    wall = time.perf_counter() - start
    lat = [r[0] for r in results]
    errors = sum(1 for r in results if r[1] >= 500)
    print(
        f"| {name} | {len(lat)} | {len(lat) / wall:.0f} | {pct(lat, 50):.1f} | "
        f"{pct(lat, 95):.1f} | {pct(lat, 99):.1f} | {errors} |"
    )


def main() -> None:
    ap = argparse.ArgumentParser()
    ap.add_argument("--base-url", default="http://localhost:8000")
    ap.add_argument("--dealership", type=int, default=1)
    ap.add_argument("--requests", type=int, default=400)
    ap.add_argument("--concurrency", type=int, default=16)
    ap.add_argument("--email", default="admin@group.example")
    ap.add_argument("--password", default="demo-password-123")
    a = ap.parse_args()
    login = urllib.request.Request(
        f"{a.base_url}/api/v1/auth/login",
        data=json.dumps({"email": a.email, "password": a.password}).encode(),
        headers={"Content-Type": "application/json"},
        method="POST",
    )
    token = json.load(urllib.request.urlopen(login))["access_token"]
    HEADERS["Authorization"] = f"Bearer {token}"

    def get(url: str) -> dict:
        return json.load(urllib.request.urlopen(urllib.request.Request(url, headers=HEADERS)))

    base = f"{a.base_url}/api/v1/dealerships/{a.dealership}"
    n = a.requests

    summary = get(f"{base}/summary")
    aging = get(f"{base}/aging-stock?page_size=100")["items"]
    print(
        f"Dataset: {summary['total_vehicles']} vehicles in stock, {summary['aging_vehicles']} aging"
    )
    print(f"{n} requests per scenario, concurrency {a.concurrency}\n")
    print("| Scenario | Requests | Req/s | p50 ms | p95 ms | p99 ms | 5xx |")
    print("|---|---|---|---|---|---|---|")
    makes = ["Ford", "BMW", "Kia", "Toyota", "Volkswagen"]
    run(
        "List, default sort",
        [(f"{base}/vehicles?page={i % 20 + 1}", "GET", None) for i in range(n)],
        a.concurrency,
    )
    run(
        "List, make + age filter",
        [
            (f"{base}/vehicles?make={makes[i % 5]}&min_age_days=30&max_age_days=180", "GET", None)
            for i in range(n)
        ],
        a.concurrency,
    )
    run(
        "Aging, no action yet",
        [(f"{base}/vehicles?aging=true&action_status=NONE", "GET", None)] * n,
        a.concurrency,
    )
    run("Summary", [(f"{base}/summary", "GET", None)] * n, a.concurrency)
    run(
        "Log action (POST)",
        [
            (
                f"{base}/vehicles/{aging[i % len(aging)]['id']}/actions",
                "POST",
                {"status": "UNDER_REVIEW"},
            )
            for i in range(n)
        ],
        a.concurrency,
    )


if __name__ == "__main__":
    main()
