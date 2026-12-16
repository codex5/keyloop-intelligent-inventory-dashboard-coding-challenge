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
];
