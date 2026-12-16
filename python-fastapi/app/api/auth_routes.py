from typing import Annotated

from fastapi import APIRouter, Depends, Response, status

from app.api.deps import get_auth_service, get_current_user
from app.auth import AuthService, CurrentUser
from app.schemas import LoginRequest, LoginResponse, ProblemDetail, UserOut

router = APIRouter(prefix="/api/v1/auth", tags=["auth"])
Auth = Annotated[AuthService, Depends(get_auth_service)]
Me = Annotated[CurrentUser, Depends(get_current_user)]


@router.post(
    "/login",
    response_model=LoginResponse,
    responses={401: {"model": ProblemDetail}, 423: {"model": ProblemDetail}},
    summary="Exchange email and password for an access token",
)
def login(body: LoginRequest, auth: Auth) -> LoginResponse:
    return auth.login(body.email, body.password)


@router.post(
    "/logout",
    status_code=status.HTTP_204_NO_CONTENT,
    responses={401: {"model": ProblemDetail}},
    summary="Revoke the access token used for this request",
)
def logout(user: Me, auth: Auth) -> Response:
    auth.logout(user)
    return Response(status_code=status.HTTP_204_NO_CONTENT)


@router.get(
    "/me",
    response_model=UserOut,
    responses={401: {"model": ProblemDetail}},
    summary="The signed-in user and the dealerships they can see",
)
def me(user: Me, auth: Auth) -> UserOut:
    return auth.me(user)
