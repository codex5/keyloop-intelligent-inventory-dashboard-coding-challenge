"""Use cases. Business rules live here; routes stay thin and the repository stays dumb."""

import logging
from datetime import date

from app import clock
from app.auth import CurrentUser
from app.domain import aging
from app.errors import Conflict, IdempotencyMismatch, NotFound
from app.models import Dealership, Vehicle, VehicleAction, VehicleStatus
from app.observability import ACTIONS_LOGGED
from app.repository import NO_ACTION, InventoryRepository, VehicleFilter
from app.schemas import (
    ActionCreate,
    ActionOut,
    InventorySummary,
    MakeFacet,
    SortOrder,
    VehicleOut,
    VehiclePage,
)

log = logging.getLogger("app.inventory")


class InventoryService:
    def __init__(
        self, repo: InventoryRepository, today: date, threshold_days: int, user: CurrentUser
    ):
        self.repo = repo
        self.today = today
        self.threshold = threshold_days
        self.user = user

    # -- helpers ---------------------------------------------------------------------
    def _require_dealership(self, dealership_id: int) -> None:
        # A dealership the user may not see is reported exactly like one that does not
        # exist, so the API never confirms which dealership ids are real.
        if not self.user.can_see(dealership_id) or self.repo.get_dealership(dealership_id) is None:
            raise NotFound(f"Dealership {dealership_id} does not exist.")

    def _require_vehicle(self, dealership_id: int, vehicle_id: int) -> Vehicle:
        self._require_dealership(dealership_id)
        vehicle = self.repo.get_vehicle(dealership_id, vehicle_id)
        if vehicle is None:
            raise NotFound(f"Vehicle {vehicle_id} is not in dealership {dealership_id}.")
        return vehicle

    def _to_out(self, v: Vehicle, current: VehicleAction | None) -> VehicleOut:
        return VehicleOut(
            id=v.id,
            dealership_id=v.dealership_id,
            vin=v.vin,
            make=v.make,
            model=v.model,
            year=v.year,
            trim=v.trim,
            colour=v.colour,
            mileage=v.mileage,
            list_price=v.list_price,
            stocked_on=v.stocked_on,
            status=v.status,
            days_in_stock=aging.days_in_stock(v.stocked_on, self.today),
            is_aging=aging.is_aging(v.stocked_on, self.today, self.threshold),
            current_action=ActionOut.model_validate(current) if current else None,
        )

    # -- queries ---------------------------------------------------------------------
    def list_dealerships(self) -> list[Dealership]:
        return [d for d in self.repo.list_dealerships() if self.user.can_see(d.id)]

    def search(
        self,
        dealership_id: int,
        f: VehicleFilter,
        sort: SortOrder,
        page: int,
        page_size: int,
    ) -> VehiclePage:
        self._require_dealership(dealership_id)
        rows, total = self.repo.search_vehicles(
            dealership_id, f, self.today, self.threshold, sort, page, page_size
        )
        return VehiclePage(
            items=[self._to_out(v, a) for v, a in rows],
            total=total,
            page=page,
            page_size=page_size,
            aging_threshold_days=self.threshold,
        )

    def get_vehicle(self, dealership_id: int, vehicle_id: int) -> VehicleOut:
        v = self._require_vehicle(dealership_id, vehicle_id)
        return self._to_out(v, self.repo.latest_action(v.id))

    def facets(self, dealership_id: int) -> list[MakeFacet]:
        self._require_dealership(dealership_id)
        grouped: dict[str, MakeFacet] = {}
        for make, model, count in self.repo.facets(dealership_id):
            facet = grouped.setdefault(make, MakeFacet(make=make, models=[], count=0))
            facet.models.append(model)
            facet.count += count
        return list(grouped.values())

    def summary(self, dealership_id: int) -> InventorySummary:
        self._require_dealership(dealership_id)
        n = self.repo.summary_numbers(dealership_id, self.today, self.threshold)
        oldest = n["oldest_stocked_on"]
        return InventorySummary(
            dealership_id=dealership_id,
            as_of=self.today,
            aging_threshold_days=self.threshold,
            total_vehicles=n["total"],
            total_stock_value=n["total_value"],
            aging_vehicles=n["aging"],
            aging_stock_value=n["aging_value"],
            aging_without_action=n["by_status"].get(NO_ACTION, 0),
            oldest_days_in_stock=aging.days_in_stock(oldest, self.today) if oldest else None,
            actions_by_status=n["by_status"],
        )

    # -- commands --------------------------------------------------------------------
    def list_actions(self, dealership_id: int, vehicle_id: int) -> list[ActionOut]:
        v = self._require_vehicle(dealership_id, vehicle_id)
        return [ActionOut.model_validate(a) for a in self.repo.list_actions(v.id)]

    @staticmethod
    def _same_request(existing: VehicleAction, cmd: ActionCreate) -> bool:
        return (existing.status, existing.note) == (cmd.status, cmd.note or None)

    def _replay(self, existing: VehicleAction, cmd: ActionCreate, key: str) -> ActionOut:
        if not self._same_request(existing, cmd):
            raise IdempotencyMismatch(
                f"Idempotency-Key '{key}' was already used for a different action on this "
                "vehicle. Use a new key for a new action."
            )
        log.info("idempotent replay", extra={"action_id": existing.id, "idempotency_key": key})
        return ActionOut.model_validate(existing)

    def log_action(
        self,
        dealership_id: int,
        vehicle_id: int,
        cmd: ActionCreate,
        idempotency_key: str | None = None,
    ) -> tuple[ActionOut, bool]:
        """Log an action. Returns (action, created). created is False for a replayed
        request with an Idempotency-Key that was already processed."""
        v = self._require_vehicle(dealership_id, vehicle_id)
        # A replay returns the original result even if the vehicle has since changed
        # (sold, say): the client is asking "did my earlier request succeed?".
        if idempotency_key:
            existing = self.repo.find_action_by_key(v.id, idempotency_key)
            if existing:
                return self._replay(existing, cmd, idempotency_key), False
        if v.status == VehicleStatus.SOLD:
            raise Conflict(f"Vehicle {vehicle_id} is sold; actions can no longer be logged.")
        if not aging.is_aging(v.stocked_on, self.today, self.threshold):
            raise Conflict(
                f"Vehicle {vehicle_id} has been in stock "
                f"{aging.days_in_stock(v.stocked_on, self.today)} days; actions can only be "
                f"logged for aging stock (> {self.threshold} days)."
            )
        action = self.repo.add_action(
            VehicleAction(
                vehicle_id=v.id,
                status=cmd.status,
                note=cmd.note or None,
                created_by=self.user.email,
                created_at=clock.now(),
                days_in_stock_at_action=aging.days_in_stock(v.stocked_on, self.today),
                idempotency_key=idempotency_key,
            )
        )
        if action is None:  # lost a race with an identical concurrent request
            existing = self.repo.find_action_by_key(v.id, idempotency_key)  # type: ignore[arg-type]
            return self._replay(existing, cmd, idempotency_key), False  # type: ignore[arg-type]
        ACTIONS_LOGGED.labels(status=cmd.status.value).inc()
        log.info(
            "vehicle action logged",
            extra={
                "dealership_id": dealership_id,
                "vehicle_id": v.id,
                "action_status": cmd.status.value,
                "action_id": action.id,
                "user_id": self.user.id,
            },
        )
        return ActionOut.model_validate(action), True
