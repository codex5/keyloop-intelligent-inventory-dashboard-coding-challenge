from collections.abc import Iterator
from datetime import date
from typing import Annotated

from fastapi import Depends, Request
from sqlalchemy.orm import Session

from app import clock
from app.config import Settings, get_settings
from app.db import session_scope
from app.repository import InventoryRepository
from app.services import InventoryService


def get_session(request: Request) -> Iterator[Session]:
    yield from session_scope(request.app.state.session_factory)


def get_today() -> date:
    return clock.today()


def get_service(
    session: Annotated[Session, Depends(get_session)],
    today: Annotated[date, Depends(get_today)],
    settings: Annotated[Settings, Depends(get_settings)],
) -> InventoryService:
    return InventoryService(InventoryRepository(session), today, settings.aging_threshold_days)
