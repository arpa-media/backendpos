<?php

use App\Http\Controllers\Api\V1\Finance\ErpRaV1I18CTreasuryBankController as Bank;
use Illuminate\Support\Facades\Route;

// Existing Finance CoA Matrix + Spatie only; no new grants or permissions.
Route::prefix('api/v1/finance/erp-ra-i18c')->middleware(['api', 'auth:sanctum'])
    ->group(static function (): void {
        Route::get('/bank-accounts', [Bank::class, 'index'])
            ->middleware('permission_or_snapshot:finance.coa.view');
        Route::put('/bank-accounts', [Bank::class, 'save'])
            ->middleware('permission_or_snapshot:finance.coa.update');
    });
