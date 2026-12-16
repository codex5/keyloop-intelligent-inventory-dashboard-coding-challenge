<?php

namespace App\Models;

use App\Enums\VehicleStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Vehicle extends Model
{
    use HasFactory;

    protected $fillable = [
        'dealership_id', 'vin', 'make', 'model', 'year', 'trim', 'colour',
        'mileage', 'list_price', 'stocked_on', 'status',
    ];

    protected function casts(): array
    {
        return [
            'stocked_on' => 'immutable_date',
            'status' => VehicleStatus::class,
            'year' => 'integer',
            'mileage' => 'integer',
            'list_price' => 'integer',
        ];
    }

    public function dealership(): BelongsTo
    {
        return $this->belongsTo(Dealership::class);
    }

    public function actions(): HasMany
    {
        return $this->hasMany(VehicleAction::class)->orderByDesc('id');
    }

    /** The most recent action: one grouped query for a whole page of vehicles, no N+1. */
    public function currentAction(): HasOne
    {
        return $this->hasOne(VehicleAction::class)->ofMany('id', 'max');
    }
}
