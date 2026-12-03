<?php

use App\Http\Controllers\Api\V1\Finance\ErpRaV1I20ePurchasingControlController as I20E;
use Illuminate\Support\Facades\Route;

// I20-E adds actions to the EXISTING Purchasing Posting menu; no new permission is created.
// Both Purchasing view and General Posting update/reopen permission are mandatory.
Route::prefix('api/v1/finance/purchasing-posting/i20e')->middleware(['api','auth:sanctum'])->group(function (): void {
    Route::get('/reimburse-stages', [I20E::class, 'reimburseStages'])
        ->middleware(['permission_or_snapshot:finance.purchasing_posting.view',
            'permission_or_snapshot:finance.general_posting.view']);
    Route::get('/{id}', [I20E::class, 'show'])
        ->middleware(['permission_or_snapshot:finance.purchasing_posting.view',
            'permission_or_snapshot:finance.general_posting.view']);
    Route::put('/{id}/correction', [I20E::class, 'correct'])
        ->middleware(['permission_or_snapshot:finance.purchasing_posting.view',
            'permission_or_snapshot:finance.general_posting.update']);
    Route::post('/{id}/control', [I20E::class, 'control'])
        ->middleware(['permission_or_snapshot:finance.purchasing_posting.view',
            'permission_or_snapshot:finance.general_posting.reopen,finance.general_posting.update']);
});
