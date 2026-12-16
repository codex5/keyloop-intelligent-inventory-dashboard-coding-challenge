from datetime import date, datetime
from enum import StrEnum

from sqlalchemy import Date, Enum, ForeignKey, Index, Integer, String, Text, UniqueConstraint
from sqlalchemy.orm import Mapped, mapped_column, relationship

from app.db import Base, UTCDateTime


class VehicleStatus(StrEnum):
    AVAILABLE = "AVAILABLE"
    RESERVED = "RESERVED"
    SOLD = "SOLD"


class ActionStatus(StrEnum):
    """Proposed actions a manager can log against an aging vehicle."""

    UNDER_REVIEW = "UNDER_REVIEW"
    PRICE_REDUCTION_PLANNED = "PRICE_REDUCTION_PLANNED"
    PROMOTION_PLANNED = "PROMOTION_PLANNED"
    TRANSFER_TO_BRANCH = "TRANSFER_TO_BRANCH"
    SEND_TO_AUCTION = "SEND_TO_AUCTION"
    WHOLESALE = "WHOLESALE"
    NO_ACTION_REQUIRED = "NO_ACTION_REQUIRED"


class Dealership(Base):
    __tablename__ = "dealerships"

    id: Mapped[int] = mapped_column(primary_key=True)
    name: Mapped[str] = mapped_column(String(200))

    vehicles: Mapped[list["Vehicle"]] = relationship(back_populates="dealership")


class Vehicle(Base):
    __tablename__ = "vehicles"
    __table_args__ = (
        # Every list query is scoped to a dealership; these cover the filters and the
        # default "oldest first" sort without a table scan.
        Index("ix_vehicles_dealer_stocked", "dealership_id", "stocked_on"),
        Index("ix_vehicles_dealer_make_model", "dealership_id", "make", "model"),
    )

    id: Mapped[int] = mapped_column(primary_key=True)
    dealership_id: Mapped[int] = mapped_column(ForeignKey("dealerships.id"))
    vin: Mapped[str] = mapped_column(String(17), unique=True)
    make: Mapped[str] = mapped_column(String(60))
    model: Mapped[str] = mapped_column(String(60))
    year: Mapped[int] = mapped_column(Integer)
    trim: Mapped[str | None] = mapped_column(String(60), nullable=True)
    colour: Mapped[str | None] = mapped_column(String(40), nullable=True)
    mileage: Mapped[int] = mapped_column(Integer, default=0)
    # Whole currency units (e.g. GBP). See assumptions in the design doc.
    list_price: Mapped[int] = mapped_column(Integer)
    stocked_on: Mapped[date] = mapped_column(Date)
    status: Mapped[VehicleStatus] = mapped_column(
        Enum(VehicleStatus, native_enum=False, length=20), default=VehicleStatus.AVAILABLE
    )

    dealership: Mapped[Dealership] = relationship(back_populates="vehicles")
    actions: Mapped[list["VehicleAction"]] = relationship(
        back_populates="vehicle", order_by="VehicleAction.id"
    )


class VehicleAction(Base):
    """Append-only log of statuses / proposed actions. The latest row is the current one."""

    __tablename__ = "vehicle_actions"
    __table_args__ = (
        Index("ix_actions_vehicle_id", "vehicle_id", "id"),
        # A client retrying the same request (same Idempotency-Key) must not create a
        # second action. Unique per vehicle; NULLs (no key sent) are not constrained.
        UniqueConstraint("vehicle_id", "idempotency_key", name="uq_actions_vehicle_idem_key"),
    )

    id: Mapped[int] = mapped_column(primary_key=True)
    vehicle_id: Mapped[int] = mapped_column(ForeignKey("vehicles.id"))
    status: Mapped[ActionStatus] = mapped_column(Enum(ActionStatus, native_enum=False, length=40))
    note: Mapped[str | None] = mapped_column(Text, nullable=True)
    created_by: Mapped[str] = mapped_column(String(120))
    created_at: Mapped[datetime] = mapped_column(UTCDateTime())
    # Snapshot of how old the vehicle was when the action was logged: useful for
    # later analysis ("how long do we wait before reducing price?").
    days_in_stock_at_action: Mapped[int] = mapped_column(Integer)
    idempotency_key: Mapped[str | None] = mapped_column(String(100), nullable=True)

    vehicle: Mapped[Vehicle] = relationship(back_populates="actions")
