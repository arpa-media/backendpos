<?php

use App\Http\Controllers\Api\V1\Finance\ErpRaV1I18BFinanceMappingController as Mapping;
use Illuminate\Support\Facades\Route;

// CoA View/Edit in Finance Access Matrix AND Spatie web, reused from R03.
Route::prefix('api/v1/finance/erp-ra-i18b')->middleware(['api', 'auth:sanctum'])
    ->group(static function (): void {
        Route::get('/bank-coa-mappings', [Mapping::class, 'catalog'])
            ->middleware('permission_or_snapshot:finance.coa.view');
        Route::put('/bank-coa-mappings', [Mapping::class, 'save'])
            ->middleware('permission_or_snapshot:finance.coa.update');
    });
