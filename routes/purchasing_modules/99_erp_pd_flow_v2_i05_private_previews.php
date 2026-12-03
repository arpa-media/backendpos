<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\ErpPdFlowV2I05PrivatePreviewController as Preview;
use Illuminate\Support\Facades\Route;

// No new menu: enforced per-record by PRv2 Matrix View and Sanctum Backoffice.
Route::prefix('api/v1/purchasing-v2/i05-preview')
    ->middleware(['api', 'auth:sanctum'])
    ->group(static function (): void {
        Route::get('records/{requestId}/transfer/meta', [Preview::class, 'transferInfo'])
            ->whereUlid('requestId')->name('erp-pd-flow-v2.i05.transfer.meta');
        Route::get('records/{requestId}/transfer/content', [Preview::class, 'transferContent'])
            ->whereUlid('requestId')->name('erp-pd-flow-v2.i05.transfer.content');
    });
