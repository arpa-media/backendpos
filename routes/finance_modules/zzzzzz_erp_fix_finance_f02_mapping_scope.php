<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF02UnifiedMappingController;
use Illuminate\Support\Facades\Route;

// Existing Finance > Chart of Account Access Matrix and Spatie permissions.
// Only lists exact existing V11 mappings; does not save or post journal lines.
Route::get('api/v1/finance/erp-fix-f02/mapping-scope',
    [FinanceF02UnifiedMappingController::class, 'scope'])
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:finance.coa.view'])
    ->name('finance.erp-fix-f02.mapping-scope');
