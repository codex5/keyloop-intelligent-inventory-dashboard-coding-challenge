<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\InventoryController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('auth/login', [AuthController::class, 'login']);

    // Everything else needs "Authorization: Bearer <token>" from POST /api/v1/auth/login.
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('auth/me', [AuthController::class, 'me']);

        Route::get('dealerships', [InventoryController::class, 'dealerships']);
        Route::prefix('dealerships/{dealership}')->whereNumber(['dealership', 'vehicle'])->group(function () {
            Route::get('vehicles', [InventoryController::class, 'vehicles']);
            Route::get('aging-stock', [InventoryController::class, 'agingStock']);
            Route::get('summary', [InventoryController::class, 'summary']);
            Route::get('facets', [InventoryController::class, 'facets']);
            Route::get('vehicles/{vehicle}', [InventoryController::class, 'vehicle']);
            Route::get('vehicles/{vehicle}/actions', [InventoryController::class, 'actions']);
            Route::post('vehicles/{vehicle}/actions', [InventoryController::class, 'storeAction']);
        });
    });
});
