<?php

use App\Http\Controllers\Api\V1\Finance\ErpRaV1I11Hf06bControlledPostingController as Controlled;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/erp-ra-i11-hf06b')->middleware(['api', 'auth:sanctum'])->group(function (): void {
    Route::get('/preview/{id}', [Controlled::class, 'preview'])
        ->middleware('permission_or_snapshot:finance.general_posting.view')->whereUlid('id');
    Route::post('/sign/{id}', [Controlled::class, 'sign'])
        ->middleware('permission_or_snapshot:finance.general_posting.post,finance.general_posting.update')->whereUlid('id');
    Route::post('/post/{id}', [Controlled::class, 'post'])
        ->middleware('permission_or_snapshot:finance.general_posting.post,finance.general_posting.update')->whereUlid('id');
});
