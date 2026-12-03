<?php

use App\Http\Controllers\Api\V1\Finance\I09CompanyCoaMappingController;
use Illuminate\Support\Facades\Route;

// I09: only additional endpoints; existing Finance / POS routes remain intact.
Route::prefix('api/v1/finance/v11/coa-mappings')
    ->middleware(['api', 'auth:sanctum'])
    ->group(function (): void {
        Route::get('/catalogs', [I09CompanyCoaMappingController::class, 'catalogs'])
            ->middleware('permission_or_snapshot:finance.coa.view')->name('finance.v11.i09.catalogs');
        Route::get('/', [I09CompanyCoaMappingController::class, 'index'])
            ->middleware('permission_or_snapshot:finance.coa.view')->name('finance.v11.i09.mappings');
        Route::post('/', [I09CompanyCoaMappingController::class, 'store'])
            ->middleware('permission_or_snapshot:finance.coa.update')->name('finance.v11.i09.upsert');
    });
