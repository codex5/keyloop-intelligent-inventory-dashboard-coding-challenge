"""OpenTelemetry tracing: one span per HTTP request with child spans for every SQL query.

Off by default. Enable with SI_TRACING_ENABLED=true; spans go over OTLP/HTTP to
OTEL_EXPORTER_OTLP_ENDPOINT (standard OTel variable, e.g. http://jaeger:4318).
"""

from fastapi import FastAPI
from opentelemetry.instrumentation.fastapi import FastAPIInstrumentor
from opentelemetry.instrumentation.sqlalchemy import SQLAlchemyInstrumentor
from opentelemetry.sdk.resources import Resource
from opentelemetry.sdk.trace import TracerProvider
from opentelemetry.sdk.trace.export import BatchSpanProcessor, SimpleSpanProcessor, SpanExporter
from sqlalchemy.engine import Engine

from app.config import Settings


def setup_tracing(
    app: FastAPI,
    engine: Engine,
    settings: Settings,
    exporter: SpanExporter | None = None,
) -> TracerProvider | None:
    """Instrument the app and engine. Pass `exporter` to capture spans in tests."""
    if not settings.tracing_enabled and exporter is None:
        return None
    provider = TracerProvider(
        resource=Resource.create(
            {"service.name": settings.service_name, "service.version": app.version}
        )
    )
    if exporter is None:
        from opentelemetry.exporter.otlp.proto.http.trace_exporter import OTLPSpanExporter

        provider.add_span_processor(BatchSpanProcessor(OTLPSpanExporter()))
    else:
        provider.add_span_processor(SimpleSpanProcessor(exporter))
    FastAPIInstrumentor.instrument_app(
        app, tracer_provider=provider, excluded_urls="health/.*,metrics"
    )
    SQLAlchemyInstrumentor().instrument(engine=engine, tracer_provider=provider)
    return provider
