"""Login, logout, token checks, lockout, and dealership-level access control."""

from datetime import timedelta

import pytest

from app import clock
from app.models import AuthSession, User, UserRole

LOGIN = "/api/v1/auth/login"


def login_resp(c, email, password):
    return c.post(LOGIN, json={"email": email, "password": password})


# -- login --------------------------------------------------------------------------


def test_login_returns_token_user_and_expiry(anon_client, make_user, dealers):
    a, _ = dealers
    email, pw = make_user("nia@test.example", UserRole.MANAGER, (a,))
    r = login_resp(anon_client, "  NIA@test.example ", pw)  # email is trimmed, case-insensitive
    assert r.status_code == 200
    body = r.json()
    assert body["token_type"] == "bearer" and len(body["access_token"]) >= 40
    assert body["user"]["email"] == email
    assert body["user"]["role"] == "MANAGER"
    assert body["user"]["dealership_ids"] == [a]
    assert body["expires_at"]


def test_wrong_password_and_unknown_email_get_the_same_answer(anon_client, make_user):
    email, _ = make_user()
    wrong_pw = login_resp(anon_client, email, "nope")
    unknown = login_resp(anon_client, "nobody@test.example", "nope")
    assert wrong_pw.status_code == unknown.status_code == 401
    assert wrong_pw.json()["detail"] == unknown.json()["detail"]


def test_inactive_user_cannot_log_in(anon_client, make_user):
    email, pw = make_user(active=False)
    assert login_resp(anon_client, email, pw).status_code == 401


def test_token_is_stored_only_as_a_hash(anon_client, make_user, db):
    email, pw = make_user()
    token = login_resp(anon_client, email, pw).json()["access_token"]
    stored = db.query(AuthSession).one().token_hash
    assert token not in stored and len(stored) == 64


def test_password_is_stored_hashed(make_user, db):
    email, pw = make_user()
    assert pw not in db.query(User).filter_by(email=email).one().password_hash


def test_account_locks_after_repeated_failures(anon_client, make_user, db):
    email, pw = make_user()
    for _ in range(5):
        assert login_resp(anon_client, email, "wrong").status_code == 401
    # Even the right password is refused while locked.
    r = login_resp(anon_client, email, pw)
    assert r.status_code == 423
    # Once the lock expires the right password works again and the counter resets.
    user = db.query(User).filter_by(email=email).one()
    user.locked_until = clock.now() - timedelta(seconds=1)
    db.commit()
    assert login_resp(anon_client, email, pw).status_code == 200


def test_successful_login_resets_failure_count(anon_client, make_user, db):
    email, pw = make_user()
    for _ in range(4):
        login_resp(anon_client, email, "wrong")
    assert login_resp(anon_client, email, pw).status_code == 200
    db.expire_all()
    assert db.query(User).filter_by(email=email).one().failed_login_count == 0


@pytest.mark.parametrize("body", [{"email": "a@b.c"}, {"password": "x"}, {}])
def test_login_payload_is_validated(anon_client, body):
    assert anon_client.post(LOGIN, json=body).status_code == 422


# -- tokens on API calls ---------------------------------------------------------------


@pytest.mark.parametrize(
    "path",
    [
        "/api/v1/dealerships",
        "/api/v1/dealerships/1/vehicles",
        "/api/v1/dealerships/1/aging-stock",
        "/api/v1/dealerships/1/summary",
        "/api/v1/dealerships/1/facets",
        "/api/v1/dealerships/1/vehicles/1",
        "/api/v1/dealerships/1/vehicles/1/actions",
        "/api/v1/auth/me",
    ],
)
def test_every_api_endpoint_requires_a_token(anon_client, path):
    r = anon_client.get(path)
    assert r.status_code == 401
    assert r.headers["www-authenticate"] == "Bearer"
    assert r.headers["content-type"].startswith("application/problem+json")


def test_posting_an_action_requires_a_token(anon_client, dealers, make_vehicle):
    a, _ = dealers
    v = make_vehicle(a, 120)
    r = anon_client.post(
        f"/api/v1/dealerships/{a}/vehicles/{v}/actions", json={"status": "WHOLESALE"}
    )
    assert r.status_code == 401


