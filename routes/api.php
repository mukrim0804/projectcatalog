<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\PosController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->name('api.health');

Route::prefix('pos')->name('api.pos.')->group(function (): void {
    Route::get('/state', [PosController::class, 'state'])
        ->middleware('throttle:pos-state')
        ->name('state');

    Route::post('/checkout', [PosController::class, 'checkout'])
        ->middleware(['throttle:pos-api-write', 'throttle:pos-checkout'])
        ->name('checkout');

    Route::post('/reset', [PosController::class, 'reset'])
        ->middleware(['throttle:pos-api-write', 'throttle:pos-reset'])
        ->name('reset');

    Route::post('/simulate-rollback', [PosController::class, 'simulateRollback'])
        ->middleware(['throttle:pos-api-write', 'throttle:pos-rollback'])
        ->name('simulate-rollback');
});
