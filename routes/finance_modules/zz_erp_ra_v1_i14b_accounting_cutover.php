<?php

use App\Http\Controllers\Api\V1\Finance\I14bControlledConsumerCutoverController as Cutover;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/erp-ra-i14b')->middleware(['api', 'auth:sanctum'])->group(function (): void {
    Route::get('/cutover', [Cutover::class, 'status'])->middleware('permission_or_snapshot:finance.coa.view');
    Route::post('/cutover/prepare', [Cutover::class, 'prepare'])->middleware('permission_or_snapshot:finance.coa.update');
    Route::post('/cutover/activate', [Cutover::class, 'activate'])->middleware('permission_or_snapshot:finance.coa.update');
    Route::post('/cutover/disable', [Cutover::class, 'disable'])->middleware('permission_or_snapshot:finance.coa.update');
});
