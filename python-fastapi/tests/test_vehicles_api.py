"""Requirement 1 (filterable inventory) and requirement 2 (aging stock identified)."""


def ids(resp):
    return [v["id"] for v in resp.json()["items"]]


def test_lists_only_the_requested_dealerships_stock(client, dealers, make_vehicle):
    a, b = dealers
    mine = make_vehicle(a, 10)
    make_vehicle(b, 10)
    r = client.get(f"/api/v1/dealerships/{a}/vehicles")
    assert r.status_code == 200
    assert ids(r) == [mine]
    assert r.json()["total"] == 1


def test_unknown_dealership_is_404_problem_json(client):
    r = client.get("/api/v1/dealerships/999/vehicles")
    assert r.status_code == 404
    assert r.headers["content-type"].startswith("application/problem+json")
    assert r.json()["title"] == "Not found"
    assert r.json()["request_id"]


def test_each_vehicle_reports_days_in_stock_and_aging_flag(client, dealers, make_vehicle):
    a, _ = dealers
    fresh = make_vehicle(a, 90)
    old = make_vehicle(a, 91)
    items = {v["id"]: v for v in client.get(f"/api/v1/dealerships/{a}/vehicles").json()["items"]}
    assert items[fresh]["days_in_stock"] == 90 and items[fresh]["is_aging"] is False
    assert items[old]["days_in_stock"] == 91 and items[old]["is_aging"] is True


def test_default_sort_puts_oldest_stock_first(client, dealers, make_vehicle):
    a, _ = dealers
    v10, v200, v50 = make_vehicle(a, 10), make_vehicle(a, 200), make_vehicle(a, 50)
    assert ids(client.get(f"/api/v1/dealerships/{a}/vehicles")) == [v200, v50, v10]
    r = client.get(f"/api/v1/dealerships/{a}/vehicles", params={"sort": "age_asc"})
    assert ids(r) == [v10, v50, v200]


def test_filter_by_make_and_model_is_case_insensitive(client, dealers, make_vehicle):
    a, _ = dealers
    focus = make_vehicle(a, 5, make="Ford", model="Focus")
    make_vehicle(a, 5, make="Ford", model="Kuga")
    make_vehicle(a, 5, make="Kia", model="Niro")
    r = client.get(f"/api/v1/dealerships/{a}/vehicles", params={"make": "ford", "model": "FOCUS"})
    assert ids(r) == [focus]
    r = client.get(f"/api/v1/dealerships/{a}/vehicles", params={"make": "Ford"})
    assert r.json()["total"] == 2


def test_filter_by_age_range_is_inclusive(client, dealers, make_vehicle):
    a, _ = dealers
    _v29, v30, v60, _v61 = (make_vehicle(a, d) for d in (29, 30, 60, 61))
    r = client.get(
        f"/api/v1/dealerships/{a}/vehicles", params={"min_age_days": 30, "max_age_days": 60}
    )
    assert sorted(ids(r)) == sorted([v30, v60])


def test_aging_filter_and_aging_stock_endpoint(client, dealers, make_vehicle):
    a, _ = dealers
    make_vehicle(a, 90)
    old1, old2 = make_vehicle(a, 91), make_vehicle(a, 150)
    r = client.get(f"/api/v1/dealerships/{a}/vehicles", params={"aging": "true"})
    assert ids(r) == [old2, old1]
    r = client.get(f"/api/v1/dealerships/{a}/aging-stock")
    assert ids(r) == [old2, old1]
    assert r.json()["aging_threshold_days"] == 90


def test_sold_vehicles_are_hidden_unless_requested(client, dealers, make_vehicle):
    a, _ = dealers
    live = make_vehicle(a, 10)
    sold = make_vehicle(a, 10, status="SOLD")
    assert ids(client.get(f"/api/v1/dealerships/{a}/vehicles")) == [live]
    r = client.get(f"/api/v1/dealerships/{a}/vehicles", params={"include_sold": "true"})
    assert sorted(ids(r)) == sorted([live, sold])
    r = client.get(f"/api/v1/dealerships/{a}/vehicles", params={"vehicle_status": "SOLD"})
    assert ids(r) == [sold]


def test_pagination(client, dealers, make_vehicle):
    a, _ = dealers
    created = [make_vehicle(a, 100 - i) for i in range(5)]  # oldest first already
    p1 = client.get(f"/api/v1/dealerships/{a}/vehicles", params={"page_size": 2})
    p3 = client.get(f"/api/v1/dealerships/{a}/vehicles", params={"page_size": 2, "page": 3})
    assert ids(p1) == created[:2] and ids(p3) == created[4:]
    assert p1.json()["total"] == 5


def test_invalid_query_parameters_are_rejected(client, dealers):
    a, _ = dealers
    for params in ({"page": 0}, {"page_size": 1000}, {"min_age_days": -1}, {"sort": "nope"}):
        assert client.get(f"/api/v1/dealerships/{a}/vehicles", params=params).status_code == 422


def test_get_single_vehicle_is_scoped_to_dealership(client, dealers, make_vehicle):
    a, b = dealers
    v = make_vehicle(a, 100)
    assert client.get(f"/api/v1/dealerships/{a}/vehicles/{v}").json()["is_aging"] is True
    assert client.get(f"/api/v1/dealerships/{b}/vehicles/{v}").status_code == 404


def test_facets_group_models_by_make(client, dealers, make_vehicle):
    a, _ = dealers
    make_vehicle(a, 1, make="Ford", model="Kuga")
    make_vehicle(a, 1, make="Ford", model="Focus")
    make_vehicle(a, 1, make="Ford", model="Focus")
    make_vehicle(a, 1, make="Kia", model="Niro")
    r = client.get(f"/api/v1/dealerships/{a}/facets").json()
    assert r == [
        {"make": "Ford", "models": ["Focus", "Kuga"], "count": 3},
        {"make": "Kia", "models": ["Niro"], "count": 1},
    ]
