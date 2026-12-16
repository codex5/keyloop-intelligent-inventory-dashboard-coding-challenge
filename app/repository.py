"""Data access. All queries are scoped by dealership so one dealer never sees another's stock."""

from dataclasses import dataclass
from datetime import date

from sqlalchemy import Select, and_, case, func, select
from sqlalchemy.exc import IntegrityError
from sqlalchemy.orm import Session, aliased

from app.domain import aging
from app.models import ActionStatus, Dealership, Vehicle, VehicleAction, VehicleStatus
from app.schemas import SortOrder

NO_ACTION = "NONE"


@dataclass(frozen=True)
class VehicleFilter:
    make: str | None = None
    model: str | None = None
    min_age_days: int | None = None
    max_age_days: int | None = None
    aging_only: bool = False
    action_status: str | None = None  # an ActionStatus value, or NONE for "nothing logged"
    status: VehicleStatus | None = None
    include_sold: bool = False


def _latest_action_subquery():
    """vehicle_id -> id of its most recent action (ids are monotonically increasing)."""
    return (
        select(VehicleAction.vehicle_id, func.max(VehicleAction.id).label("action_id"))
        .group_by(VehicleAction.vehicle_id)
        .subquery("latest")
    )


class InventoryRepository:
    def __init__(self, session: Session):
        self.session = session

    # -- dealerships -----------------------------------------------------------------
    def list_dealerships(self) -> list[Dealership]:
        return list(self.session.scalars(select(Dealership).order_by(Dealership.id)))

    def get_dealership(self, dealership_id: int) -> Dealership | None:
        return self.session.get(Dealership, dealership_id)

    # -- vehicles --------------------------------------------------------------------
    def _filtered(
        self,
        dealership_id: int,
        f: VehicleFilter,
        today: date,
        threshold: int,
    ) -> Select:
        latest = _latest_action_subquery()
        current = aliased(VehicleAction, name="current_action")
        stmt = (
            select(Vehicle, current)
            .outerjoin(latest, latest.c.vehicle_id == Vehicle.id)
            .outerjoin(current, current.id == latest.c.action_id)
            .where(Vehicle.dealership_id == dealership_id)
        )
        if f.status is not None:
            stmt = stmt.where(Vehicle.status == f.status)
        elif not f.include_sold:
            stmt = stmt.where(Vehicle.status != VehicleStatus.SOLD)
        if f.make:
            stmt = stmt.where(func.lower(Vehicle.make) == f.make.strip().lower())
        if f.model:
            stmt = stmt.where(func.lower(Vehicle.model) == f.model.strip().lower())
        # Age filters are translated into date ranges so they can use the index.
        if f.min_age_days is not None:
            stmt = stmt.where(
                Vehicle.stocked_on <= aging.stocked_on_or_before_for_min_age(f.min_age_days, today)
            )
        if f.max_age_days is not None:
            stmt = stmt.where(
                Vehicle.stocked_on >= aging.stocked_on_or_after_for_max_age(f.max_age_days, today)
            )
        if f.aging_only:
            stmt = stmt.where(Vehicle.stocked_on < aging.aging_cutoff(today, threshold))
        if f.action_status == NO_ACTION:
            stmt = stmt.where(current.id.is_(None))
        elif f.action_status:
            stmt = stmt.where(current.status == ActionStatus(f.action_status))
        return stmt

    def search_vehicles(
        self,
        dealership_id: int,
        f: VehicleFilter,
        today: date,
        threshold: int,
        sort: SortOrder,
        page: int,
        page_size: int,
    ) -> tuple[list[tuple[Vehicle, VehicleAction | None]], int]:
        base = self._filtered(dealership_id, f, today, threshold)
        total = self.session.scalar(select(func.count()).select_from(base.subquery())) or 0
        order = {
            SortOrder.AGE_DESC: (Vehicle.stocked_on.asc(), Vehicle.id.asc()),
            SortOrder.AGE_ASC: (Vehicle.stocked_on.desc(), Vehicle.id.desc()),
            SortOrder.PRICE_DESC: (Vehicle.list_price.desc(), Vehicle.id.asc()),
            SortOrder.PRICE_ASC: (Vehicle.list_price.asc(), Vehicle.id.asc()),
        }[sort]
        rows = self.session.execute(
            base.order_by(*order).offset((page - 1) * page_size).limit(page_size)
        ).all()
        return [(r[0], r[1]) for r in rows], total

    def get_vehicle(self, dealership_id: int, vehicle_id: int) -> Vehicle | None:
        return self.session.scalar(
            select(Vehicle).where(
                and_(Vehicle.id == vehicle_id, Vehicle.dealership_id == dealership_id)
            )
        )

    def latest_action(self, vehicle_id: int) -> VehicleAction | None:
        return self.session.scalar(
            select(VehicleAction)
            .where(VehicleAction.vehicle_id == vehicle_id)
            .order_by(VehicleAction.id.desc())
            .limit(1)
        )

    def list_actions(self, vehicle_id: int) -> list[VehicleAction]:
        return list(
            self.session.scalars(
                select(VehicleAction)
                .where(VehicleAction.vehicle_id == vehicle_id)
                .order_by(VehicleAction.id.desc())
            )
        )

    def add_action(self, action: VehicleAction) -> VehicleAction | None:
        """Insert an action. Returns None if a concurrent request already inserted one with
        the same idempotency key (unique constraint), leaving the transaction usable."""
        try:
            with self.session.begin_nested():  # SAVEPOINT, so only this insert rolls back
                self.session.add(action)
                self.session.flush()
        except IntegrityError:
            if action.idempotency_key is None:
                raise
            return None
        return action

    def find_action_by_key(self, vehicle_id: int, key: str) -> VehicleAction | None:
        return self.session.scalar(
            select(VehicleAction).where(
                VehicleAction.vehicle_id == vehicle_id, VehicleAction.idempotency_key == key
            )
        )

    def facets(self, dealership_id: int) -> list[tuple[str, str, int]]:
        rows = self.session.execute(
            select(Vehicle.make, Vehicle.model, func.count())
            .where(Vehicle.dealership_id == dealership_id, Vehicle.status != VehicleStatus.SOLD)
            .group_by(Vehicle.make, Vehicle.model)
            .order_by(Vehicle.make, Vehicle.model)
        ).all()
        return [(r[0], r[1], r[2]) for r in rows]

    def summary_numbers(self, dealership_id: int, today: date, threshold: int) -> dict:
        cutoff = aging.aging_cutoff(today, threshold)
        is_aging = Vehicle.stocked_on < cutoff
        row = self.session.execute(
            select(
                func.count(),
                func.coalesce(func.sum(Vehicle.list_price), 0),
                func.coalesce(func.sum(case((is_aging, 1), else_=0)), 0),
                func.coalesce(func.sum(case((is_aging, Vehicle.list_price), else_=0)), 0),
                func.min(Vehicle.stocked_on),
            ).where(Vehicle.dealership_id == dealership_id, Vehicle.status != VehicleStatus.SOLD)
        ).one()

        latest = _latest_action_subquery()
        current = aliased(VehicleAction)
        by_status = self.session.execute(
            select(current.status, func.count())
            .select_from(Vehicle)
            .outerjoin(latest, latest.c.vehicle_id == Vehicle.id)
            .outerjoin(current, current.id == latest.c.action_id)
            .where(
                Vehicle.dealership_id == dealership_id,
                Vehicle.status != VehicleStatus.SOLD,
                is_aging,
            )
            .group_by(current.status)
        ).all()
        return {
            "total": row[0],
            "total_value": int(row[1]),
            "aging": int(row[2]),
            "aging_value": int(row[3]),
            "oldest_stocked_on": row[4],
            "by_status": {(s.value if s else NO_ACTION): c for s, c in by_status},
        }
