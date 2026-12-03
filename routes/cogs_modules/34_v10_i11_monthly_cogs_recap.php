<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Cogs\V10\I11MonthlyCogsController;
use Illuminate\Support\Facades\Route;

/** Isolated I11 APIs. No legacy or POS Android route changes. */
Route::prefix('api/v1/cogs/v10/monthly-recap')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->group(static function (): void {
        Route::get('outlets', [I11MonthlyCogsController::class, 'outlets'])
            ->middleware('permission_or_snapshot:v10.cogs.monthly_recap.view')->name('cogs.v10.i11.outlets');
        Route::get('categories', [I11MonthlyCogsController::class, 'categories'])
            ->middleware('permission_or_snapshot:v10.cogs.monthly_recap.view')->name('cogs.v10.i11.categories');
        Route::put('categories/{categoryId}', [I11MonthlyCogsController::class, 'assignCategory'])
            ->middleware('permission_or_snapshot:v10.cogs.monthly_recap.update')->name('cogs.v10.i11.categories.update');
        Route::get('preview', [I11MonthlyCogsController::class, 'preview'])
            ->middleware('permission_or_snapshot:v10.cogs.monthly_recap.view')->name('cogs.v10.i11.preview');
    });
