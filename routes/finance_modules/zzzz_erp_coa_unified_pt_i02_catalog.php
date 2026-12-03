<?php

use App\Http\Controllers\Api\V1\Finance\ErpCoaUnifiedPtI02CatalogController;
use Illuminate\Support\Facades\Route;

Route::get('api/v1/finance/company-chart-of-accounts', [ErpCoaUnifiedPtI02CatalogController::class, 'index'])
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'permission_or_snapshot:finance.coa.view'])
    ->name('finance.company-chart-of-accounts.index');
