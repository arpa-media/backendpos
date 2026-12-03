<?php

use App\Http\Controllers\Api\V1\Finance\ErpRaV1I11Hf06aPrepaymentController as Prepayment;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/erp-ra-i11-hf06a')->middleware(['api', 'auth:sanctum'])->group(function (): void {
    Route::get('/preview/{id}', [Prepayment::class, 'preview'])
        ->middleware('permission_or_snapshot:finance.general_posting.view')->whereUlid('id');
    Route::post('/stage/{id}', [Prepayment::class, 'stage'])
        ->middleware('permission_or_snapshot:finance.general_posting.create')->whereUlid('id');
});
