<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF08PurchasingTimelineController as F08;
use Illuminate\Support\Facades\Route;

// Same Finance Purchasing Posting menu and Spatie view permission: no new matrix entry.
// These GET endpoints never create accrual, transfer, GP, journal or payment.
Route::prefix('api/v1/finance/purchasing-posting/f08')
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:finance.purchasing_posting.view'])
    ->group(function (): void {
        Route::get('/history', [F08::class, 'index']);
        Route::get('/history/{id}', [F08::class, 'show'])->whereUlid('id');
    });
