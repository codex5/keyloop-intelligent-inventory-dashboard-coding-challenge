<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/** The single source of "today" (UTC date), so aging is deterministic in tests (Carbon::setTestNow). */
final class Clock
{
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfDay();
    }

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }
}
