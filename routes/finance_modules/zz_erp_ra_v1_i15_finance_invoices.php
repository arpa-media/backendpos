<?php

use App\Http\Controllers\Api\V1\Finance\I15FinanceInvoiceController as Invoice;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/erp-ra-i15/invoices')->middleware(['api', 'auth:sanctum'])
    ->group(function (): void {
        Route::get('/{direction}/options', [Invoice::class, 'options']);
        Route::get('/{direction}', [Invoice::class, 'index']);
        Route::post('/{direction}', [Invoice::class, 'store']);
        Route::get('/{direction}/{id}', [Invoice::class, 'show']);
        Route::put('/{direction}/{id}', [Invoice::class, 'update']);
        Route::post('/{direction}/{id}/issue', [Invoice::class, 'issue']);
        Route::get('/{direction}/{id}/treasury-options', [Invoice::class, 'treasuryOptions']);
        Route::post('/{direction}/{id}/settle', [Invoice::class, 'settle']);
    });
