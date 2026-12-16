<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// Liveness: the process is up. Readiness: it can reach the database.
Route::get('/health/live', fn () => ['status' => 'ok']);
Route::get('/health/ready', function () {
    try {
        DB::select('SELECT 1');
    } catch (Throwable) {
        return response()->json(['status' => 'unavailable'], 503);
    }

    return ['status' => 'ok'];
});
