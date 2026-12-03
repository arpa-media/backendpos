<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF10NativeHppController as F10;
use Illuminate\Support\Facades\Route;

// No new menu: reuse Finance COGS + GP Access Matrix/Spatie action permissions.
Route::prefix('api/v1/finance/cogs/f10')->middleware(['api', 'auth:sanctum'])->group(function (): void {
    Route::get('/mappings', [F10::class, 'mappings'])
        ->middleware('permission_or_snapshot:finance.cogs_posting.view');
    Route::post('/mappings', [F10::class, 'saveMapping'])
        ->middleware(['permission_or_snapshot:finance.cogs_posting.manage_mapping', 'permission_or_snapshot:finance.general_posting.update']);
    Route::post('/preview', [F10::class, 'preview'])
        ->middleware('permission_or_snapshot:finance.cogs_posting.view');
    Route::post('/draft', [F10::class, 'draft'])
        ->middleware(['permission_or_snapshot:finance.cogs_posting.create', 'permission_or_snapshot:finance.general_posting.create']);
});
