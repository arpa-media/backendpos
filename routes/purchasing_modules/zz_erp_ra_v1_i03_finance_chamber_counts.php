<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\ErpRaV1I03FinanceChamberCountController;
use Illuminate\Support\Facades\Route;

// Existing PRv2 Reviewer/Approver Matrix menu + Spatie process permissions;
// READ-ONLY endpoint, no new user grants, schema or finance mutations.
Route::get('api/v1/purchasing-v2/erp-ra-v1-i03/finance-chamber/counts', ErpRaV1I03FinanceChamberCountController::class)
    ->middleware(['api', 'auth:sanctum'])
    ->name('erp-ra-v1.i03.finance-chamber-counts');
