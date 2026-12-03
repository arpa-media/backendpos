<?php

use App\Http\Controllers\Api\V1\Finance\ErpRaV1I12I13R02UniversalTemplatesController as Controller;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/erp-ra-i12-i13-r02')->middleware(['api', 'auth:sanctum'])->group(function (): void {
    Route::get('/templates', [Controller::class, 'catalog'])
        ->middleware('permission_or_snapshot:finance.coa.view');
    Route::put('/templates', [Controller::class, 'save'])
        ->middleware('permission_or_snapshot:finance.coa.update');
    Route::get('/resolved-defaults', [Controller::class, 'resolve'])
        ->middleware('permission_or_snapshot:finance.coa.view');
});
