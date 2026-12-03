<?php
use App\Http\Controllers\Api\V1\Finance\V10I19GeneralLedgerOutletController;
use Illuminate\Support\Facades\Route;

// Uses the existing General Ledger permission and the same authenticated Finance route provider.
Route::prefix('api/v1/finance/general-ledger/outlet-accordion')
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:finance.general_ledger.view'])
    ->group(function (): void {
        Route::get('summary', [V10I19GeneralLedgerOutletController::class, 'summary'])->name('finance.v10.i19.outlet-summary');
        Route::get('detail', [V10I19GeneralLedgerOutletController::class, 'detail'])->name('finance.v10.i19.outlet-detail');
    });
