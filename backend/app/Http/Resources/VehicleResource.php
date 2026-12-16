<?php

namespace App\Http\Resources;

use App\Domain\Aging;
use App\Models\Vehicle;
use App\Support\Clock;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Vehicle */
class VehicleResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $today = Clock::today();
        $threshold = (int) config('inventory.aging_threshold_days');

        return [
            'id' => $this->id,
            'dealership_id' => $this->dealership_id,
            'vin' => $this->vin,
            'make' => $this->make,
            'model' => $this->model,
            'year' => $this->year,
            'trim' => $this->trim,
            'colour' => $this->colour,
            'mileage' => $this->mileage,
            'list_price' => $this->list_price,
            'stocked_on' => $this->stocked_on->toDateString(),
            'status' => $this->status->value,
            'days_in_stock' => Aging::daysInStock($this->stocked_on, $today),
            'is_aging' => Aging::isAging($this->stocked_on, $today, $threshold),
            'current_action' => $this->currentAction ? new ActionResource($this->currentAction) : null,
        ];
    }
}
