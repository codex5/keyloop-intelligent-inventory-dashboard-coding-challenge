<?php

namespace Tests\Feature;

use App\Enums\VehicleStatus;
use App\Models\Vehicle;
use App\Support\Metrics;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

class DmsImportTest extends TestCase
{
    private function record(string $vin, array $overrides = []): array
    {
        return $overrides + [
            'vin' => $vin, 'make' => 'Ford', 'model' => 'Puma', 'year' => 2022, 'trim' => 'SE', 'colour' => 'Blue',
            'mileage' => 12000, 'list_price' => 18500, 'stocked_on' => '2026-03-01', 'status' => 'AVAILABLE',
        ];
    }

    /** @var array<int, list<array>> dealership id => vehicles the fake DMS reports */
    private array $feeds = [];

    private bool $faked = false;

    private function fakeDms(array $feeds): void
    {
        $this->feeds = $feeds;
        if (! $this->faked) {
            $this->faked = true;
            Http::fake(function ($request) {
                preg_match('#/dealers/(\d+)/stock$#', $request->url(), $m);

                return Http::response(['vehicles' => $this->feeds[(int) $m[1]] ?? []]);
            });
        }
    }

    private function import(): PendingCommand
    {
        return $this->artisan('inventory:import-dms', ['--url' => 'http://dms.test']);
    }

    public function test_new_vehicles_are_created_for_the_right_dealership(): void
    {
        [$a, $b] = $this->dealers();
        $this->fakeDms([$a => [$this->record('AAAAAAAAAAAAAAAA1')], $b => [$this->record('BBBBBBBBBBBBBBBB1')]]);

        $this->import()->expectsOutputToContain('2 created')->assertSuccessful();

        $this->assertSame($a, Vehicle::where('vin', 'AAAAAAAAAAAAAAAA1')->value('dealership_id'));
        $this->assertSame($b, Vehicle::where('vin', 'BBBBBBBBBBBBBBBB1')->value('dealership_id'));
    }

    public function test_running_twice_changes_nothing_the_second_time(): void
    {
        [$a] = $this->dealers();
        $this->fakeDms([$a => [$this->record('AAAAAAAAAAAAAAAA1'), $this->record('AAAAAAAAAAAAAAAA2')]]);
        $this->import()->assertSuccessful();

        $this->import()->expectsOutputToContain('0 created, 0 updated, 0 sold, 2 unchanged')->assertSuccessful();
        $this->assertSame(2, Vehicle::count());
    }

    public function test_changes_and_sales_are_applied_by_vin(): void
    {
        [$a] = $this->dealers();
        $this->fakeDms([$a => [$this->record('AAAAAAAAAAAAAAAA1'), $this->record('AAAAAAAAAAAAAAAA2')]]);
        $this->import()->assertSuccessful();

        $this->fakeDms([$a => [
            $this->record('AAAAAAAAAAAAAAAA1', ['list_price' => 17000]),
            $this->record('AAAAAAAAAAAAAAAA2', ['status' => 'SOLD']),
        ]]);
        $this->import()->expectsOutputToContain('0 created, 1 updated, 1 sold')->assertSuccessful();

        $this->assertSame(17000, Vehicle::where('vin', 'AAAAAAAAAAAAAAAA1')->value('list_price'));
        $this->assertSame(VehicleStatus::Sold, Vehicle::where('vin', 'AAAAAAAAAAAAAAAA2')->first()->status);
    }

    public function test_vehicles_missing_from_the_feed_are_left_alone(): void
    {
        [$a] = $this->dealers();
        $local = $this->vehicle($a, 120);
        $this->fakeDms([$a => [$this->record('AAAAAAAAAAAAAAAA1')]]);

        $this->import()->assertSuccessful();

        $this->assertSame(VehicleStatus::Available, Vehicle::find($local)->status);
    }

    public function test_a_vin_owned_by_another_dealership_is_not_moved(): void
    {
        [$a, $b] = $this->dealers();
        $theirs = $this->vehicle($b, 30, ['vin' => 'BBBBBBBBBBBBBBBB1']);
        $this->fakeDms([$a => [$this->record('BBBBBBBBBBBBBBBB1')]]);

        $this->import()->expectsOutputToContain('1 skipped')->assertSuccessful();

        $this->assertSame($b, Vehicle::find($theirs)->dealership_id);
    }

    public function test_invalid_records_are_skipped_and_the_rest_imported(): void
    {
        [$a] = $this->dealers();
        $this->fakeDms([$a => [
            $this->record('SHORT'),
            $this->record('AAAAAAAAAAAAAAAA3', ['status' => 'SCRAPPED']),
            $this->record('AAAAAAAAAAAAAAAA1'),
        ]]);

        $this->import()->expectsOutputToContain('1 created, 0 updated, 0 sold, 0 unchanged, 2 skipped')->assertSuccessful();
    }

    public function test_dms_outage_fails_the_run_and_is_counted(): void
    {
        $this->dealers();
        Http::fake(['*' => Http::response('down', 503)]);

        $this->import()->expectsOutputToContain('DMS import failed')->assertFailed();

        $this->assertSame(0, Vehicle::count());
        $this->assertSame(1.0, app(Metrics::class)->all()['dms_import_runs_total{result="failure"}'] ?? null);
    }

    public function test_without_a_dms_configured_nothing_happens(): void
    {
        config(['inventory.dms.base_url' => null]);
        Http::fake();

        $this->artisan('inventory:import-dms')->expectsOutputToContain('No DMS configured')->assertSuccessful();
        Http::assertNothingSent();
    }
}
