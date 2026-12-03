<?php

use App\Http\Controllers\Api\V1\Finance\ErpRaV1I11Hf04TreasuryController as HF04;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/erp-ra-i11-hf04')
    ->middleware(['api', 'auth:sanctum'])
    ->group(function (): void {
        Route::get('/treasury-source', [HF04::class, 'preview'])
            ->middleware(['permission_or_snapshot:finance.purchasing_posting.view',
                'permission_or_snapshot:finance.treasury.bank.out.view']);
        Route::put('/treasury-source', [HF04::class, 'update'])
            ->middleware(['permission_or_snapshot:finance.purchasing_posting.view',
                'permission_or_snapshot:finance.treasury.bank.out.update']);
    });
