<?php

namespace App\Http\Resources;

use App\Models\VehicleAction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin VehicleAction */
class ActionResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'vehicle_id' => $this->vehicle_id,
            'status' => $this->status->value,
            'note' => $this->note,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at->utc()->toIso8601ZuluString('microsecond'),
            'days_in_stock_at_action' => $this->days_in_stock_at_action,
        ];
    }
}
