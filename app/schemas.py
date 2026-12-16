from datetime import date, datetime
from enum import StrEnum
from typing import Annotated

from pydantic import BaseModel, ConfigDict, Field, StringConstraints

from app.models import ActionStatus, VehicleStatus


class SortOrder(StrEnum):
    AGE_DESC = "age_desc"
    AGE_ASC = "age_asc"
    PRICE_DESC = "price_desc"
    PRICE_ASC = "price_asc"


class ActionOut(BaseModel):
    model_config = ConfigDict(from_attributes=True)

    id: int
    vehicle_id: int
    status: ActionStatus
    note: str | None
    created_by: str
    created_at: datetime
    days_in_stock_at_action: int


class VehicleOut(BaseModel):
    id: int
    dealership_id: int
    vin: str
    make: str
    model: str
    year: int
    trim: str | None
    colour: str | None
    mileage: int
    list_price: int
    stocked_on: date
    status: VehicleStatus
    days_in_stock: int = Field(description="Whole days since the vehicle was stocked.")
    is_aging: bool = Field(description="True when days_in_stock is above the aging threshold.")
    current_action: ActionOut | None = Field(
        description="Most recent status / proposed action logged for this vehicle, if any."
    )


class VehiclePage(BaseModel):
    items: list[VehicleOut]
    total: int
    page: int
    page_size: int
    aging_threshold_days: int


class MakeFacet(BaseModel):
    make: str
    models: list[str]
    count: int


class InventorySummary(BaseModel):
    dealership_id: int
    as_of: date
    aging_threshold_days: int
    total_vehicles: int
    total_stock_value: int
    aging_vehicles: int
    aging_stock_value: int
    aging_without_action: int = Field(
        description="Aging vehicles with no action logged yet: the manager's to-do list."
    )
    oldest_days_in_stock: int | None
    actions_by_status: dict[str, int] = Field(
        description="Current action status across aging vehicles."
    )


class ActionCreate(BaseModel):
    """Who logged the action is taken from the access token, never from the body."""

    model_config = ConfigDict(extra="forbid")

    status: ActionStatus
    note: Annotated[str, StringConstraints(strip_whitespace=True, max_length=2000)] | None = None


class DealershipOut(BaseModel):
    model_config = ConfigDict(from_attributes=True)

    id: int
    name: str


class ProblemDetail(BaseModel):
    """RFC 9457 style error body."""

    type: str = "about:blank"
    title: str
    status: int
    detail: str | None = None
    request_id: str | None = None


# -- authentication ---------------------------------------------------------------------


class LoginRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    email: Annotated[str, StringConstraints(strip_whitespace=True, min_length=3, max_length=254)]
    password: Annotated[str, StringConstraints(min_length=1, max_length=200)]


class UserOut(BaseModel):
    id: int
    email: str
    display_name: str
    role: str
    dealership_ids: list[int] = Field(
        description="Dealerships this user may see. A group admin sees all of them."
    )


class LoginResponse(BaseModel):
    access_token: str
    token_type: str = "bearer"
    expires_at: datetime
    user: UserOut
