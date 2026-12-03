<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\FundRequestV2I07Controller as I07;
use Illuminate\Support\Facades\Route;

// This file MUST be required inside existing /api/v1 auth:sanctum + outlet_scope group.
Route::prefix('purchasing-v2/i07')->group(function (): void {
    Route::get('finance/queue', [I07::class, 'queue'])->name('purchasing-v2.i07.queue');
    Route::get('finance/requests/{requestId}', [I07::class, 'show'])->whereUlid('requestId')->name('purchasing-v2.i07.show');
    Route::post('finance/requests/{requestId}/decision', [I07::class, 'decide'])
        ->whereUlid('requestId')->name('purchasing-v2.i07.decision');
    Route::get('finance/requests/{requestId}/pr.pdf', [I07::class, 'downloadPr'])
        ->whereUlid('requestId')->name('purchasing-v2.i07.pr');
    Route::get('finance/requests/{requestId}/documents/{attachmentId}', [I07::class, 'downloadAttachment'])
        ->whereUlid('requestId')->whereUlid('attachmentId')->name('purchasing-v2.i07.document');
    Route::post('requester/requests/{requestId}/reopen', [I07::class, 'reopen'])
        ->whereUlid('requestId')->name('purchasing-v2.i07.reopen');
});
