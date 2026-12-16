import logging
from contextlib import asynccontextmanager
from pathlib import Path

from fastapi import FastAPI, Request
from fastapi.responses import FileResponse, JSONResponse
from sqlalchemy import text

from app.api.auth_routes import router as auth_router
from app.api.routes import router
from app.config import Settings, get_settings
from app.db import Base, make_engine, make_session_factory
from app.errors import DomainError
from app.observability import (
    RequestContextMiddleware,
    configure_logging,
    metrics_response,
    request_id_var,
)
from app.tracing import setup_tracing

log = logging.getLogger("app")
STATIC = Path(__file__).parent / "static"


def create_app(settings: Settings | None = None, span_exporter=None) -> FastAPI:
    settings = settings or get_settings()
    configure_logging(settings.log_level)
    engine = make_engine(settings.database_url)

    @asynccontextmanager
    async def lifespan(app: FastAPI):
        # Local SQLite convenience. In Docker/production Alembic owns the schema
        # (SI_AUTO_CREATE_SCHEMA=false; `alembic upgrade head` runs before the app starts).
        if settings.auto_create_schema:
            Base.metadata.create_all(engine)
        log.info("startup", extra={"aging_threshold_days": settings.aging_threshold_days})
        yield
        engine.dispose()

    app = FastAPI(
        title="Smart Inventory API",
        version="1.0.0",
        description="Dealership vehicle inventory with aging-stock identification and actions.",
        lifespan=lifespan,
    )
    app.state.engine = engine
    app.state.session_factory = make_session_factory(engine)
    app.add_middleware(RequestContextMiddleware)
    # Added after the request middleware so the trace span wraps it and logs carry trace_id.
    app.state.tracer_provider = setup_tracing(app, engine, settings, span_exporter)
    app.include_router(auth_router)
    app.include_router(router)

    @app.exception_handler(DomainError)
    async def domain_error(_: Request, exc: DomainError):
        headers = {"WWW-Authenticate": "Bearer"} if exc.status_code == 401 else None
        return JSONResponse(
            status_code=exc.status_code,
            headers=headers,
            media_type="application/problem+json",
            content={
                "type": "about:blank",
                "title": exc.title,
                "status": exc.status_code,
                "detail": exc.detail,
                "request_id": request_id_var.get(),
            },
        )

    @app.get("/health/live", tags=["ops"])
    def live():
        return {"status": "ok"}

    @app.get("/health/ready", tags=["ops"])
    def ready():
        try:
            with engine.connect() as conn:
                conn.execute(text("SELECT 1"))
        except Exception:  # pragma: no cover - exercised manually
            log.exception("readiness check failed")
            return JSONResponse(status_code=503, content={"status": "unavailable"})
        return {"status": "ok"}

    @app.get("/metrics", tags=["ops"], include_in_schema=False)
    def metrics():
        return metrics_response()

    @app.get("/", include_in_schema=False)
    def dashboard():
        return FileResponse(STATIC / "index.html")

    return app


app = create_app()
