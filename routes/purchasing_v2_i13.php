<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\PurchasingV2\FundRequestV2I13Controller as I13;
use Illuminate\Support\Facades\Route;

// Included inside /api/v1 + auth:sanctum from existing routes/api.php.
Route::prefix('purchasing-v2/i13')->group(function():void {
    Route::get('finance/{role}/queue',[I13::class,'queue'])->whereIn('role',['reviewer','approver']);
    Route::get('requests/{requestId}',[I13::class,'show'])->whereUlid('requestId');
    Route::post('finance/reviewer/requests/{requestId}/review',[I13::class,'review'])->whereUlid('requestId');
    Route::post('requester/requests/{requestId}/documents',[I13::class,'upload'])->whereUlid('requestId');
    Route::post('finance/reviewer/requests/{requestId}/documents/{docId}/check',[I13::class,'check'])
        ->whereUlid('requestId')->whereUlid('docId');
    Route::post('finance/reviewer/requests/{requestId}/submit',[I13::class,'submit'])->whereUlid('requestId');
    Route::post('finance/approver/requests/{requestId}/decide',[I13::class,'decide'])->whereUlid('requestId');
    Route::post('finance/approver/requests/{requestId}/issue-approved-gr',[I13::class,'issueApprovedGr'])->whereUlid('requestId');
    Route::get('requests/{requestId}/documents/{docId}',[I13::class,'document'])
        ->whereUlid('requestId')->whereUlid('docId');
});
