"""Tracing: each request produces an HTTP server span with SQL child spans in one trace."""

import io
import json
import logging

import pytest
from fastapi.testclient import TestClient
from opentelemetry.sdk.trace.export.in_memory_span_exporter import InMemorySpanExporter

from app.config import Settings
from app.main import create_app
from app.models import Dealership, User, UserRole
from app.observability import JsonFormatter
from app.security import hash_password


@pytest.fixture
def traced(tmp_path):
    exporter = InMemorySpanExporter()
    settings = Settings(database_url=f"sqlite:///{tmp_path / 't.db'}", log_level="INFO")
    app = create_app(settings, span_exporter=exporter)
    with TestClient(app) as client:
        with app.state.session_factory() as s:
            s.add(Dealership(name="Traced Motors"))
            s.add(
                User(
                    email="t@test.example",
                    display_name="t",
                    password_hash=hash_password("pw", cost=2**10),
                    role=UserRole.GROUP_ADMIN,
                    is_active=True,
                    failed_login_count=0,
                )
            )
            s.commit()
        token = client.post(
            "/api/v1/auth/login", json={"email": "t@test.example", "password": "pw"}
        ).json()["access_token"]
        client.headers["Authorization"] = f"Bearer {token}"
        exporter.clear()
        yield client, exporter
    app.state.engine.dispose()


def test_request_produces_http_span_with_sql_children(traced):
    client, exporter = traced
    assert client.get("/api/v1/dealerships/1/summary").status_code == 200
    spans = exporter.get_finished_spans()
    server = [s for s in spans if s.kind.name == "SERVER"]
    sql = [s for s in spans if s.attributes.get("db.statement") or s.name.startswith("SELECT")]
    assert len(server) == 1
    assert server[0].attributes.get("http.route") == "/api/v1/dealerships/{dealership_id}/summary"
    assert sql, "expected SQL spans"
    assert {s.context.trace_id for s in sql} == {server[0].context.trace_id}


def test_health_and_metrics_are_not_traced(traced):
    client, exporter = traced
    client.get("/health/live")
    client.get("/metrics")
    assert not [s for s in exporter.get_finished_spans() if s.kind.name == "SERVER"]


def test_logs_carry_trace_id(traced):
    client, exporter = traced
    buf = io.StringIO()
    handler = logging.StreamHandler(buf)
    handler.setFormatter(JsonFormatter())
    logging.getLogger().addHandler(handler)
    try:
        client.get("/api/v1/dealerships/1/vehicles")
    finally:
        logging.getLogger().removeHandler(handler)
    lines = [json.loads(line) for line in buf.getvalue().splitlines() if line]
    access = [line for line in lines if line.get("route", "").endswith("/vehicles")]
    server = next(s for s in exporter.get_finished_spans() if s.kind.name == "SERVER")
    assert access and access[0]["trace_id"] == format(server.context.trace_id, "032x")
