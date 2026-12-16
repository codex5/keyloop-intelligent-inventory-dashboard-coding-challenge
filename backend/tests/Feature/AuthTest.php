<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Login, logout, token checks, lockout, and dealership-level access control. */
class AuthTest extends TestCase
{
    private function loginAs(string $email, string $password = UserFactory::PASSWORD)
    {
        return $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password]);
    }

    /** Log in through the API and return the bearer token. */
    private function token(string $email): string
    {
        return $this->loginAs($email)->assertOk()->json('access_token');
    }

    /** A fresh request with only this token (no state carried over from earlier calls). */
    private function bearer(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }

    // -- login --------------------------------------------------------------------

    public function test_login_returns_token_user_and_expiry(): void
    {
        [$a] = $this->dealers();
        $u = User::factory()->create(['email' => 'nia@test.example']);
        $u->dealerships()->attach($a);
        $r = $this->loginAs('  NIA@test.example ')->assertOk(); // trimmed, case-insensitive
        $r->assertJsonPath('token_type', 'bearer')
            ->assertJsonPath('user.email', 'nia@test.example')
            ->assertJsonPath('user.role', 'MANAGER')
            ->assertJsonPath('user.dealership_ids', [$a])
            ->assertJsonPath('expires_at', '2026-06-30T20:00:00.000000Z');
        $this->assertGreaterThan(40, strlen($r->json('access_token')));
    }

    public function test_wrong_password_and_unknown_email_get_the_same_answer(): void
    {
        $u = User::factory()->create();
        $wrong = $this->loginAs($u->email, 'nope')->assertUnauthorized();
        $unknown = $this->loginAs('nobody@test.example', 'nope')->assertUnauthorized();
        $this->assertSame($wrong->json('detail'), $unknown->json('detail'));
    }

    public function test_inactive_user_cannot_log_in(): void
    {
        $u = User::factory()->create(['is_active' => false]);
        $this->loginAs($u->email)->assertUnauthorized();
    }

    public function test_tokens_and_passwords_are_stored_only_as_hashes(): void
    {
        $u = User::factory()->create();
        $token = $this->token($u->email);
        [, $secret] = explode('|', $token, 2);
        $stored = DB::table('personal_access_tokens')->value('token');
        $this->assertSame(hash('sha256', $secret), $stored);
        $this->assertNotSame(UserFactory::PASSWORD, $u->fresh()->password);
    }

    public function test_account_locks_after_five_failures_then_unlocks(): void
    {
        $u = User::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            $this->loginAs($u->email, 'wrong')->assertUnauthorized();
        }
        $this->loginAs($u->email)->assertStatus(423); // even the right password, while locked

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(16));
        $this->loginAs($u->email)->assertOk();
        $this->assertSame(0, $u->fresh()->failed_login_count);
    }

    public function test_successful_login_resets_failure_count(): void
    {
        $u = User::factory()->create();
        for ($i = 0; $i < 4; $i++) {
            $this->loginAs($u->email, 'wrong');
        }
        $this->loginAs($u->email)->assertOk();
        $this->assertSame(0, $u->fresh()->failed_login_count);
    }

    public function test_login_payload_is_validated(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => 'a@b.c'])->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', ['password' => 'x'])->assertUnprocessable();
    }

    // -- tokens on API calls --------------------------------------------------------

    public function test_every_api_endpoint_requires_a_token(): void
    {
        foreach ([
            '/api/v1/dealerships', '/api/v1/dealerships/1/vehicles', '/api/v1/dealerships/1/aging-stock',
            '/api/v1/dealerships/1/summary', '/api/v1/dealerships/1/facets', '/api/v1/dealerships/1/vehicles/1',
            '/api/v1/dealerships/1/vehicles/1/actions', '/api/v1/auth/me',
        ] as $path) {
            $this->getJson($path)
                ->assertUnauthorized()
                ->assertHeader('WWW-Authenticate', 'Bearer')
                ->assertHeader('Content-Type', 'application/problem+json');
        }
        $this->postJson('/api/v1/dealerships/1/vehicles/1/actions', ['status' => 'WHOLESALE'])->assertUnauthorized();
        $this->postJson('/api/v1/auth/logout')->assertUnauthorized();
    }

    public function test_bad_tokens_are_rejected(): void
    {
        foreach (['Bearer not-a-real-token', 'Bearer 1|forged', 'Basic dXNlcjpwYXNz'] as $header) {
            $this->withHeader('Authorization', $header)->getJson('/api/v1/dealerships')->assertUnauthorized();
        }
    }

    public function test_expired_token_is_rejected(): void
    {
        $u = User::factory()->groupAdmin()->create();
        $token = $this->token($u->email);
        $this->bearer($token)->getJson('/api/v1/auth/me')->assertOk();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(481));
        Carbon::setTestNow(Carbon::now()->addMinutes(481));
        $this->bearer($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_health_probes_stay_public(): void
    {
        $this->get('/health/live')->assertOk();
        $this->get('/health/ready')->assertOk();
    }

    // -- logout -----------------------------------------------------------------------

    public function test_logout_revokes_only_that_token(): void
    {
        $u = User::factory()->groupAdmin()->create();
        $laptop = $this->token($u->email);
        $phone = $this->token($u->email);
        $this->bearer($laptop)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->bearer($laptop)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->bearer($laptop)->postJson('/api/v1/auth/logout')->assertUnauthorized();
        $this->bearer($phone)->getJson('/api/v1/auth/me')->assertOk();
    }

    // -- who am I and dealership access ---------------------------------------------

    public function test_group_admin_sees_every_dealership(): void
    {
        $ids = $this->dealers();
        $u = User::factory()->groupAdmin()->create();
        $t = $this->token($u->email);
        $this->assertSame($ids, array_column($this->bearer($t)->getJson('/api/v1/dealerships')->json(), 'id'));
        $this->bearer($t)->getJson('/api/v1/auth/me')->assertJsonPath('dealership_ids', $ids);
    }

    public function test_manager_sees_only_their_dealership(): void
    {
        [$a, $b] = $this->dealers();
        $mine = $this->vehicle($a, 120);
        $theirs = $this->vehicle($b, 120);
        $u = User::factory()->create(['role' => UserRole::Manager]);
        $u->dealerships()->attach($a);
        $t = $this->token($u->email);

        $this->assertSame([$a], array_column($this->bearer($t)->getJson('/api/v1/dealerships')->json(), 'id'));
        $this->bearer($t)->getJson("/api/v1/dealerships/{$a}/vehicles")->assertJsonPath('total', 1);
        // Another dealership looks exactly like one that does not exist.
        foreach (["/api/v1/dealerships/{$b}/vehicles", "/api/v1/dealerships/{$b}/summary", "/api/v1/dealerships/{$b}/vehicles/{$theirs}"] as $path) {
            $this->bearer($t)->getJson($path)->assertNotFound()->assertJsonPath('detail', "Dealership {$b} does not exist.");
        }
        $this->bearer($t)->postJson("/api/v1/dealerships/{$b}/vehicles/{$theirs}/actions", ['status' => 'WHOLESALE'])->assertNotFound();
        $this->bearer($t)->postJson("/api/v1/dealerships/{$a}/vehicles/{$mine}/actions", ['status' => 'WHOLESALE'])
            ->assertCreated()->assertJsonPath('created_by', $u->email);
    }
}
