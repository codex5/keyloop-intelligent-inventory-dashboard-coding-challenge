<?php

namespace App\Providers;

use App\Services\InventoryService;
use App\Support\Metrics;
use App\Support\Tracing;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(InventoryService::class, fn () => new InventoryService(
            (int) config('inventory.aging_threshold_days'),
        ));
        $this->app->singleton(Metrics::class, fn () => new Metrics(
            (string) config('inventory.metrics.store'),
            (string) config('inventory.metrics.redis_key'),
        ));
        $this->app->singleton(Tracing::class, function () {
            $endpoint = config('inventory.tracing.otlp_endpoint');

            return $endpoint
                ? Tracing::otlp($endpoint, (string) config('inventory.tracing.service_name'))
                : new Tracing(null, '');
        });
    }

    public function boot(): void
    {
        // Every SQL query becomes a child span of the request, labelled with the database
        // node that ran it (primary for writes, replica for reads).
        DB::listen(function (QueryExecuted $q) {
            $tracing = $this->app->make(Tracing::class);
            if (! $tracing->enabled()) {
                return;
            }
            $config = (array) config("database.connections.{$q->connectionName}");
            $role = $q->readWriteType === 'read' ? 'read' : 'write';
            $host = $config[$role]['host'][0] ?? $config['host'] ?? null;
            $tracing->recordQuery($q->sql, (float) $q->time, $q->connection->getDriverName(), $q->readWriteType, is_string($host) ? $host : null);
        });
    }
}
