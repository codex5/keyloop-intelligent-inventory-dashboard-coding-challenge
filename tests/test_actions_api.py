"""Requirement 3: log and persist a status / proposed action for each aging vehicle."""

import pytest


def post_action(client, dealer, vehicle, **body):
    payload = {"status": "PRICE_REDUCTION_PLANNED", "created_by": "manager@dealer.test"}
    payload.update(body)
    return client.post(f"/api/v1/dealerships/{dealer}/vehicles/{vehicle}/actions", json=payload)


def test_log_action_on_aging_vehicle_is_persisted(client, dealers, make_vehicle):
    a, _ = dealers
    v = make_vehicle(a, 120)
    r = post_action(client, a, v, note="  Drop by £500 this weekend  ")
    assert r.status_code == 201
    body = r.json()
    assert body["status"] == "PRICE_REDUCTION_PLANNED"
    assert body["note"] == "Drop by £500 this weekend"  # trimmed
    assert body["days_in_stock_at_action"] == 120

    history = client.get(f"/api/v1/dealerships/{a}/vehicles/{v}/actions").json()
    assert [h["id"] for h in history] == [body["id"]]
    vehicle = client.get(f"/api/v1/dealerships/{a}/vehicles/{v}").json()
    assert vehicle["current_action"]["id"] == body["id"]


def test_latest_action_becomes_current_and_history_is_kept(client, dealers, make_vehicle):
    a, _ = dealers
    v = make_vehicle(a, 120)
    first = post_action(client, a, v, status="UNDER_REVIEW").json()
    second = post_action(client, a, v, status="SEND_TO_AUCTION").json()
    history = client.get(f"/api/v1/dealerships/{a}/vehicles/{v}/actions").json()
    assert [h["id"] for h in history] == [second["id"], first["id"]]  # newest first
    listed = client.get(f"/api/v1/dealerships/{a}/aging-stock").json()["items"][0]
    assert listed["current_action"]["status"] == "SEND_TO_AUCTION"


def test_actions_survive_an_app_restart(app, client, dealers, make_vehicle):
    a, _ = dealers
    v = make_vehicle(a, 120)
    post_action(client, a, v)
    # A fresh session against the same database file proves the write was committed.
    with app.state.session_factory() as s:
        from app.models import VehicleAction

        assert s.query(VehicleAction).filter_by(vehicle_id=v).count() == 1


def test_cannot_log_action_for_non_aging_vehicle(client, dealers, make_vehicle):
    a, _ = dealers
    v = make_vehicle(a, 90)  # exactly at threshold: not aging
    r = post_action(client, a, v)
    assert r.status_code == 409
    assert "aging stock" in r.json()["detail"]


def test_cannot_log_action_for_sold_vehicle(client, dealers, make_vehicle):
    a, _ = dealers
    v = make_vehicle(a, 200, status="SOLD")
    assert post_action(client, a, v).status_code == 409


def test_cannot_log_action_on_another_dealers_vehicle(client, dealers, make_vehicle):
    a, b = dealers
    v = make_vehicle(a, 200)
    assert post_action(client, b, v).status_code == 404


@pytest.mark.parametrize(
    "body",
    [
        {"status": "MAKE_IT_DISAPPEAR"},
        {"created_by": "   "},
        {"note": "x" * 2001},
    ],
)
def test_invalid_action_payloads_are_rejected(client, dealers, make_vehicle, body):
    a, _ = dealers
    v = make_vehicle(a, 200)
    assert post_action(client, a, v, **body).status_code == 422


def test_filter_by_current_action_status(client, dealers, make_vehicle):
    a, _ = dealers
    untouched = make_vehicle(a, 150)
    reduced = make_vehicle(a, 140)
    auctioned = make_vehicle(a, 130)
    post_action(client, a, reduced, status="PRICE_REDUCTION_PLANNED")
    post_action(client, a, auctioned, status="PRICE_REDUCTION_PLANNED")
    post_action(client, a, auctioned, status="SEND_TO_AUCTION")  # latest wins

    def q(status):
        r = client.get(
            f"/api/v1/dealerships/{a}/vehicles", params={"aging": True, "action_status": status}
        )
        return [v["id"] for v in r.json()["items"]]

    assert q("NONE") == [untouched]
    assert q("PRICE_REDUCTION_PLANNED") == [reduced]
    assert q("SEND_TO_AUCTION") == [auctioned]


