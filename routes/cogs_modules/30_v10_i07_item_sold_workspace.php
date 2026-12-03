<?php

declare(strict_types=1);
use App\Http\Controllers\Api\V1\Cogs\V10\I07ItemSoldController;
use Illuminate\Support\Facades\Route;

/** Additive read-only I07 API; does not replace legacy Item Sold routes. */
Route::prefix('api/v1/cogs/v10/item-sold')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->group(static function (): void {
        Route::get('outlets', [I07ItemSoldController::class, 'outlets'])
            ->middleware('permission_or_snapshot:v10.cogs.item_sold.view')->name('cogs.v10.i07.outlets');
        Route::get('by-product', [I07ItemSoldController::class, 'byProduct'])
            ->middleware('permission_or_snapshot:v10.cogs.item_sold.view')->name('cogs.v10.i07.by-product');
        Route::get('by-sku', [I07ItemSoldController::class, 'bySku'])
            ->middleware('permission_or_snapshot:v10.cogs.item_sold.view')->name('cogs.v10.i07.by-sku');
        Route::get('exceptions', [I07ItemSoldController::class, 'exceptions'])
            ->middleware('permission_or_snapshot:v10.cogs.item_sold.view')->name('cogs.v10.i07.exceptions');
    });
