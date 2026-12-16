<?php

namespace App\Providers;

use App\Services\InventoryService;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(InventoryService::class, fn () => new InventoryService(
            (int) config('inventory.aging_threshold_days'),
        ));
    }

    public function boot(): void
    {
        //
    }
}