def test_summary_counts_aging_stock_and_open_work(client, dealers, make_vehicle):
    a, _ = dealers
    make_vehicle(a, 10, list_price=10000)
    v1 = make_vehicle(a, 100, list_price=20000)
    make_vehicle(a, 200, list_price=30000)
    make_vehicle(a, 300, list_price=99999, status="SOLD")  # excluded
    post_action(client, a, v1, status="PROMOTION_PLANNED")

    s = client.get(f"/api/v1/dealerships/{a}/summary").json()
    assert s["total_vehicles"] == 3
    assert s["total_stock_value"] == 60000
    assert s["aging_vehicles"] == 2
    assert s["aging_stock_value"] == 50000
    assert s["aging_without_action"] == 1
    assert s["oldest_days_in_stock"] == 200
    assert s["actions_by_status"] == {"PROMOTION_PLANNED": 1, "NONE": 1}


def test_action_timestamps_are_timezone_aware_when_read_back(client, dealers, make_vehicle):
    a, _ = dealers
    v = make_vehicle(a, 120)
    post_action(client, a, v)
    stored = client.get(f"/api/v1/dealerships/{a}/vehicles/{v}/actions").json()[0]
    assert stored["created_at"].endswith(("Z", "+00:00"))


# -- retry safety (Idempotency-Key) ---------------------------------------------------


def post_with_key(client, dealer, vehicle, key, **body):
    payload = {"status": "PRICE_REDUCTION_PLANNED", "created_by": "manager@dealer.test"}
    payload.update(body)
    return client.post(
        f"/api/v1/dealerships/{dealer}/vehicles/{vehicle}/actions",
        json=payload,
        headers={"Idempotency-Key": key},
    )


def test_retry_with_same_idempotency_key_does_not_duplicate(client, dealers, make_vehicle):
    a, _ = dealers
    v = make_vehicle(a, 120)
    first = post_with_key(client, a, v, "req-1")
    retry = post_with_key(client, a, v, "req-1")
    assert first.status_code == 201
    assert retry.status_code == 200
    assert retry.headers["idempotent-replayed"] == "true"
    assert retry.json()["id"] == first.json()["id"]
    assert len(client.get(f"/api/v1/dealerships/{a}/vehicles/{v}/actions").json()) == 1


def test_reusing_a_key_for_a_different_action_is_rejected(client, dealers, make_vehicle):
    a, _ = dealers
    v = make_vehicle(a, 120)
    post_with_key(client, a, v, "req-1")
    r = post_with_key(client, a, v, "req-1", status="SEND_TO_AUCTION")
    assert r.status_code == 422
    assert "Idempotency-Key" in r.json()["detail"]


def test_same_key_on_different_vehicles_is_independent(client, dealers, make_vehicle):
    a, _ = dealers
    v1, v2 = make_vehicle(a, 120), make_vehicle(a, 130)
    assert post_with_key(client, a, v1, "req-1").status_code == 201
    assert post_with_key(client, a, v2, "req-1").status_code == 201


def test_replay_still_succeeds_after_vehicle_is_sold(client, db, dealers, make_vehicle):
    from app.models import Vehicle, VehicleStatus

    a, _ = dealers
    v = make_vehicle(a, 120)
    first = post_with_key(client, a, v, "req-1").json()
    db.get(Vehicle, v).status = VehicleStatus.SOLD
    db.commit()
    retry = post_with_key(client, a, v, "req-1")
    assert retry.status_code == 200 and retry.json()["id"] == first["id"]


def test_concurrent_duplicate_insert_is_resolved_as_replay(
    client, dealers, make_vehicle, monkeypatch
):
    """Simulate losing the race: the key check finds nothing, but the insert collides."""
    from app.repository import InventoryRepository

    a, _ = dealers
    v = make_vehicle(a, 120)
    first = post_with_key(client, a, v, "race").json()
    original = InventoryRepository.find_action_by_key
    calls = {"n": 0}

    def miss_once(self, vehicle_id, key):
        calls["n"] += 1
        return None if calls["n"] == 1 else original(self, vehicle_id, key)

    monkeypatch.setattr(InventoryRepository, "find_action_by_key", miss_once)
    r = post_with_key(client, a, v, "race")
    assert r.status_code == 200 and r.json()["id"] == first["id"]
    assert len(client.get(f"/api/v1/dealerships/{a}/vehicles/{v}/actions").json()) == 1


def test_actions_without_a_key_are_not_deduplicated(client, dealers, make_vehicle):
    a, _ = dealers
    v = make_vehicle(a, 120)
    assert post_action(client, a, v).status_code == 201
    assert post_action(client, a, v).status_code == 201
