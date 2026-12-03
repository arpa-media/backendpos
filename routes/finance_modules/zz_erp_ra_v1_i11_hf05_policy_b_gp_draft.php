<?php

use App\Http\Controllers\Api\V1\Finance\ErpRaV1I11Hf05PolicyBDraftController as Drafts;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/erp-ra-i11-hf05')->middleware(['api', 'auth:sanctum'])->group(function (): void {
    Route::get('/queue', [Drafts::class, 'queue'])
        ->middleware('permission_or_snapshot:finance.general_posting.view');
    Route::get('/preview/{id}', [Drafts::class, 'preview'])
        ->middleware('permission_or_snapshot:finance.general_posting.view')->whereUlid('id');
    Route::post('/stage/{id}', [Drafts::class, 'stage'])
        ->middleware('permission_or_snapshot:finance.general_posting.create')->whereUlid('id');
});
