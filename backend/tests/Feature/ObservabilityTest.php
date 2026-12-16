<?php

namespace Tests\Feature;

use App\Models\Dealership;
use App\Models\User;
use App\Support\Metrics;
use App\Support\Tracing;
use Database\Factories\UserFactory;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use Tests\TestCase;

class ObservabilityTest extends TestCase
{
    public function test_metrics_endpoint_is_public_and_in_prometheus_format(): void
    {
        $this->get('/metrics')->assertOk()->assertHeader('Content-Type', 'text/plain; version=0.0.4; charset=utf-8');
    }

    public function test_requests_are_counted_by_route_template_not_raw_path(): void
    {
        [$a] = $this->dealers();
        $this->signInAdmin();
        $v = $this->vehicle($a, 120);
        $this->getJson("/api/v1/dealerships/{$a}/vehicles/{$v}")->assertOk();

        $body = $this->get('/metrics')->getContent();
        $this->assertStringContainsString('http_requests_total{method="GET",route="/api/v1/dealerships/{dealership}/vehicles/{vehicle}",status="200"} 1', $body);
        $this->assertStringContainsString('http_request_duration_seconds_count{method="GET",route="/api/v1/dealerships/{dealership}/vehicles/{vehicle}"} 1', $body);
        $this->assertStringNotContainsString("/vehicles/{$v}\"", $body);
    }

    public function test_business_gauges_report_aging_stock_per_dealership(): void
    {
        [$a] = $this->dealers();
        $this->vehicle($a, 120);
        $this->vehicle($a, 91);
        $this->vehicle($a, 90);
        $this->vehicle($a, 200, ['status' => 'SOLD']);
        $name = Dealership::find($a)->name;

        $body = $this->get('/metrics')->getContent();
        $this->assertStringContainsString("inventory_vehicles_in_stock{dealership=\"{$name}\"} 3", $body);
        $this->assertStringContainsString("inventory_aging_vehicles{dealership=\"{$name}\"} 2", $body);
        $this->assertStringContainsString("inventory_aging_without_action{dealership=\"{$name}\"} 2", $body);
    }

    public function test_logins_and_logged_actions_are_counted(): void
    {
        [$a] = $this->dealers();
        $user = User::factory()->groupAdmin()->create();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnauthorized();
        $token = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => UserFactory::PASSWORD])->json('access_token');
        $v = $this->vehicle($a, 120);
        $this->withToken($token)->postJson("/api/v1/dealerships/{$a}/vehicles/{$v}/actions", ['status' => 'WHOLESALE'])->assertCreated();

        $all = app(Metrics::class)->all();
        $this->assertSame(1.0, $all['auth_logins_total{result="bad_password"}']);
        $this->assertSame(1.0, $all['auth_logins_total{result="success"}']);
        $this->assertSame(1.0, $all['inventory_actions_logged_total{status="WHOLESALE"}']);
    }

    public function test_responses_say_which_replica_served_them(): void
    {
        $this->get('/health/live')->assertHeader('X-Served-By', gethostname());
    }

    public function test_a_request_produces_a_server_span_with_sql_child_spans(): void
    {
        $exporter = new InMemoryExporter;
        $this->app->instance(Tracing::class, new Tracing($exporter, 'test', batch: false));
        [$a] = $this->dealers();
        $this->signInAdmin();

        $this->getJson("/api/v1/dealerships/{$a}/summary", ['traceparent' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'])->assertOk();

        $spans = $exporter->getSpans();
        $server = collect($spans)->first(fn ($s) => $s->getKind() === SpanKind::KIND_SERVER);
        $this->assertNotNull($server);
        $this->assertSame('GET /api/v1/dealerships/{dealership}/summary', $server->getName());
        $this->assertSame('0af7651916cd43dd8448eb211c80319c', $server->getTraceId(), 'continues the caller\'s trace');
        $this->assertSame(200, $server->getAttributes()->get('http.response.status_code'));
        $queries = collect($spans)->filter(fn ($s) => $s->getName() === 'db.query');
        $this->assertNotEmpty($queries);
        $this->assertTrue($queries->every(fn ($s) => $s->getParentSpanId() === $server->getSpanId()));
    }

    public function test_health_and_metrics_are_not_traced(): void
    {
        $exporter = new InMemoryExporter;
        $this->app->instance(Tracing::class, new Tracing($exporter, 'test', batch: false));

        $this->get('/health/ready')->assertOk();
        $this->get('/metrics')->assertOk();

        $this->assertSame([], $exporter->getSpans());
    }

    public function test_reads_can_go_to_a_replica_and_writes_to_the_primary(): void
    {
        $pgsql = config('database.connections.pgsql');
        $this->assertTrue($pgsql['sticky'], 'a request reads its own writes');
        $this->assertArrayHasKey('read', $pgsql);
        $this->assertArrayHasKey('write', $pgsql);
    }
}
