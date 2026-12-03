<?php

declare(strict_types=1);

// Required within the existing /api/v1 auth:sanctum and outlet_scope group.
// Dedicated I05 draft and SUBMIT only. No generic state-changing endpoint.
use App\Http\Controllers\Api\V1\PurchasingV2\FundRequestV2I05Controller as I05;
use Illuminate\Support\Facades\Route;

Route::prefix('purchasing-v2/i05/{chamberSlug}')
    ->where(['chamberSlug' => '[a-z-]+'])
    ->group(function (): void {
        Route::get('requests', [I05::class, 'mine'])->name('purchasing-v2.i05.mine');
        Route::post('requests', [I05::class, 'create'])->name('purchasing-v2.i05.create');
        Route::get('requests/{requestId}', [I05::class, 'show'])->whereUlid('requestId')->name('purchasing-v2.i05.show');
        Route::put('requests/{requestId}', [I05::class, 'update'])->whereUlid('requestId')->name('purchasing-v2.i05.update');
        Route::post('requests/{requestId}/submit', [I05::class, 'submit'])->whereUlid('requestId')->name('purchasing-v2.i05.submit');
        Route::post('requests/{requestId}/documents', [I05::class, 'upload'])->whereUlid('requestId')->name('purchasing-v2.i05.upload');
        Route::get('requests/{requestId}/documents/{documentId}', [I05::class, 'downloadDocument'])
            ->whereUlid('requestId')->whereUlid('documentId')->name('purchasing-v2.i05.document');
        Route::delete('requests/{requestId}/documents/{documentId}', [I05::class, 'removeDocument'])
            ->whereUlid('requestId')->whereUlid('documentId')->name('purchasing-v2.i05.remove-document');
        Route::get('requests/{requestId}/pr.pdf', [I05::class, 'downloadPr'])
            ->whereUlid('requestId')->name('purchasing-v2.i05.pr');
    });
