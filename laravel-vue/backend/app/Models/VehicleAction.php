<?php

namespace App\Models;

use App\Enums\ActionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only: rows are inserted, never updated or deleted. */
class VehicleAction extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'vehicle_id', 'status', 'note', 'created_by', 'created_at',
        'days_in_stock_at_action', 'idempotency_key',
    ];

    protected $hidden = ['idempotency_key'];

    protected function casts(): array
    {
        return [
            'status' => ActionStatus::class,
            'created_at' => 'immutable_datetime',
            'days_in_stock_at_action' => 'integer',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }
}
