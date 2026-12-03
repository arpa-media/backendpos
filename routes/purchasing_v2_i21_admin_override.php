<?php

declare(strict_types=1);

// Included only from existing authenticated /api/v1 route group.
use App\Http\Controllers\Api\V1\PurchasingV2\FundRequestV2I21AdminOverrideController as I21;
use Illuminate\Support\Facades\Route;

Route::prefix('purchasing-v2/i21/admin-executive')->group(function (): void {
    // I03 read-only discovery, eligibility reuses the I21 admin-override policy.
    Route::get('candidates', [\App\Http\Controllers\Api\V1\PurchasingV2\FundRequestV2I03OverrideCandidatesController::class, 'index'])
        ->name('purchasing-v2.i03.admin-executive.candidates');
    Route::get('requests/{requestId}/eligibility', [I21::class, 'eligibility'])
        ->whereUlid('requestId')->name('purchasing-v2.i21.admin-executive.eligibility');
    Route::post('requests/{requestId}/reverse-approval', [I21::class, 'reverse'])
        ->whereUlid('requestId')->name('purchasing-v2.i21.admin-executive.reverse');
});
