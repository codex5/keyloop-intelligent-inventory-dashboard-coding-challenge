"""vehicle_actions.idempotency_key for retry-safe action logging

Revision ID: 0002
Revises: 0001
Create Date: 2026-12-16
"""

from collections.abc import Sequence

import sqlalchemy as sa
from alembic import op

revision: str = "0002"
down_revision: str | None = "0001"
branch_labels: str | Sequence[str] | None = None
depends_on: str | Sequence[str] | None = None


def upgrade() -> None:
    # batch mode: SQLite cannot add a constraint to an existing table in place.
    with op.batch_alter_table("vehicle_actions") as batch:
        batch.add_column(sa.Column("idempotency_key", sa.String(length=100), nullable=True))
        batch.create_unique_constraint(
            "uq_actions_vehicle_idem_key", ["vehicle_id", "idempotency_key"]
        )


def downgrade() -> None:
    with op.batch_alter_table("vehicle_actions") as batch:
        batch.drop_constraint("uq_actions_vehicle_idem_key", type_="unique")
        batch.drop_column("idempotency_key")
