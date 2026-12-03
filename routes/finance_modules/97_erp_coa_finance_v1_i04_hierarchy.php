<?php

use App\Http\Controllers\Api\V1\Finance\ErpCoaFinanceV1I04HierarchyController;
use Illuminate\Support\Facades\Route;

// Existing Finance Chart of Accounts menu + permission. No new access-matrix
// module or Spatie grant is introduced; direct URL is Sanctum/permission guarded.
Route::get('api/v1/finance/v1/i04/canonical-coas', [ErpCoaFinanceV1I04HierarchyController::class, 'index'])
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:finance.coa.view'])
    ->name('finance.coa-finance.v1.i04.canonical-hierarchy');
