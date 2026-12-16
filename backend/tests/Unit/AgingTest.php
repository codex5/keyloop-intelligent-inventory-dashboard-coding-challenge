<?php

namespace Tests\Unit;

use App\Domain\Aging;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The core business definition of "aging stock", tested without a database. */
class AgingTest extends TestCase
{
    private function today(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-06-30');
    }

    public static function ages(): array
    {
        return [[0, false], [89, false], [90, false], [91, true], [365, true]];
    }

    #[DataProvider('ages')]
    public function test_aging_means_strictly_more_than_the_threshold(int $age, bool $expected): void
    {
        $this->assertSame($expected, Aging::isAging($this->today()->subDays($age), $this->today(), 90));
    }

    public function test_days_in_stock_counts_whole_days(): void
    {
        $this->assertSame(121, Aging::daysInStock(CarbonImmutable::parse('2026-03-01'), $this->today()));
    }

    public function test_future_dated_stock_is_zero_days_old(): void
    {
        $this->assertSame(0, Aging::daysInStock($this->today()->addDays(3), $this->today()));
    }

    public function test_time_of_day_does_not_change_the_age(): void
    {
        $this->assertSame(1, Aging::daysInStock(
            CarbonImmutable::parse('2026-06-29 23:59'),
            CarbonImmutable::parse('2026-06-30 00:01'),
        ));
    }

    public function test_threshold_is_configurable(): void
    {
        $stocked = $this->today()->subDays(45);
        $this->assertTrue(Aging::isAging($stocked, $this->today(), 30));
        $this->assertFalse(Aging::isAging($stocked, $this->today(), 60));
    }

    public function test_leap_year(): void
    {
        $this->assertSame(2, Aging::daysInStock(CarbonImmutable::parse('2024-02-28'), CarbonImmutable::parse('2024-03-01')));
    }

    public function test_filter_bounds_agree_with_days_in_stock(): void
    {
        $this->assertSame(10, Aging::daysInStock(Aging::stockedOnOrBeforeForMinAge(10, $this->today()), $this->today()));
        $this->assertSame(20, Aging::daysInStock(Aging::stockedOnOrAfterForMaxAge(20, $this->today()), $this->today()));
    }

    public function test_cutoff_agrees_with_is_aging(): void
    {
        $cutoff = Aging::agingCutoff($this->today(), 90);
        $this->assertFalse(Aging::isAging($cutoff, $this->today(), 90));
        $this->assertTrue(Aging::isAging($cutoff->subDay(), $this->today(), 90));
    }
}
