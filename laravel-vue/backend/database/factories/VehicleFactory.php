<?php

namespace Database\Factories;

use App\Enums\VehicleStatus;
use App\Models\Dealership;
use App\Models\Vehicle;
use App\Support\Clock;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Vehicle> */
class VehicleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'dealership_id' => Dealership::factory(),
            'vin' => Str::upper(Str::random(17)),
            'make' => 'Ford',
            'model' => 'Focus',
            'year' => 2022,
            'mileage' => 10000,
            'list_price' => 15000,
            'stocked_on' => Clock::today(),
            'status' => VehicleStatus::Available,
        ];
    }

    /** In stock for exactly $days days as of Clock::today(). */
    public function age(int $days): static
    {
        return $this->state(fn () => ['stocked_on' => Clock::today()->subDays($days)]);
    }
}
