<?php

namespace Tests;

use App\Models\Dealership;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Sanctum\Sanctum;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** "Today" is pinned so aging results are deterministic. */
    public const TODAY = '2026-06-30';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY.' 12:00:00');
        CarbonImmutable::setTestNow(self::TODAY.' 12:00:00');
        $this->withHeader('Accept', 'application/json');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: int, 1: int} two dealership ids */
    protected function dealers(): array
    {
        return [Dealership::factory()->create()->id, Dealership::factory()->create()->id];
    }

    protected function vehicle(int $dealershipId, int $age, array $attrs = []): int
    {
        return Vehicle::factory()->age($age)->create(['dealership_id' => $dealershipId] + $attrs)->id;
    }

    /** Sign in as a group admin (sees every dealership). */
    protected function signInAdmin(): User
    {
        $user = User::factory()->groupAdmin()->create(['email' => 'admin@test.example']);
        Sanctum::actingAs($user);

        return $user;
    }

    /** @return list<int> */
    protected function ids($response): array
    {
        return array_column($response->json('items'), 'id');
    }
}
