<?php

namespace App\Domain;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Pure aging-stock rules, free of I/O so they are trivially unit-testable.
 * All dates are calendar dates (Y-m-d); "today" is the UTC date.
 */
final class Aging
{
    /** Whole days a vehicle has been in stock. Never negative (future-dated stock is 0). */
    public static function daysInStock(DateTimeInterface $stockedOn, DateTimeInterface $today): int
    {
        $from = CarbonImmutable::instance($stockedOn)->startOfDay();
        $to = CarbonImmutable::instance($today)->startOfDay();

        return max((int) $from->diffInDays($to, false), 0);
    }

    /** Aging stock: in inventory for MORE than the threshold (90 days is not aging, 91 is). */
    public static function isAging(DateTimeInterface $stockedOn, DateTimeInterface $today, int $thresholdDays): bool
    {
        return self::daysInStock($stockedOn, $today) > $thresholdDays;
    }

    /** Vehicles stocked strictly before this date are aging. */
    public static function agingCutoff(DateTimeInterface $today, int $thresholdDays): CarbonImmutable
    {
        return CarbonImmutable::instance($today)->startOfDay()->subDays($thresholdDays);
    }

    /** Latest stocked_on that still gives days_in_stock >= $minAgeDays. */
    public static function stockedOnOrBeforeForMinAge(int $minAgeDays, DateTimeInterface $today): CarbonImmutable
    {
        return CarbonImmutable::instance($today)->startOfDay()->subDays($minAgeDays);
    }

    /** Earliest stocked_on that still gives days_in_stock <= $maxAgeDays. */
    public static function stockedOnOrAfterForMaxAge(int $maxAgeDays, DateTimeInterface $today): CarbonImmutable
    {
        return CarbonImmutable::instance($today)->startOfDay()->subDays($maxAgeDays);
    }
}
