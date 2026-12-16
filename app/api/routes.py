from typing import Annotated, Literal

from fastapi import APIRouter, Depends, Header, Query, Response, status

from app.api.deps import get_service
from app.config import get_settings
from app.models import ActionStatus, VehicleStatus
from app.repository import NO_ACTION, VehicleFilter
from app.schemas import (
    ActionCreate,
    ActionOut,
    DealershipOut,
    InventorySummary,
    MakeFacet,
    ProblemDetail,
    SortOrder,
    VehicleOut,
    VehiclePage,
)
from app.services import InventoryService

# Every route here needs a valid access token (via get_service -> get_current_user).
router = APIRouter(prefix="/api/v1", tags=["inventory"], responses={401: {"model": ProblemDetail}})
Service = Annotated[InventoryService, Depends(get_service)]
_settings = get_settings()

ERRORS = {404: {"model": ProblemDetail}, 409: {"model": ProblemDetail}}
ACTION_ERRORS = {
    **ERRORS,
    200: {"model": ActionOut, "description": "Replay of an already-processed Idempotency-Key"},
}
ActionFilter = Literal[tuple([s.value for s in ActionStatus] + [NO_ACTION])]  # type: ignore[misc]


@router.get(
    "/dealerships",
    response_model=list[DealershipOut],
    summary="Dealerships the signed-in user can see",
)
def list_dealerships(service: Service):
    return service.list_dealerships()


@router.get(
    "/dealerships/{dealership_id}/vehicles",
    response_model=VehiclePage,
    responses=ERRORS,
    summary="List and filter a dealership's inventory",
)
def list_vehicles(
    dealership_id: int,
    service: Service,
    make: str | None = None,
    model: str | None = None,
    min_age_days: Annotated[int | None, Query(ge=0)] = None,
    max_age_days: Annotated[int | None, Query(ge=0)] = None,
    aging: Annotated[bool, Query(description="Only vehicles above the aging threshold")] = False,
    action_status: Annotated[
        ActionFilter | None,
        Query(description="Current action status, or NONE for vehicles with nothing logged"),
    ] = None,
    vehicle_status: VehicleStatus | None = None,
    include_sold: bool = False,
    sort: SortOrder = SortOrder.AGE_DESC,
    page: Annotated[int, Query(ge=1)] = 1,
    page_size: Annotated[
        int, Query(ge=1, le=_settings.max_page_size)
    ] = _settings.default_page_size,
) -> VehiclePage:
    f = VehicleFilter(
        make=make,
        model=model,
        min_age_days=min_age_days,
        max_age_days=max_age_days,
        aging_only=aging,
        action_status=action_status,
        status=vehicle_status,
        include_sold=include_sold,
    )
    return service.search(dealership_id, f, sort, page, page_size)


@router.get(
    "/dealerships/{dealership_id}/aging-stock",
    response_model=VehiclePage,
    responses=ERRORS,
    summary="Aging stock, oldest first (shortcut for /vehicles?aging=true)",
)
def aging_stock(
    dealership_id: int,
    service: Service,
    page: Annotated[int, Query(ge=1)] = 1,
    page_size: Annotated[
        int, Query(ge=1, le=_settings.max_page_size)
    ] = _settings.default_page_size,
) -> VehiclePage:
    return service.search(
        dealership_id, VehicleFilter(aging_only=True), SortOrder.AGE_DESC, page, page_size
    )


@router.get(
    "/dealerships/{dealership_id}/summary",
    response_model=InventorySummary,
    responses=ERRORS,
    summary="Headline numbers for the dashboard",
)
def summary(dealership_id: int, service: Service) -> InventorySummary:
    return service.summary(dealership_id)


@router.get(
    "/dealerships/{dealership_id}/facets",
    response_model=list[MakeFacet],
    responses=ERRORS,
    summary="Makes and models in stock, for populating filter dropdowns",
)
def facets(dealership_id: int, service: Service) -> list[MakeFacet]:
    return service.facets(dealership_id)


@router.get(
    "/dealerships/{dealership_id}/vehicles/{vehicle_id}",
    response_model=VehicleOut,
    responses=ERRORS,
)
def get_vehicle(dealership_id: int, vehicle_id: int, service: Service) -> VehicleOut:
    return service.get_vehicle(dealership_id, vehicle_id)


@router.get(
    "/dealerships/{dealership_id}/vehicles/{vehicle_id}/actions",
    response_model=list[ActionOut],
    responses=ERRORS,
    summary="Action history for a vehicle, newest first",
)
def list_actions(dealership_id: int, vehicle_id: int, service: Service) -> list[ActionOut]:
    return service.list_actions(dealership_id, vehicle_id)


@router.post(
    "/dealerships/{dealership_id}/vehicles/{vehicle_id}/actions",
    response_model=ActionOut,
    status_code=status.HTTP_201_CREATED,
    responses=ACTION_ERRORS,
    summary="Log a status or proposed action for an aging vehicle",
)
def log_action(
    dealership_id: int,
    vehicle_id: int,
    body: ActionCreate,
    service: Service,
    response: Response,
    idempotency_key: Annotated[
        str | None,
        Header(
            min_length=1,
            max_length=100,
            description="Optional. Retrying with the same key returns the original action "
            "(200, Idempotent-Replayed: true) instead of logging a duplicate.",
        ),
    ] = None,
) -> ActionOut:
    action, created = service.log_action(dealership_id, vehicle_id, body, idempotency_key)
    if not created:
        response.status_code = status.HTTP_200_OK
        response.headers["Idempotent-Replayed"] = "true"
    return action
