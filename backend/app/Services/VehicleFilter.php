<?php

namespace App\Services;

use App\Enums\SortOrder;
use App\Enums\VehicleStatus;

final class VehicleFilter
{
    public const NO_ACTION = 'NONE';

    public function __construct(
        public readonly ?string $make = null,
        public readonly ?string $model = null,
        public readonly ?int $minAgeDays = null,
        public readonly ?int $maxAgeDays = null,
        public readonly bool $agingOnly = false,
        public readonly ?string $actionStatus = null, // an ActionStatus value, or NONE
        public readonly ?VehicleStatus $status = null,
        public readonly bool $includeSold = false,
        public readonly SortOrder $sort = SortOrder::AgeDesc,
    ) {}
}
