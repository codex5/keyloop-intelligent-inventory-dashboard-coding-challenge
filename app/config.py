from functools import lru_cache

from pydantic_settings import BaseSettings, SettingsConfigDict


class Settings(BaseSettings):
    """Runtime configuration, read from environment variables (prefix SI_)."""

    model_config = SettingsConfigDict(env_prefix="SI_", env_file=".env", extra="ignore")

    database_url: str = "sqlite:///./smart_inventory.db"
    aging_threshold_days: int = 90
    # Create tables on start-up (handy for SQLite). Set false where Alembic owns the schema.
    auto_create_schema: bool = True
    log_level: str = "INFO"
    service_name: str = "smart-inventory"
    # OpenTelemetry tracing; see app/tracing.py.
    tracing_enabled: bool = False
    default_page_size: int = 25
    max_page_size: int = 100


@lru_cache
def get_settings() -> Settings:
    return Settings()
