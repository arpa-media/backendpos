<?php

use App\Http\Controllers\Api\V1\Finance\ErpCoaFinanceV1I15RetirementController as I15;
use Illuminate\Support\Facades\Route;

// Corporate-only checks are repeated in I15 service. Existing CoA view permission only.
Route::prefix('api/v1/finance/v1/i15/legacy-retirement')
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:finance.coa.view', 'throttle:5,1'])
    ->group(function (): void {
        Route::get('/catalog', [I15::class, 'catalog'])
            ->name('finance.coa-finance.v1.i15.catalog');
        Route::get('/audit', [I15::class, 'audit'])
            ->name('finance.coa-finance.v1.i15.audit');
    });
