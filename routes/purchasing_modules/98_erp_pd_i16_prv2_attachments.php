<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\ErpPdFixV1I16Prv2AttachmentController as I16;
use Illuminate\Support\Facades\Route;

// Discovered by PurchasingRouteServiceProvider. Existing Sanctum + Matrix
// contract retained; no public endpoints and no legacy attachment fallback.
Route::prefix('api/v1/purchasing/erp-pd/i16/records')
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:purchasing.fund_request.view'])
    ->group(function (): void {
        Route::get('{id}/attachments', [I16::class, 'index'])
            ->whereUlid('id')->name('erp-pd-i16.attachments.index');
        Route::get('{id}/attachments/{attachmentId}/content', [I16::class, 'content'])
            ->whereUlid('id')->whereUlid('attachmentId')->name('erp-pd-i16.attachments.content');
    });
