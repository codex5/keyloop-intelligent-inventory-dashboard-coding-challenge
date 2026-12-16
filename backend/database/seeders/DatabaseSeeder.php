<?php

namespace Database\Seeders;

use App\Enums\ActionStatus;
use App\Enums\UserRole;
use App\Enums\VehicleStatus;
use App\Models\Dealership;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleAction;
use App\Support\Clock;
use Illuminate\Database\Seeder;

/**
 * Deterministic demo data: two dealerships with stock from 0 to ~240 days old, a few
 * logged actions, and three demo users. Run with: php artisan db:seed
 */
class DatabaseSeeder extends Seeder
{
    private const CATALOGUE = [
        'Ford' => ['Fiesta', 'Focus', 'Kuga', 'Puma'],
        'Volkswagen' => ['Golf', 'Polo', 'Tiguan', 'ID.3'],
        'Toyota' => ['Yaris', 'Corolla', 'RAV4'],
        'BMW' => ['1 Series', '3 Series', 'X1'],
        'Kia' => ['Picanto', 'Sportage', 'Niro'],
    ];

    private const COLOURS = ['Black', 'White', 'Silver', 'Grey', 'Blue', 'Red'];

    private const TRIMS = ['Base', 'SE', 'Sport', 'Premium'];

    private const VIN_CHARS = 'ABCDEFGHJKLMNPRSTUVWXYZ0123456789'; // VINs never use I, O or Q

    // [email, display name, role, indexes of the dealerships they may see]
    public const DEMO_USERS = [
        ['manager@northside.example', 'Nia Northside', UserRole::Manager, [0]],
        ['manager@riverside.example', 'Ravi Riverside', UserRole::Manager, [1]],
        ['admin@group.example', 'Gwen Group', UserRole::GroupAdmin, []],
    ];

    public function run(): void
    {
        if (Dealership::exists()) {
            $this->command?->info('Database already has data; skipping demo seed.');

            return;
        }

        mt_srand(42);
        $today = Clock::today();
        $threshold = (int) config('inventory.aging_threshold_days');
        $perDealer = (int) config('inventory.demo_vehicles_per_dealer');
        $dealers = [];

        foreach (['Northside Motors', 'Riverside Auto Group'] as $name) {
            $dealer = Dealership::create(['name' => $name]);
            $dealers[] = $dealer;

            for ($i = 0; $i < $perDealer; $i++) {
                $make = array_keys(self::CATALOGUE)[mt_rand(0, 4)];
                $models = self::CATALOGUE[$make];
                $year = mt_rand(2018, (int) $today->year);
                $age = $this->triangular(0, 240, 45);
                $roll = mt_rand(1, 100);

                $vehicle = Vehicle::create([
                    'dealership_id' => $dealer->id,
                    'vin' => $this->vin(),
                    'make' => $make,
                    'model' => $models[mt_rand(0, count($models) - 1)],
                    'year' => $year,
                    'trim' => self::TRIMS[mt_rand(0, 3)],
                    'colour' => self::COLOURS[mt_rand(0, 5)],
                    'mileage' => max(0, ((int) $today->year - $year) * mt_rand(4000, 12000)),
                    'list_price' => mt_rand(32, 180) * 250,
                    'stocked_on' => $today->subDays($age),
                    'status' => $roll <= 85 ? VehicleStatus::Available : ($roll <= 95 ? VehicleStatus::Reserved : VehicleStatus::Sold),
                ]);

                if ($age > $threshold && mt_rand(1, 100) <= 40) {
                    $statuses = ActionStatus::cases();
                    $daysAgo = mt_rand(1, 10);
                    VehicleAction::create([
                        'vehicle_id' => $vehicle->id,
                        'status' => $statuses[mt_rand(0, count($statuses) - 1)],
                        'note' => 'Seeded example action',
                        'created_by' => 'seed@example.com',
                        'created_at' => Clock::now()->subDays($daysAgo),
                        'days_in_stock_at_action' => $age - $daysAgo,
                    ]);
                }
            }
        }

        $password = config('inventory.demo_password');
        foreach (self::DEMO_USERS as [$email, $name, $role, $access]) {
            $user = User::create(['email' => $email, 'name' => $name, 'password' => $password, 'role' => $role]);
            $user->dealerships()->attach(array_map(fn ($i) => $dealers[$i]->id, $access));
        }

        $this->command?->info("Seeded 2 dealerships x {$perDealer} vehicles and 3 demo users (password from DEMO_PASSWORD).");
    }

    private function vin(): string
    {
        $vin = '';
        for ($i = 0; $i < 17; $i++) {
            $vin .= self::VIN_CHARS[mt_rand(0, strlen(self::VIN_CHARS) - 1)];
        }

        return $vin;
    }

    /** Triangular distribution: most stock is young, with a long tail of older stock. */
    private function triangular(float $low, float $high, float $mode): int
    {
        $u = mt_rand() / mt_getrandmax();
        $c = ($mode - $low) / ($high - $low);

        return (int) ($u < $c
            ? $low + sqrt($u * ($high - $low) * ($mode - $low))
            : $high - sqrt((1 - $u) * ($high - $low) * ($high - $mode)));
    }
}
