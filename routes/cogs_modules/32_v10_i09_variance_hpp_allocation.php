<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Cogs\V10\I09HppAllocationController;
use Illuminate\Support\Facades\Route;

// Isolated from I08 and legacy COGS: read-only and separately authorized.
Route::prefix('api/v1/cogs/v10/hpp-allocation')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->group(static function (): void {
        Route::get('outlets', [I09HppAllocationController::class, 'outlets'])
            ->middleware('permission_or_snapshot:v10.cogs.hpp_allocation.view')->name('cogs.v10.i09.outlets');
        Route::get('opnames', [I09HppAllocationController::class, 'opnames'])
            ->middleware('permission_or_snapshot:v10.cogs.hpp_allocation.view')->name('cogs.v10.i09.opnames');
        Route::get('preview', [I09HppAllocationController::class, 'preview'])
            ->middleware('permission_or_snapshot:v10.cogs.hpp_allocation.view')->name('cogs.v10.i09.preview');
    });
