<?php

namespace Tests\Feature;

use App\Models\Vehicle;
use App\Models\VehicleAction;
use App\Services\InventoryService;
use Tests\TestCase;

/** Requirement 3: log and persist a status / proposed action for each aging vehicle. */
class ActionsApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signInAdmin();
    }

    private function postAction(int $d, int $v, array $body = [], ?string $key = null)
    {
        $headers = $key === null ? [] : ['Idempotency-Key' => $key];

        return $this->postJson("/api/v1/dealerships/{$d}/vehicles/{$v}/actions", $body + ['status' => 'PRICE_REDUCTION_PLANNED'], $headers);
    }

    public function test_action_on_aging_vehicle_is_persisted_and_becomes_current(): void
    {
        [$a] = $this->dealers();
        $v = $this->vehicle($a, 120);
        $r = $this->postAction($a, $v, ['note' => '  Drop by £500 this weekend  '])->assertCreated();
        $r->assertJsonPath('status', 'PRICE_REDUCTION_PLANNED')
            ->assertJsonPath('note', 'Drop by £500 this weekend')
            ->assertJsonPath('days_in_stock_at_action', 120)
            ->assertJsonPath('created_by', 'admin@test.example');
        $this->assertSame(1, VehicleAction::where('vehicle_id', $v)->count());
        $this->getJson("/api/v1/dealerships/{$a}/vehicles/{$v}")->assertJsonPath('current_action.id', $r->json('id'));
        $this->assertStringEndsWith('Z', $r->json('created_at'));
    }

    public function test_history_is_kept_newest_first_and_latest_is_current(): void
    {
        [$a] = $this->dealers();
        $v = $this->vehicle($a, 120);
        $first = $this->postAction($a, $v, ['status' => 'UNDER_REVIEW'])->json('id');
        $second = $this->postAction($a, $v, ['status' => 'SEND_TO_AUCTION'])->json('id');
        $history = $this->getJson("/api/v1/dealerships/{$a}/vehicles/{$v}/actions")->json();
        $this->assertSame([$second, $first], array_column($history, 'id'));
        $this->getJson("/api/v1/dealerships/{$a}/aging-stock")->assertJsonPath('items.0.current_action.status', 'SEND_TO_AUCTION');
    }

    public function test_cannot_log_action_for_non_aging_vehicle(): void
    {
        [$a] = $this->dealers();
        $v = $this->vehicle($a, 90); // exactly at the threshold: not aging
        $r = $this->postAction($a, $v)->assertStatus(409);
        $this->assertStringContainsString('aging stock', $r->json('detail'));
    }

    public function test_cannot_log_action_for_sold_vehicle(): void
    {
        [$a] = $this->dealers();
        $this->postAction($a, $this->vehicle($a, 200, ['status' => 'SOLD']))->assertStatus(409);
    }

    public function test_cannot_log_action_on_another_dealers_vehicle(): void
    {
        [$a, $b] = $this->dealers();
        $this->postAction($b, $this->vehicle($a, 200))->assertNotFound();
    }

    public function test_invalid_payloads_are_rejected(): void
    {
        [$a] = $this->dealers();
        $v = $this->vehicle($a, 200);
        $this->postAction($a, $v, ['status' => 'MAKE_IT_DISAPPEAR'])->assertUnprocessable();
        $this->postAction($a, $v, ['note' => str_repeat('x', 2001)])->assertUnprocessable();
        // Identity comes from the token only; a body field cannot override it.
        $this->postAction($a, $v, ['created_by' => 'someone-else@example.com'])
            ->assertUnprocessable()->assertJsonValidationErrors(['created_by']);
    }

    public function test_filter_by_current_action_status(): void
    {
        [$a] = $this->dealers();
        $untouched = $this->vehicle($a, 150);
        $reduced = $this->vehicle($a, 140);
        $auctioned = $this->vehicle($a, 130);
        $this->postAction($a, $reduced);
        $this->postAction($a, $auctioned);
        $this->postAction($a, $auctioned, ['status' => 'SEND_TO_AUCTION']); // latest wins
        $q = fn ($s) => $this->ids($this->getJson("/api/v1/dealerships/{$a}/vehicles?aging=true&action_status={$s}"));
        $this->assertSame([$untouched], $q('NONE'));
        $this->assertSame([$reduced], $q('PRICE_REDUCTION_PLANNED'));
        $this->assertSame([$auctioned], $q('SEND_TO_AUCTION'));
    }

    public function test_summary_counts_aging_stock_and_open_work(): void
    {
        [$a] = $this->dealers();
        $this->vehicle($a, 10, ['list_price' => 10000]);
        $v1 = $this->vehicle($a, 100, ['list_price' => 20000]);
        $this->vehicle($a, 200, ['list_price' => 30000]);
        $this->vehicle($a, 300, ['list_price' => 99999, 'status' => 'SOLD']); // excluded
        $this->postAction($a, $v1, ['status' => 'PROMOTION_PLANNED']);

        $s = $this->getJson("/api/v1/dealerships/{$a}/summary")->assertOk()->json();
        $this->assertSame(3, $s['total_vehicles']);
        $this->assertSame(60000, $s['total_stock_value']);
        $this->assertSame(2, $s['aging_vehicles']);
        $this->assertSame(50000, $s['aging_stock_value']);
        $this->assertSame(1, $s['aging_without_action']);
        $this->assertSame(200, $s['oldest_days_in_stock']);
        $this->assertEqualsCanonicalizing(['PROMOTION_PLANNED' => 1, 'NONE' => 1], $s['actions_by_status']);
    }

    public function test_summary_follows_the_same_filters_as_the_vehicle_list(): void
    {
        [$a] = $this->dealers();
        $this->vehicle($a, 10, ['make' => 'Ford', 'list_price' => 10000]);
        $fordAging = $this->vehicle($a, 150, ['make' => 'Ford', 'list_price' => 20000]);
        $this->vehicle($a, 200, ['make' => 'Kia', 'list_price' => 30000]);
        $this->vehicle($a, 300, ['make' => 'Ford', 'list_price' => 99999, 'status' => 'SOLD']); // excluded
        $this->postAction($a, $fordAging, ['status' => 'SEND_TO_AUCTION']);

        $s = $this->getJson("/api/v1/dealerships/{$a}/summary?make=ford")->assertOk()->json();
        $this->assertSame(2, $s['total_vehicles']);
        $this->assertSame(30000, $s['total_stock_value']);
        $this->assertSame(1, $s['aging_vehicles']);
        $this->assertSame(20000, $s['aging_stock_value']);
        $this->assertSame(0, $s['aging_without_action']);
        $this->assertSame(150, $s['oldest_days_in_stock']);
        $this->assertEqualsCanonicalizing(['SEND_TO_AUCTION' => 1], $s['actions_by_status']);

        $list = $this->getJson("/api/v1/dealerships/{$a}/vehicles?make=ford&max_age_days=30")->json('total');
        $s = $this->getJson("/api/v1/dealerships/{$a}/summary?make=ford&max_age_days=30")->json();
        $this->assertSame($list, $s['total_vehicles']);
        $this->assertSame(1, $s['total_vehicles']);
        $this->assertSame(0, $s['aging_vehicles']);

        $s = $this->getJson("/api/v1/dealerships/{$a}/summary?make=nobody")->json();
        $this->assertSame(0, $s['total_vehicles']);
        $this->assertNull($s['oldest_days_in_stock']);

        $this->getJson("/api/v1/dealerships/{$a}/summary?min_age_days=-1")->assertStatus(422);
    }

    // -- retry safety (Idempotency-Key) ------------------------------------------------

    public function test_retry_with_same_key_does_not_duplicate(): void
    {
        [$a] = $this->dealers();
        $v = $this->vehicle($a, 120);
        $first = $this->postAction($a, $v, [], 'req-1')->assertCreated();
        $retry = $this->postAction($a, $v, [], 'req-1')->assertOk()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json('id'), $retry->json('id'));
        $this->assertSame(1, VehicleAction::where('vehicle_id', $v)->count());
    }

    public function test_reusing_a_key_for_a_different_action_is_rejected(): void
    {
        [$a] = $this->dealers();
        $v = $this->vehicle($a, 120);
        $this->postAction($a, $v, [], 'req-1');
        $r = $this->postAction($a, $v, ['status' => 'SEND_TO_AUCTION'], 'req-1')->assertUnprocessable();
        $this->assertStringContainsString('Idempotency-Key', $r->json('detail'));
    }

    public function test_same_key_on_different_vehicles_is_independent(): void
    {
        [$a] = $this->dealers();
        $this->postAction($a, $this->vehicle($a, 120), [], 'req-1')->assertCreated();
        $this->postAction($a, $this->vehicle($a, 130), [], 'req-1')->assertCreated();
    }

    public function test_replay_still_succeeds_after_the_vehicle_is_sold(): void
    {
        [$a] = $this->dealers();
        $v = $this->vehicle($a, 120);
        $first = $this->postAction($a, $v, [], 'req-1')->json('id');
        Vehicle::whereKey($v)->update(['status' => 'SOLD']);
        $this->assertSame($first, $this->postAction($a, $v, [], 'req-1')->assertOk()->json('id'));
    }

    public function test_losing_a_race_on_the_same_key_returns_the_winner(): void
    {
        [$a] = $this->dealers();
        $v = $this->vehicle($a, 120);
        $first = $this->postAction($a, $v, [], 'race')->json('id');

        // Simulate the race: the key check misses once, so the insert hits the unique constraint.
        $this->app->bind(InventoryService::class, fn () => new class(90) extends InventoryService
        {
            private int $calls = 0;

            protected function findByKey(int $vehicleId, string $key): ?VehicleAction
            {
                return ++$this->calls === 1 ? null : parent::findByKey($vehicleId, $key);
            }
        });

        $this->assertSame($first, $this->postAction($a, $v, [], 'race')->assertOk()->json('id'));
        $this->assertSame(1, VehicleAction::where('vehicle_id', $v)->count());
    }

    public function test_actions_without_a_key_are_not_deduplicated(): void
    {
        [$a] = $this->dealers();
        $v = $this->vehicle($a, 120);
        $this->postAction($a, $v)->assertCreated();
        $this->postAction($a, $v)->assertCreated();
    }
}
