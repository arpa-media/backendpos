<?php

use App\Http\Controllers\Api\V1\Finance\ErpAfV1I07CanonicalPeriodLedgerController;
use Illuminate\Support\Facades\Route;

// Read only. Reuse the existing General Ledger permission; no new Access Matrix menu.
Route::prefix('api/v1/finance/af-v1/i07')
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:finance.general_ledger.view'])
    ->group(function (): void {
        Route::get('/canonical-period-ledger', [ErpAfV1I07CanonicalPeriodLedgerController::class, 'index'])
            ->name('finance.af.i07.canonical.period.ledger');
    });
