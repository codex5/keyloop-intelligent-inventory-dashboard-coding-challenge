"""initial schema: dealerships, vehicles, vehicle_actions

Revision ID: 0001
Revises:
Create Date: 2026-12-16
"""

from collections.abc import Sequence

import sqlalchemy as sa
from alembic import op

revision: str = "0001"
down_revision: str | None = None
branch_labels: str | Sequence[str] | None = None
depends_on: str | Sequence[str] | None = None

VEHICLE_STATUS = sa.Enum(
    "AVAILABLE", "RESERVED", "SOLD", name="vehiclestatus", native_enum=False, length=20
)
ACTION_STATUS = sa.Enum(
    "UNDER_REVIEW",
    "PRICE_REDUCTION_PLANNED",
    "PROMOTION_PLANNED",
    "TRANSFER_TO_BRANCH",
    "SEND_TO_AUCTION",
    "WHOLESALE",
    "NO_ACTION_REQUIRED",
    name="actionstatus",
    native_enum=False,
    length=40,
)


def upgrade() -> None:
    op.create_table(
        "dealerships",
        sa.Column("id", sa.Integer(), primary_key=True),
        sa.Column("name", sa.String(length=200), nullable=False),
    )
    op.create_table(
        "vehicles",
        sa.Column("id", sa.Integer(), primary_key=True),
        sa.Column("dealership_id", sa.Integer(), sa.ForeignKey("dealerships.id"), nullable=False),
        sa.Column("vin", sa.String(length=17), nullable=False, unique=True),
        sa.Column("make", sa.String(length=60), nullable=False),
        sa.Column("model", sa.String(length=60), nullable=False),
        sa.Column("year", sa.Integer(), nullable=False),
        sa.Column("trim", sa.String(length=60), nullable=True),
        sa.Column("colour", sa.String(length=40), nullable=True),
        sa.Column("mileage", sa.Integer(), nullable=False),
        sa.Column("list_price", sa.Integer(), nullable=False),
        sa.Column("stocked_on", sa.Date(), nullable=False),
        sa.Column("status", VEHICLE_STATUS, nullable=False),
    )
    op.create_index("ix_vehicles_dealer_stocked", "vehicles", ["dealership_id", "stocked_on"])
    op.create_index("ix_vehicles_dealer_make_model", "vehicles", ["dealership_id", "make", "model"])
    op.create_table(
        "vehicle_actions",
        sa.Column("id", sa.Integer(), primary_key=True),
        sa.Column("vehicle_id", sa.Integer(), sa.ForeignKey("vehicles.id"), nullable=False),
        sa.Column("status", ACTION_STATUS, nullable=False),
        sa.Column("note", sa.Text(), nullable=True),
        sa.Column("created_by", sa.String(length=120), nullable=False),
        sa.Column("created_at", sa.DateTime(timezone=True), nullable=False),
        sa.Column("days_in_stock_at_action", sa.Integer(), nullable=False),
    )
    op.create_index("ix_actions_vehicle_id", "vehicle_actions", ["vehicle_id", "id"])


def downgrade() -> None:
    op.drop_index("ix_actions_vehicle_id", table_name="vehicle_actions")
    op.drop_table("vehicle_actions")
    op.drop_index("ix_vehicles_dealer_make_model", table_name="vehicles")
    op.drop_index("ix_vehicles_dealer_stocked", table_name="vehicles")
    op.drop_table("vehicles")
    op.drop_table("dealerships")
