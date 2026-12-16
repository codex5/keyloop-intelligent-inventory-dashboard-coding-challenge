from datetime import date, timedelta

import pytest
from fastapi.testclient import TestClient

from app.api.deps import get_today
from app.config import Settings
from app.main import create_app
from app.models import Dealership, Vehicle, VehicleStatus

TODAY = date(2026, 6, 30)


@pytest.fixture
def app(tmp_path):
    settings = Settings(database_url=f"sqlite:///{tmp_path / 'test.db'}", log_level="WARNING")
    application = create_app(settings)
    application.dependency_overrides[get_today] = lambda: TODAY
    return application


@pytest.fixture
def client(app):
    with TestClient(app) as c:  # runs lifespan -> creates tables
        yield c


@pytest.fixture
def db(app, client):
    with app.state.session_factory() as session:
        yield session


@pytest.fixture
def make_vehicle(db):
    """Create a vehicle `age` days old. Returns its id."""
    counter = {"n": 0}

    def _make(dealership_id: int, age: int, **overrides) -> int:
        counter["n"] += 1
        fields = {
            "dealership_id": dealership_id,
            "vin": f"TESTVIN{counter['n']:010d}",
            "make": "Ford",
            "model": "Focus",
            "year": 2022,
            "mileage": 10000,
            "list_price": 15000,
            "stocked_on": TODAY - timedelta(days=age),
            "status": VehicleStatus.AVAILABLE,
        }
        fields.update(overrides)
        v = Vehicle(**fields)
        db.add(v)
        db.commit()
        return v.id

    return _make


@pytest.fixture
def dealers(db):
    a, b = Dealership(name="Dealer A"), Dealership(name="Dealer B")
    db.add_all([a, b])
    db.commit()
    return a.id, b.id
