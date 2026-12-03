<?php

use App\Http\Controllers\Api\V1\Finance\I14aFinanceConsumerAdapterController as Adapter;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/erp-ra-i14a')->middleware(['api', 'auth:sanctum'])->group(function (): void {
    Route::get('/consumer-readiness', [Adapter::class, 'inspect'])
        ->middleware('permission_or_snapshot:finance.coa.view');
});
