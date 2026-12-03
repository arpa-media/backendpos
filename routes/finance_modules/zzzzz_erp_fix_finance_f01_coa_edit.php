<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF01V11CoaEditController;
use Illuminate\Support\Facades\Route;

Route::put('api/v1/finance/company-chart-of-accounts/{id}', [FinanceF01V11CoaEditController::class, 'update'])
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'permission_or_snapshot:finance.coa.update'])
    ->name('finance.company-chart-of-accounts.f01-update');
