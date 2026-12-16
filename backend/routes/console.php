<?php

use Illuminate\Support\Facades\Schedule;

// Stock comes from the dealer management system: pull it every minute (the scheduler
// container runs `php artisan schedule:work`). Only when a DMS is configured.
Schedule::command('inventory:import-dms')
    ->everyMinute()
    ->withoutOverlapping()
    ->when(fn () => (bool) config('inventory.dms.base_url'))
    // In Docker, SCHEDULE_OUTPUT=/proc/1/fd/1 puts each run's output in `docker compose logs`.
    ->appendOutputTo(config('inventory.schedule_output') ?: storage_path('logs/schedule.log'));
