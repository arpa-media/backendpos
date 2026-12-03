<?php

declare(strict_types=1);

// Required inside the existing /api/v1 Sanctum + outlet middleware group.
// Authorization is rechecked by FundRequestV2V7I05ChamberApprovalGate.
use App\Http\Controllers\Api\V1\PurchasingV2\ErpV8I03ExecutiveContextController;
use Illuminate\Support\Facades\Route;

Route::get('purchasing-v2/i03/executive/context', ErpV8I03ExecutiveContextController::class)
    ->name('purchasing-v2.i03.executive-context');

// ERP V8 I03 HF02: same Sanctum middleware group as I06, read-only.
Route::get('purchasing-v2/i03/executive/queue-parity',
    \App\Http\Controllers\Api\V1\PurchasingV2\ErpV8I03Hf02QueueParityController::class)
    ->name('purchasing-v2.i03hf02.queue-parity');
