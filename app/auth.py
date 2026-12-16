"""Login, logout and resolving a bearer token to the signed-in user.

Opaque, server-side sessions rather than JWTs: logout has to really end access, and
with a stored session that is one UPDATE, while a JWT stays valid until it expires.
"""

import logging
from dataclasses import dataclass
from datetime import datetime, timedelta

from sqlalchemy import select
from sqlalchemy.orm import Session

from app import security
from app.config import Settings
from app.errors import Locked, Unauthorized
from app.models import AuthSession, Dealership, User, UserRole
from app.observability import LOGINS
from app.schemas import LoginResponse, UserOut

log = logging.getLogger("app.auth")
BAD_CREDENTIALS = "Email or password is incorrect."  # same text for unknown email and bad password


@dataclass(frozen=True)
class CurrentUser:
    id: int
    email: str
    display_name: str
    role: UserRole
    session_id: int
    dealership_ids: frozenset[int] | None  # None means every dealership (group admin)

    def can_see(self, dealership_id: int) -> bool:
        return self.dealership_ids is None or dealership_id in self.dealership_ids


def user_out(user: User, all_dealership_ids: list[int]) -> UserOut:
    ids = (
        all_dealership_ids
        if user.role == UserRole.GROUP_ADMIN
        else [d.id for d in user.dealerships]
    )
    return UserOut(
        id=user.id,
        email=user.email,
        display_name=user.display_name,
        role=user.role.value,
        dealership_ids=ids,
    )


class AuthService:
    def __init__(self, session: Session, settings: Settings, now: datetime):
        self.db = session
        self.settings = settings
        self.now = now

    def login(self, email: str, password: str) -> LoginResponse:
        email = email.strip().lower()
        user = self.db.scalar(select(User).where(User.email == email))
        if user is None or not user.is_active:
            security.burn_time_like_a_real_check(password)
            LOGINS.labels("failure").inc()
            log.info("login failed", extra={"reason": "unknown or inactive user"})
            raise Unauthorized(BAD_CREDENTIALS)
        if user.locked_until and user.locked_until > self.now:
            LOGINS.labels("locked").inc()
            log.warning("login while locked", extra={"user_id": user.id})
            raise Locked(
                "Too many failed attempts. Try again after "
                f"{user.locked_until.isoformat(timespec='minutes')}."
            )
        if not security.verify_password(password, user.password_hash):
            user.failed_login_count += 1
            if user.failed_login_count >= self.settings.max_failed_logins:
                user.locked_until = self.now + timedelta(minutes=self.settings.lockout_minutes)
                user.failed_login_count = 0
                log.warning("account locked", extra={"user_id": user.id})
            # Commit now: raising makes the request's transaction roll back, which would
            # otherwise silently discard the failure count and the lockout never triggers.
            self.db.commit()
            LOGINS.labels("failure").inc()
            log.info("login failed", extra={"user_id": user.id, "reason": "bad password"})
            raise Unauthorized(BAD_CREDENTIALS)

        user.failed_login_count = 0
        user.locked_until = None
        token = security.new_token()
        sess = AuthSession(
            user_id=user.id,
            token_hash=security.token_digest(token),
            created_at=self.now,
            expires_at=self.now + timedelta(minutes=self.settings.session_ttl_minutes),
        )
        self.db.add(sess)
        self.db.flush()
        LOGINS.labels("success").inc()
        log.info("login", extra={"user_id": user.id, "auth_session_id": sess.id})
        all_ids = list(self.db.scalars(select(Dealership.id).order_by(Dealership.id)))
        return LoginResponse(
            access_token=token, expires_at=sess.expires_at, user=user_out(user, all_ids)
        )

    def authenticate(self, token: str) -> CurrentUser:
        sess = self.db.scalar(
            select(AuthSession).where(AuthSession.token_hash == security.token_digest(token))
        )
        if sess is None or sess.revoked_at is not None or sess.expires_at <= self.now:
            raise Unauthorized("Missing, invalid or expired access token. Log in again.")
        user = sess.user
        if not user.is_active:
            raise Unauthorized("This account is disabled.")
        ids = (
            None if user.role == UserRole.GROUP_ADMIN else frozenset(d.id for d in user.dealerships)
        )
        return CurrentUser(user.id, user.email, user.display_name, user.role, sess.id, ids)

    def logout(self, current: CurrentUser) -> None:
        sess = self.db.get(AuthSession, current.session_id)
        if sess and sess.revoked_at is None:
            sess.revoked_at = self.now
        log.info("logout", extra={"user_id": current.id, "auth_session_id": current.session_id})

    def me(self, current: CurrentUser) -> UserOut:
        user = self.db.get(User, current.id)
        all_ids = list(self.db.scalars(select(Dealership.id).order_by(Dealership.id)))
        return user_out(user, all_ids)  # type: ignore[arg-type]
