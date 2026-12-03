<?php

use App\Http\Controllers\Api\V1\Finance\ErpRaV1I12I13CompanyMappingController as Controller;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/erp-ra-i12-i13')->middleware(['api', 'auth:sanctum'])->group(function (): void {
    Route::get('/purchase-template', [Controller::class, 'catalog'])
        ->middleware('permission_or_snapshot:finance.coa.view');
    Route::put('/purchase-template', [Controller::class, 'save'])
        ->middleware('permission_or_snapshot:finance.coa.update');
    Route::put('/company-coa/{id}/name', [Controller::class, 'rename'])
        ->middleware('permission_or_snapshot:finance.coa.update');
});
