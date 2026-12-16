<?php

namespace App\Services;

use App\Enums\VehicleStatus;
use App\Models\Dealership;
use App\Models\Vehicle;
use App\Support\Metrics;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Pulls each dealership's stock from the dealer management system (DMS), the system of
 * record for stock, and upserts it by VIN. Running it twice changes nothing the second time.
 * Vehicles the feed does not mention are left as they are (the feed can be partial).
 */
class DmsImporter
{
    public function __construct(private readonly Http $http, private readonly Metrics $metrics) {}

    /** @return array{created: int, updated: int, sold: int, unchanged: int, skipped: int} */
    public function run(string $baseUrl, int $timeoutSeconds = 10): array
    {
        $totals = ['created' => 0, 'updated' => 0, 'sold' => 0, 'unchanged' => 0, 'skipped' => 0];
        try {
            foreach (Dealership::query()->orderBy('id')->get() as $dealership) {
                $feed = $this->http->timeout($timeoutSeconds)->retry(2, 200, throw: false)
                    ->acceptJson()->get(rtrim($baseUrl, '/')."/dealers/{$dealership->id}/stock");
                if (! $feed->successful()) {
                    throw new RuntimeException("DMS answered {$feed->status()} for dealership {$dealership->id}");
                }
                foreach ((array) $feed->json('vehicles', []) as $record) {
                    $totals[$this->upsert($dealership, (array) $record)]++;
                }
            }
        } catch (\Throwable $e) {
            $this->metrics->increment('dms_import_runs_total', ['result' => 'failure']);
            Log::error('dms import failed', ['error' => $e->getMessage()]);
            throw $e;
        }

        $this->metrics->increment('dms_import_runs_total', ['result' => 'success']);
        foreach (['created', 'updated', 'sold'] as $change) {
            if ($totals[$change] > 0) {
                $this->metrics->increment('dms_vehicles_imported_total', ['change' => $change], $totals[$change]);
            }
        }
        Log::info('dms import finished', $totals);

        return $totals;
    }

    /** @return 'created'|'updated'|'sold'|'unchanged'|'skipped' */
    private function upsert(Dealership $dealership, array $record): string
    {
        $v = Validator::make($record, [
            'vin' => ['required', 'string', 'size:17', 'alpha_num'],
            'make' => ['required', 'string', 'max:60'],
            'model' => ['required', 'string', 'max:60'],
            'year' => ['required', 'integer', 'between:1980,2100'],
            'trim' => ['nullable', 'string', 'max:60'],
            'colour' => ['nullable', 'string', 'max:40'],
            'mileage' => ['required', 'integer', 'min:0'],
            'list_price' => ['required', 'integer', 'min:0'],
            'stocked_on' => ['required', 'date_format:Y-m-d'],
            'status' => ['required', Rule::enum(VehicleStatus::class)],
        ]);
        if ($v->fails()) {
            Log::warning('dms record skipped', ['vin' => $record['vin'] ?? null, 'errors' => $v->errors()->all()]);

            return 'skipped';
        }
        $data = $v->validated();
        $data['vin'] = strtoupper($data['vin']);

        return DB::transaction(function () use ($dealership, $data) {
            $vehicle = Vehicle::query()->useWritePdo()->where('vin', $data['vin'])->lockForUpdate()->first();
            if ($vehicle === null) {
                Vehicle::create($data + ['dealership_id' => $dealership->id]);

                return 'created';
            }
            if ($vehicle->dealership_id !== $dealership->id) {
                Log::warning('dms record skipped', ['vin' => $data['vin'], 'reason' => 'VIN belongs to another dealership']);

                return 'skipped';
            }
            $wasSold = $vehicle->status === VehicleStatus::Sold;
            $vehicle->fill($data);
            if (! $vehicle->isDirty()) {
                return 'unchanged';
            }
            $vehicle->save();

            return ! $wasSold && $vehicle->status === VehicleStatus::Sold ? 'sold' : 'updated';
        });
    }
}
