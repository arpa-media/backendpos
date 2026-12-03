<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF13BCashFlowController as CashFlow;
use App\Http\Controllers\Api\V1\Finance\FinanceF13BV11ExportController as Xlsx;
use Illuminate\Support\Facades\Route;

// Existing Access Matrix / Spatie mapping action, no new menu or permission.
Route::prefix('api/v1/finance/f13/cash-flow')->middleware(['api','auth:sanctum'])->group(function():void {
    Route::get('/rules',[CashFlow::class,'list'])->middleware('permission_or_snapshot:finance.cash_flow.view');
    Route::put('/rules/{coaId}',[CashFlow::class,'save'])
        ->middleware('permission_or_snapshot:finance.cash_flow.manage_mapping');
});

// Export of the same F13 V11 workpaper, never the legacy statement export data.
// Require BOTH report view and existing export-center download permissions.
Route::prefix('api/v1/finance/f13')->middleware(['api','auth:sanctum'])->group(function():void {
    foreach(['profit-loss'=>'finance.profit_loss.view','balance-sheet'=>'finance.balance_sheet.view',
             'cash-flow'=>'finance.cash_flow.view'] as $report=>$view) {
        Route::get('/'.$report.'/export.xlsx',[Xlsx::class,'download'])
            ->defaults('kind',$report)
            ->middleware(['permission_or_snapshot:'.$view,
                'permission_or_snapshot:finance.financial_statement_export.download']);
    }
});
