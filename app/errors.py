class DomainError(Exception):
    status_code = 400
    title = "Bad request"

    def __init__(self, detail: str):
        super().__init__(detail)
        self.detail = detail


class NotFound(DomainError):
    status_code = 404
    title = "Not found"


class Conflict(DomainError):
    status_code = 409
    title = "Conflict"


class IdempotencyMismatch(DomainError):
    status_code = 422
    title = "Idempotency key reused"


class Unauthorized(DomainError):
    status_code = 401
    title = "Unauthorized"


class Locked(DomainError):
    status_code = 423
    title = "Account temporarily locked"
