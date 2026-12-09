<?php

use App\Http\Controllers\ApiDocsController;
use App\Http\Controllers\PosController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PosController::class, 'index'])->name('pos.index');
Route::get('/docs/api', [ApiDocsController::class, 'ui'])->name('docs.api');
Route::get('/docs/openapi.json', [ApiDocsController::class, 'spec'])->name('docs.openapi');
Route::get('/lang/{locale}', [PosController::class, 'switchLocale'])
    ->whereIn('locale', ['id', 'en'])
    ->name('locale.switch');

Route::prefix('pos')->name('pos.')->group(function (): void {
    Route::get('/state', [PosController::class, 'state'])
        ->middleware('throttle:pos-state')
        ->name('state');

    Route::post('/checkout', [PosController::class, 'checkout'])
        ->middleware('throttle:pos-checkout')
        ->name('checkout');

    Route::post('/reset', [PosController::class, 'reset'])
        ->middleware('throttle:pos-reset')
        ->name('reset');

    Route::post('/simulate-rollback', [PosController::class, 'simulateRollback'])
        ->middleware('throttle:pos-rollback')
        ->name('simulate-rollback');
});
