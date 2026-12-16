<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Requirement 1 (filterable inventory) and requirement 2 (aging stock identified). */
class VehiclesApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signInAdmin();
    }

    public function test_lists_only_the_requested_dealerships_stock(): void
    {
        [$a, $b] = $this->dealers();
        $mine = $this->vehicle($a, 10);
        $this->vehicle($b, 10);
        $r = $this->getJson("/api/v1/dealerships/{$a}/vehicles")->assertOk();
        $this->assertSame([$mine], $this->ids($r));
        $r->assertJsonPath('total', 1);
    }

    public function test_unknown_dealership_is_a_404_problem(): void
    {
        $this->getJson('/api/v1/dealerships/999/vehicles')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('title', 'Not found')
            ->assertJsonStructure(['request_id']);
    }

    public function test_each_vehicle_reports_days_in_stock_and_aging_flag(): void
    {
        [$a] = $this->dealers();
        $fresh = $this->vehicle($a, 90);
        $old = $this->vehicle($a, 91);
        $items = collect($this->getJson("/api/v1/dealerships/{$a}/vehicles")->json('items'))->keyBy('id');
        $this->assertSame([90, false], [$items[$fresh]['days_in_stock'], $items[$fresh]['is_aging']]);
        $this->assertSame([91, true], [$items[$old]['days_in_stock'], $items[$old]['is_aging']]);
    }

    public function test_default_sort_is_oldest_first(): void
    {
        [$a] = $this->dealers();
        [$v10, $v200, $v50] = [$this->vehicle($a, 10), $this->vehicle($a, 200), $this->vehicle($a, 50)];
        $this->assertSame([$v200, $v50, $v10], $this->ids($this->getJson("/api/v1/dealerships/{$a}/vehicles")));
        $this->assertSame([$v10, $v50, $v200], $this->ids($this->getJson("/api/v1/dealerships/{$a}/vehicles?sort=age_asc")));
    }

    public function test_price_sorts(): void
    {
        [$a] = $this->dealers();
        $cheap = $this->vehicle($a, 5, ['list_price' => 9000]);
        $dear = $this->vehicle($a, 5, ['list_price' => 30000]);
        $this->assertSame([$dear, $cheap], $this->ids($this->getJson("/api/v1/dealerships/{$a}/vehicles?sort=price_desc")));
        $this->assertSame([$cheap, $dear], $this->ids($this->getJson("/api/v1/dealerships/{$a}/vehicles?sort=price_asc")));
    }

    public function test_make_and_model_filters_are_case_insensitive(): void
    {
        [$a] = $this->dealers();
        $focus = $this->vehicle($a, 5, ['make' => 'Ford', 'model' => 'Focus']);
        $this->vehicle($a, 5, ['make' => 'Ford', 'model' => 'Kuga']);
        $this->vehicle($a, 5, ['make' => 'Kia', 'model' => 'Niro']);
        $this->assertSame([$focus], $this->ids($this->getJson("/api/v1/dealerships/{$a}/vehicles?make=ford&model=FOCUS")));
        $this->getJson("/api/v1/dealerships/{$a}/vehicles?make=Ford")->assertJsonPath('total', 2);
    }

    public function test_age_range_is_inclusive(): void
    {
        [$a] = $this->dealers();
        [, $v30, $v60] = [$this->vehicle($a, 29), $this->vehicle($a, 30), $this->vehicle($a, 60), $this->vehicle($a, 61)];
        $r = $this->getJson("/api/v1/dealerships/{$a}/vehicles?min_age_days=30&max_age_days=60");
        $this->assertEqualsCanonicalizing([$v30, $v60], $this->ids($r));
    }

    public function test_aging_filter_and_aging_stock_endpoint(): void
    {
        [$a] = $this->dealers();
        $this->vehicle($a, 90);
        [$old1, $old2] = [$this->vehicle($a, 91), $this->vehicle($a, 150)];
        $this->assertSame([$old2, $old1], $this->ids($this->getJson("/api/v1/dealerships/{$a}/vehicles?aging=true")));
        $r = $this->getJson("/api/v1/dealerships/{$a}/aging-stock");
        $this->assertSame([$old2, $old1], $this->ids($r));
        $r->assertJsonPath('aging_threshold_days', 90);
    }

    public function test_sold_vehicles_are_hidden_unless_asked_for(): void
    {
        [$a] = $this->dealers();
        $live = $this->vehicle($a, 10);
        $sold = $this->vehicle($a, 10, ['status' => 'SOLD']);
        $this->assertSame([$live], $this->ids($this->getJson("/api/v1/dealerships/{$a}/vehicles")));
        $this->assertEqualsCanonicalizing([$live, $sold], $this->ids($this->getJson("/api/v1/dealerships/{$a}/vehicles?include_sold=true")));
        $this->assertSame([$sold], $this->ids($this->getJson("/api/v1/dealerships/{$a}/vehicles?vehicle_status=SOLD")));
    }

    public function test_pagination(): void
    {
        [$a] = $this->dealers();
        $created = array_map(fn ($i) => $this->vehicle($a, 100 - $i), range(0, 4));
        $p1 = $this->getJson("/api/v1/dealerships/{$a}/vehicles?page_size=2");
        $p3 = $this->getJson("/api/v1/dealerships/{$a}/vehicles?page_size=2&page=3");
        $this->assertSame(array_slice($created, 0, 2), $this->ids($p1));
        $this->assertSame(array_slice($created, 4), $this->ids($p3));
        $p1->assertJsonPath('total', 5)->assertJsonPath('page', 1)->assertJsonPath('page_size', 2);
    }

    public function test_invalid_query_parameters_are_rejected(): void
    {
        [$a] = $this->dealers();
        foreach (['page=0', 'page_size=1000', 'min_age_days=-1', 'sort=nope', 'aging=maybe', 'action_status=BOGUS'] as $q) {
            $this->getJson("/api/v1/dealerships/{$a}/vehicles?{$q}")
                ->assertUnprocessable()
                ->assertHeader('Content-Type', 'application/problem+json');
        }
    }

    public function test_single_vehicle_is_scoped_to_its_dealership(): void
    {
        [$a, $b] = $this->dealers();
        $v = $this->vehicle($a, 100);
        $this->getJson("/api/v1/dealerships/{$a}/vehicles/{$v}")->assertOk()->assertJsonPath('is_aging', true);
        $this->getJson("/api/v1/dealerships/{$b}/vehicles/{$v}")->assertNotFound();
    }

    public function test_facets_group_models_by_make(): void
    {
        [$a] = $this->dealers();
        $this->vehicle($a, 1, ['make' => 'Ford', 'model' => 'Kuga']);
        $this->vehicle($a, 1, ['make' => 'Ford', 'model' => 'Focus']);
        $this->vehicle($a, 1, ['make' => 'Ford', 'model' => 'Focus']);
        $this->vehicle($a, 1, ['make' => 'Kia', 'model' => 'Niro']);
        $this->getJson("/api/v1/dealerships/{$a}/facets")->assertExactJson([
            ['make' => 'Ford', 'models' => ['Focus', 'Kuga'], 'count' => 3],
            ['make' => 'Kia', 'models' => ['Niro'], 'count' => 1],
        ]);
    }
}
