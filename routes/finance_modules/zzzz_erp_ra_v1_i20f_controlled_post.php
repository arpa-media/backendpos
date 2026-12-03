<?php

use App\Http\Controllers\Api\V1\Finance\ErpRaV1I20fAccountingController as I20F;
use Illuminate\Support\Facades\Route;

// Existing Finance Access Matrix menu only. The service ALSO requires live Spatie+Matrix.
Route::prefix('api/v1/finance/purchasing-posting/i20f')->middleware(['api','auth:sanctum'])->group(function (): void {
    Route::get('/{id}/preflight', [I20F::class, 'preflight'])
        ->middleware(['permission_or_snapshot:finance.purchasing_posting.view',
            'permission_or_snapshot:finance.general_posting.view']);
    Route::post('/{id}/signoff', [I20F::class, 'signoff'])
        ->middleware(['permission_or_snapshot:finance.purchasing_posting.view',
            'permission_or_snapshot:finance.general_posting.post']);
    Route::post('/{id}/post', [I20F::class, 'post'])
        ->middleware(['permission_or_snapshot:finance.purchasing_posting.view',
            'permission_or_snapshot:finance.general_posting.post']);
    Route::post('/{id}/reverse', [I20F::class, 'reverse'])
        ->middleware(['permission_or_snapshot:finance.purchasing_posting.view',
            'permission_or_snapshot:finance.general_posting.reopen']);
});
