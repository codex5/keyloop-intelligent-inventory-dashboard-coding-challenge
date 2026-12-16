"""Unit tests for the pure aging rules: the core business definition of 'aging stock'."""

from datetime import date, timedelta

import pytest

from app.domain import aging

TODAY = date(2026, 6, 30)


@pytest.mark.parametrize(
    "age, expected",
    [(0, False), (89, False), (90, False), (91, True), (365, True)],
)
def test_is_aging_uses_strictly_greater_than_threshold(age, expected):
    assert aging.is_aging(TODAY - timedelta(days=age), TODAY, 90) is expected


def test_days_in_stock_counts_whole_days():
    assert aging.days_in_stock(date(2026, 3, 1), TODAY) == 121


def test_days_in_stock_is_never_negative_for_future_dated_stock():
    assert aging.days_in_stock(TODAY + timedelta(days=3), TODAY) == 0


def test_threshold_is_configurable():
    stocked = TODAY - timedelta(days=45)
    assert aging.is_aging(stocked, TODAY, 30)
    assert not aging.is_aging(stocked, TODAY, 60)


def test_leap_year_is_handled_by_date_arithmetic():
    assert aging.days_in_stock(date(2024, 2, 28), date(2024, 3, 1)) == 2


def test_age_filter_bounds_match_days_in_stock():
    lo = aging.stocked_on_or_before_for_min_age(10, TODAY)
    hi = aging.stocked_on_or_after_for_max_age(20, TODAY)
    assert aging.days_in_stock(lo, TODAY) == 10
    assert aging.days_in_stock(hi, TODAY) == 20


def test_aging_cutoff_agrees_with_is_aging():
    cutoff = aging.aging_cutoff(TODAY, 90)
    assert not aging.is_aging(cutoff, TODAY, 90)
    assert aging.is_aging(cutoff - timedelta(days=1), TODAY, 90)
