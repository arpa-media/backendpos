<?php

use App\Http\Controllers\Api\V1\Finance\ErpCoaFinanceV1I05MappingController;
use Illuminate\Support\Facades\Route;

// Reuses existing Chart of Account menu and Access Matrix permissions.
// Backend I05 never posts journals and does not edit any V11 mappings.
Route::get('api/v1/finance/v1/i05/mapping/catalogs', [ErpCoaFinanceV1I05MappingController::class, 'catalogs'])
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:finance.coa.view'])
    ->name('finance.coa-finance.v1.i05.mapping.catalogs');
Route::post('api/v1/finance/v1/i05/mapping/alias', [ErpCoaFinanceV1I05MappingController::class, 'alias'])
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:finance.coa.update'])
    ->name('finance.coa-finance.v1.i05.mapping.alias');
Route::post('api/v1/finance/v1/i05/mapping/payment', [ErpCoaFinanceV1I05MappingController::class, 'mapping'])
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:finance.coa.update'])
    ->name('finance.coa-finance.v1.i05.mapping.payment');
