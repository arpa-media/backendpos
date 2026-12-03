<?php

use App\Http\Controllers\Api\V1\Finance\ErpRaV1I18CHf02TreasuryBankController as Bank;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/erp-ra-i18c-hf02/treasury-banks')
    ->middleware(['api', 'auth:sanctum'])->group(static function (): void {
        Route::get('/', [Bank::class, 'index'])
            ->middleware('permission_or_snapshot:finance.treasury_bank.view');
        Route::post('/', [Bank::class, 'store'])
            ->middleware('permission_or_snapshot:finance.treasury_bank.create');
        Route::put('/{id}', [Bank::class, 'update'])
            ->middleware('permission_or_snapshot:finance.treasury_bank.update');
        Route::delete('/{id}', [Bank::class, 'destroy'])
            ->middleware('permission_or_snapshot:finance.treasury_bank.delete');
        Route::post('/{id}/reactivate', [Bank::class, 'reactivate'])
            ->middleware('permission_or_snapshot:finance.treasury_bank.update');
    });
