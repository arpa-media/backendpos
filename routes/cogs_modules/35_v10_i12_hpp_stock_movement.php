<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Cogs\V10\I12HppMovementController;
use Illuminate\Support\Facades\Route;

/** Independently authorized Finance HPP, read-only API. Does not change legacy POS routes. */
Route::prefix('api/v1/hpp/v10/stock-movement')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->group(static function (): void {
        Route::get('outlets', [I12HppMovementController::class, 'outlets'])
            ->middleware('permission_or_snapshot:v10.hpp.stock_movement.view')->name('hpp.v10.i12.outlets');
        Route::get('preview', [I12HppMovementController::class, 'preview'])
            ->middleware('permission_or_snapshot:v10.hpp.stock_movement.view')->name('hpp.v10.i12.preview');
        Route::get('sources', [I12HppMovementController::class, 'sources'])
            ->middleware('permission_or_snapshot:v10.hpp.stock_movement.view')->name('hpp.v10.i12.sources');
    });
