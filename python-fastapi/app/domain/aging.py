"""Pure aging-stock rules, kept free of I/O so they are trivially unit-testable."""

from datetime import date, timedelta


def days_in_stock(stocked_on: date, today: date) -> int:
    """Whole days a vehicle has been in stock. Never negative (future-dated stock is 0)."""
    return max((today - stocked_on).days, 0)


def is_aging(stocked_on: date, today: date, threshold_days: int) -> bool:
    """A vehicle is aging stock when it has been in inventory for MORE than the threshold."""
    return days_in_stock(stocked_on, today) > threshold_days


def stocked_on_or_before_for_min_age(min_age_days: int, today: date) -> date:
    """Latest stocked_on date that still gives days_in_stock >= min_age_days."""
    return today - timedelta(days=min_age_days)


def stocked_on_or_after_for_max_age(max_age_days: int, today: date) -> date:
    """Earliest stocked_on date that still gives days_in_stock <= max_age_days."""
    return today - timedelta(days=max_age_days)


def aging_cutoff(today: date, threshold_days: int) -> date:
    """Vehicles stocked strictly before this date are aging (days_in_stock > threshold)."""
    return today - timedelta(days=threshold_days)
