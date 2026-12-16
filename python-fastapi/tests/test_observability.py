def test_request_id_is_generated_and_echoed(client):
    r = client.get("/health/live")
    assert len(r.headers["x-request-id"]) == 32
    r = client.get("/health/live", headers={"X-Request-ID": "abc-123"})
    assert r.headers["x-request-id"] == "abc-123"


def test_readiness_checks_the_database(client):
    assert client.get("/health/ready").json() == {"status": "ok"}


def test_metrics_use_route_templates_not_raw_paths(client, dealers):
    a, _ = dealers
    client.get(f"/api/v1/dealerships/{a}/vehicles")
    text = client.get("/metrics").text
    assert 'route="/api/v1/dealerships/{dealership_id}/vehicles"' in text
    assert "inventory_actions_logged_total" in text


def test_openapi_contract_is_published(client):
    paths = client.get("/openapi.json").json()["paths"]
    assert "/api/v1/dealerships/{dealership_id}/vehicles/{vehicle_id}/actions" in paths
