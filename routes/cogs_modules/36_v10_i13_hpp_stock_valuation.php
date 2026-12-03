<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Cogs\V10\I13HppValuationController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/hpp/v10/stock-valuation')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->group(static function (): void {
        Route::get('outlets', [I13HppValuationController::class, 'outlets'])
            ->middleware('permission_or_snapshot:v10.hpp.stock_valuation.view')->name('hpp.v10.i13.outlets');
        Route::get('preview', [I13HppValuationController::class, 'preview'])
            ->middleware('permission_or_snapshot:v10.hpp.stock_valuation.view')->name('hpp.v10.i13.preview');
        Route::get('sources', [I13HppValuationController::class, 'sources'])
            ->middleware('permission_or_snapshot:v10.hpp.stock_valuation.view')->name('hpp.v10.i13.sources');
    });
