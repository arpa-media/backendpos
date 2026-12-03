<?php

declare(strict_types=1);

// Included ONLY inside the legacy v1 auth:sanctum middleware group.
// No generic workflow, finance, PO, GA mutation or legacy endpoint exposed.
use App\Http\Controllers\Api\V1\PurchasingV2\FundRequestV2I06Controller as I06;
use Illuminate\Support\Facades\Route;

Route::prefix('purchasing-v2/i06')->group(function (): void {
    Route::get('executive/queue', [I06::class, 'queue'])->name('purchasing-v2.i06.queue');
    Route::get('executive/requests/{requestId}', [I06::class, 'show'])->whereUlid('requestId')->name('purchasing-v2.i06.show');
    Route::post('executive/requests/{requestId}/decision', [I06::class, 'decide'])
        ->whereUlid('requestId')->name('purchasing-v2.i06.decision');
    Route::get('executive/requests/{requestId}/pr.pdf', [I06::class, 'downloadPr'])
        ->whereUlid('requestId')->name('purchasing-v2.i06.pr');
    Route::get('executive/requests/{requestId}/documents/{attachmentId}', [I06::class, 'downloadAttachment'])
        ->whereUlid('requestId')->whereUlid('attachmentId')->name('purchasing-v2.i06.document');
    Route::post('requester/requests/{requestId}/reopen', [I06::class, 'reopen'])
        ->whereUlid('requestId')->name('purchasing-v2.i06.reopen');
});
