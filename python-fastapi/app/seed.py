"""Load deterministic demo data: two dealerships with stock spread from 0 to ~240 days old.

python -m app.seed            # adds data only if the database is empty (safe to re-run)
python -m app.seed --reset    # deletes all rows first, then reseeds

The schema must exist first: `alembic upgrade head` (or, on SQLite, let it be auto-created).
"""

import argparse
import random
from datetime import timedelta

from sqlalchemy import delete, func, inspect, make_url, select, text

from app import clock
from app.config import get_settings
from app.db import Base, make_engine, make_session_factory
from app.models import (
    ActionStatus,
    AuthSession,
    Dealership,
    User,
    UserRole,
    Vehicle,
    VehicleAction,
    VehicleStatus,
    user_dealerships,
)
from app.security import hash_password

CATALOGUE = {
    "Ford": ["Fiesta", "Focus", "Kuga", "Puma"],
    "Volkswagen": ["Golf", "Polo", "Tiguan", "ID.3"],
    "Toyota": ["Yaris", "Corolla", "RAV4"],
    "BMW": ["1 Series", "3 Series", "X1"],
    "Kia": ["Picanto", "Sportage", "Niro"],
}
COLOURS = ["Black", "White", "Silver", "Grey", "Blue", "Red"]
TRIMS = ["Base", "SE", "Sport", "Premium"]
# (email, display name, role, indexes into the seeded dealerships)
DEMO_USERS = [
    ("manager@northside.example", "Nia Northside", UserRole.MANAGER, [0]),
    ("manager@riverside.example", "Ravi Riverside", UserRole.MANAGER, [1]),
    ("admin@group.example", "Gwen Group", UserRole.GROUP_ADMIN, []),
]
VIN_CHARS = "ABCDEFGHJKLMNPRSTUVWXYZ0123456789"  # VINs never use I, O or Q


def _vin(rng: random.Random) -> str:
    return "".join(rng.choice(VIN_CHARS) for _ in range(17))


def seed(reset: bool = False, vehicles_per_dealer: int = 60) -> None:
    settings = get_settings()
    engine = make_engine(settings.database_url)
    if not inspect(engine).has_table("vehicles"):
        if settings.auto_create_schema:
            Base.metadata.create_all(engine)
        else:
            raise SystemExit("Schema missing: run `alembic upgrade head` first.")
    factory = make_session_factory(engine)
    rng = random.Random(42)
    today = clock.today()

    with factory() as s:
        if reset:
            if engine.dialect.name == "postgresql":
                # Restart ids too, so dealership 1 is always the first demo dealership.
                s.execute(
                    text(
                        "TRUNCATE auth_sessions, user_dealerships, users, vehicle_actions, "
                        "vehicles, dealerships RESTART IDENTITY"
                    )
                )
            else:
                s.execute(delete(user_dealerships))
                for table in (AuthSession, User, VehicleAction, Vehicle, Dealership):
                    s.execute(delete(table))
            s.commit()
        if s.scalar(select(func.count()).select_from(Dealership)):
            print("Database already has data; use --reset to start again.")
            return
        dealers = []
        for name in ["Northside Motors", "Riverside Auto Group"]:
            dealer = Dealership(name=name)
            s.add(dealer)
            s.flush()
            dealers.append(dealer)
            for _ in range(vehicles_per_dealer):
                make = rng.choice(list(CATALOGUE))
                year = rng.randint(2018, today.year)
                age = int(rng.triangular(0, 240, 45))
                v = Vehicle(
                    dealership_id=dealer.id,
                    vin=_vin(rng),
                    make=make,
                    model=rng.choice(CATALOGUE[make]),
                    year=year,
                    trim=rng.choice(TRIMS),
                    colour=rng.choice(COLOURS),
                    mileage=max(0, (today.year - year) * rng.randint(4000, 12000)),
                    list_price=rng.randrange(8000, 45000, 250),
                    stocked_on=today - timedelta(days=age),
                    status=rng.choices(
                        [VehicleStatus.AVAILABLE, VehicleStatus.RESERVED, VehicleStatus.SOLD],
                        weights=[85, 10, 5],
                    )[0],
                )
                s.add(v)
                s.flush()
                if age > settings.aging_threshold_days and rng.random() < 0.4:
                    s.add(
                        VehicleAction(
                            vehicle_id=v.id,
                            status=rng.choice(list(ActionStatus)),
                            note="Seeded example action",
                            created_by="seed@example.com",
                            created_at=clock.now() - timedelta(days=rng.randint(1, 10)),
                            days_in_stock_at_action=age - rng.randint(1, 10),
                        )
                    )
        pw = hash_password(settings.demo_password, cost=settings.password_hash_cost)
        for email, name, role, access in DEMO_USERS:
            s.add(
                User(
                    email=email,
                    display_name=name,
                    password_hash=pw,
                    role=role,
                    is_active=True,
                    failed_login_count=0,
                    dealerships=[dealers[i] for i in access],
                )
            )
        s.commit()
    print("Demo users (password from SI_DEMO_PASSWORD):")
    for email, _, role, access in DEMO_USERS:
        ids = [dealers[i].id for i in access] or "all"
        print(f"  {email:30} {role.value:12} dealerships {ids}")
    safe_url = make_url(settings.database_url).render_as_string(hide_password=True)
    print(f"Seeded 2 dealerships x {vehicles_per_dealer} vehicles into {safe_url}")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--reset", action="store_true")
    parser.add_argument("--vehicles", type=int, default=60)
    args = parser.parse_args()
    seed(reset=args.reset, vehicles_per_dealer=args.vehicles)
