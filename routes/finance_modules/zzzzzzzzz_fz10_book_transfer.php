<?php

use App\Http\Controllers\Api\V1\Finance\Fz10BookTransferController;
use Illuminate\Support\Facades\Route;

// FZ10 reuses existing Finance/Bank Book Transfer Access Matrix + Spatie keys.
Route::prefix('api/v1/finance/fz10/book-transfer')->middleware(['api', 'auth:sanctum', 'outlet_scope'])->group(function (): void {
    Route::get('/mapping', [Fz10BookTransferController::class, 'mapping'])
        ->middleware('permission_or_snapshot:finance.treasury.book.transfer.view');
    Route::put('/mapping', [Fz10BookTransferController::class, 'save'])
        ->middleware('permission_or_snapshot:finance.treasury.book.transfer.approve,finance.treasury.book.transfer.update');
    Route::get('/proof/{id}', [Fz10BookTransferController::class, 'proof'])
        ->middleware('permission_or_snapshot:finance.treasury.book.transfer.view');
});
