<?php

use App\Domain\Aging;
use App\Enums\VehicleStatus;
use App\Models\Dealership;
use App\Support\Clock;
use App\Support\Metrics;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// Liveness: the process is up. Readiness: it can reach the database.
Route::get('/health/live', fn () => ['status' => 'ok']);
Route::get('/health/ready', function () {
    try {
        DB::select('SELECT 1');
    } catch (Throwable) {
        return response()->json(['status' => 'unavailable'], 503);
    }

    return ['status' => 'ok'];
});

// Prometheus scrape endpoint: request counters and latency (shared across replicas through
// Redis) plus business gauges read from the database at scrape time.
Route::get('/metrics', function (Metrics $metrics) {
    $cutoff = Aging::agingCutoff(Clock::today(), (int) config('inventory.aging_threshold_days'))->toDateString();
    $gauges = ['inventory_vehicles_in_stock' => ['Unsold vehicles per dealership', []],
        'inventory_aging_vehicles' => ['Aging vehicles (more than the threshold) per dealership', []],
        'inventory_aging_without_action' => ['Aging vehicles with no action logged yet', []]];
    try {
        foreach (Dealership::query()->orderBy('id')->get() as $d) {
            $stock = $d->vehicles()->where('status', '!=', VehicleStatus::Sold);
            $labels = ['dealership' => $d->name];
            $gauges['inventory_vehicles_in_stock'][1][Metrics::series('inventory_vehicles_in_stock', $labels)] = (clone $stock)->count();
            $aging = (clone $stock)->whereDate('stocked_on', '<', $cutoff);
            $gauges['inventory_aging_vehicles'][1][Metrics::series('inventory_aging_vehicles', $labels)] = (clone $aging)->count();
            $gauges['inventory_aging_without_action'][1][Metrics::series('inventory_aging_without_action', $labels)] = (clone $aging)->doesntHave('actions')->count();
        }
    } catch (Throwable) {
        $gauges = [];   // the database is down: still serve the counters
    }

    return response($metrics->render($gauges), 200, ['Content-Type' => 'text/plain; version=0.0.4']);
});
