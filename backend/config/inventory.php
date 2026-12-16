<?php

return [
    // Vehicles in stock for more than this many days are "aging stock".
    'aging_threshold_days' => (int) env('INVENTORY_AGING_THRESHOLD_DAYS', 90),
    'default_page_size' => 25,
    'max_page_size' => 100,

    'auth' => [
        'max_failed_logins' => (int) env('AUTH_MAX_FAILED_LOGINS', 5),
        'lockout_minutes' => (int) env('AUTH_LOCKOUT_MINUTES', 15),
    ],

    // Password the demo seeder gives the demo users. Local demo data only.
    'demo_password' => env('DEMO_PASSWORD', 'demo-password-123'),
    'demo_vehicles_per_dealer' => (int) env('DEMO_VEHICLES_PER_DEALER', 60),

    // Prometheus metrics. "redis" shares counters between API replicas (Docker);
    // "memory" keeps them per process (tests, `php artisan serve`).
    'metrics' => [
        'store' => env('METRICS_STORE', 'memory'),
        'redis_key' => 'smart-inventory:metrics',
    ],

    // OpenTelemetry tracing: spans are exported over OTLP/HTTP when an endpoint is set.
    'tracing' => [
        'otlp_endpoint' => env('OTEL_EXPORTER_OTLP_ENDPOINT'),   // e.g. http://jaeger:4318
        'service_name' => env('OTEL_SERVICE_NAME', 'smart-inventory-api'),
    ],

    // Stock import from the dealer management system (DMS).
    'dms' => [
        'base_url' => env('DMS_BASE_URL'),             // e.g. http://dms:8090
        'timeout_seconds' => (int) env('DMS_TIMEOUT_SECONDS', 10),
    ],

    // Where scheduled runs write their output (Docker: /proc/1/fd/1, the container log).
    'schedule_output' => env('SCHEDULE_OUTPUT'),
];