@pytest.mark.parametrize("header", ["Bearer not-a-real-token", "Basic dXNlcjpwYXNz", "Bearer"])
def test_bad_tokens_are_rejected(anon_client, header):
    r = anon_client.get("/api/v1/dealerships", headers={"Authorization": header})
    assert r.status_code == 401


def test_expired_token_is_rejected(client, db):
    assert client.get("/api/v1/auth/me").status_code == 200
    sess = db.query(AuthSession).one()
    sess.expires_at = clock.now() - timedelta(seconds=1)
    db.commit()
    assert client.get("/api/v1/auth/me").status_code == 401


def test_public_endpoints_stay_open(anon_client):
    for path in ("/health/live", "/health/ready", "/metrics", "/openapi.json", "/"):
        assert anon_client.get(path).status_code == 200, path


# -- logout --------------------------------------------------------------------------------


def test_logout_revokes_only_that_token(make_user, login):
    email, _ = make_user()
    laptop, phone = login(email), login(email)
    assert laptop.post("/api/v1/auth/logout").status_code == 204
    assert laptop.get("/api/v1/auth/me").status_code == 401
    assert laptop.post("/api/v1/auth/logout").status_code == 401  # already logged out
    assert phone.get("/api/v1/auth/me").status_code == 200  # other session unaffected


def test_logout_requires_a_token(anon_client):
    assert anon_client.post("/api/v1/auth/logout").status_code == 401


# -- who am I and dealership access ---------------------------------------------------


def test_me_describes_the_signed_in_user(make_user, login, dealers):
    _, b = dealers
    email, _ = make_user("ravi@test.example", UserRole.MANAGER, (b,))
    me = login(email).get("/api/v1/auth/me").json()
    assert me["email"] == email and me["dealership_ids"] == [b]


def test_group_admin_sees_every_dealership(client, dealers):
    assert [d["id"] for d in client.get("/api/v1/dealerships").json()] == list(dealers)
    assert client.get("/api/v1/auth/me").json()["dealership_ids"] == list(dealers)


def test_manager_sees_only_their_dealership(make_user, login, dealers, make_vehicle):
    a, b = dealers
    mine = make_vehicle(a, 120)
    theirs = make_vehicle(b, 120)
    email, _ = make_user("nia@test.example", UserRole.MANAGER, (a,))
    c = login(email)
    assert [d["id"] for d in c.get("/api/v1/dealerships").json()] == [a]
    assert c.get(f"/api/v1/dealerships/{a}/vehicles").json()["total"] == 1
    # Another dealership looks exactly like one that does not exist.
    for path in (
        f"/api/v1/dealerships/{b}/vehicles",
        f"/api/v1/dealerships/{b}/summary",
        f"/api/v1/dealerships/{b}/vehicles/{theirs}",
    ):
        r = c.get(path)
        assert r.status_code == 404, path
        assert r.json()["detail"] == f"Dealership {b} does not exist."
    r = c.post(f"/api/v1/dealerships/{b}/vehicles/{theirs}/actions", json={"status": "WHOLESALE"})
    assert r.status_code == 404
    r = c.post(f"/api/v1/dealerships/{a}/vehicles/{mine}/actions", json={"status": "WHOLESALE"})
    assert r.status_code == 201


def test_action_records_the_signed_in_user(make_user, login, dealers, make_vehicle):
    a, _ = dealers
    v = make_vehicle(a, 120)
    email, _ = make_user("nia@test.example", UserRole.MANAGER, (a,))
    r = login(email).post(
        f"/api/v1/dealerships/{a}/vehicles/{v}/actions", json={"status": "WHOLESALE"}
    )
    assert r.json()["created_by"] == email


def test_access_log_records_user_id(client, caplog):
    import logging

    with caplog.at_level(logging.INFO, logger="app.access"):
        client.get("/api/v1/dealerships")
    rec = next(r for r in caplog.records if r.name == "app.access")
    assert rec.user_id is not None
