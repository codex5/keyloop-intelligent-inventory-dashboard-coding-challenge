from collections.abc import Iterator
from datetime import date, datetime
from typing import Annotated

from fastapi import Depends, Request
from fastapi.security import HTTPAuthorizationCredentials, HTTPBearer
from sqlalchemy.orm import Session

from app import clock
from app.auth import AuthService, CurrentUser
from app.config import Settings, get_settings
from app.db import session_scope
from app.errors import Unauthorized
from app.repository import InventoryRepository
from app.services import InventoryService

# auto_error=False so a missing header goes through our 401 problem+json response.
bearer = HTTPBearer(auto_error=False, description="Access token from POST /api/v1/auth/login")


def get_session(request: Request) -> Iterator[Session]:
    yield from session_scope(request.app.state.session_factory)


def get_today() -> date:
    return clock.today()


def get_now() -> datetime:
    return clock.now()


def get_auth_service(
    session: Annotated[Session, Depends(get_session)],
    settings: Annotated[Settings, Depends(get_settings)],
    now: Annotated[datetime, Depends(get_now)],
) -> AuthService:
    return AuthService(session, settings, now)


def get_current_user(
    request: Request,
    auth: Annotated[AuthService, Depends(get_auth_service)],
    credentials: Annotated[HTTPAuthorizationCredentials | None, Depends(bearer)],
) -> CurrentUser:
    if credentials is None or credentials.scheme.lower() != "bearer":
        raise Unauthorized("Missing access token. Log in and send 'Authorization: Bearer <token>'.")
    user = auth.authenticate(credentials.credentials)
    request.state.user_id = user.id  # picked up by the access log
    return user


def get_service(
    session: Annotated[Session, Depends(get_session)],
    today: Annotated[date, Depends(get_today)],
    settings: Annotated[Settings, Depends(get_settings)],
    user: Annotated[CurrentUser, Depends(get_current_user)],
) -> InventoryService:
    return InventoryService(
        InventoryRepository(session), today, settings.aging_threshold_days, user
    )
