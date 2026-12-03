<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Cogs\V10\I10ValueCogsController;
use Illuminate\Support\Facades\Route;

/** Read-only V10 Value COGS. Existing routes, inventory ledgers and Android APIs untouched. */
Route::prefix('api/v1/cogs/v10/value-cogs')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->group(static function (): void {
        Route::get('outlets', [I10ValueCogsController::class, 'outlets'])
            ->middleware('permission_or_snapshot:v10.cogs.value_cogs.view')->name('cogs.v10.i10.outlets');
        Route::get('opnames', [I10ValueCogsController::class, 'opnames'])
            ->middleware('permission_or_snapshot:v10.cogs.value_cogs.view')->name('cogs.v10.i10.opnames');
        Route::get('preview', [I10ValueCogsController::class, 'preview'])
            ->middleware('permission_or_snapshot:v10.cogs.value_cogs.view')->name('cogs.v10.i10.preview');
    });
