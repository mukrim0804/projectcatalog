<?php

use App\Http\Controllers\PosController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PosController::class, 'index'])->name('pos.index');

Route::prefix('pos')->name('pos.')->group(function (): void {
    Route::get('/state', [PosController::class, 'state'])->name('state');
    Route::post('/checkout', [PosController::class, 'checkout'])->name('checkout');
    Route::post('/reset', [PosController::class, 'reset'])->name('reset');
    Route::post('/simulate-rollback', [PosController::class, 'simulateRollback'])->name('simulate-rollback');
});
