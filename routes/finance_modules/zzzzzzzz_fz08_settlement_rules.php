<?php

use App\Http\Controllers\Api\V1\Finance\Fz08BankSettlementRuleController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/finance/settlements/f07/rules')->middleware(['api','auth:sanctum'])->group(function (): void {
    Route::get('/', [Fz08BankSettlementRuleController::class,'index'])
        ->middleware('permission_or_snapshot:finance.settlement.view');
    Route::post('/', [Fz08BankSettlementRuleController::class,'save'])
        ->middleware('permission_or_snapshot:finance.settlement.manage_mapping,finance.settlement.create');
    Route::put('/{id}', [Fz08BankSettlementRuleController::class,'save'])
        ->middleware('permission_or_snapshot:finance.settlement.manage_mapping,finance.settlement.update');
});
