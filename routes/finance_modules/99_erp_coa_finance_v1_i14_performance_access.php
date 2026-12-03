<?php

use App\Http\Controllers\Api\V1\Finance\ErpCoaFinanceV1I14PerformanceController as I14;
use Illuminate\Support\Facades\Route;

// Existing report view permissions; I14 adds no Access Matrix/Spatie entries.
// The service independently rejects outlet-scoped/locked users, including on catalog.
Route::prefix('api/v1/finance/v1/i14/performance')
    ->middleware(['api', 'auth:sanctum', 'throttle:10,1'])->group(function (): void {
        foreach (['profit-loss' => 'finance.profit_loss.view',
            'balance-sheet' => 'finance.balance_sheet.view',
            'cash-flow' => 'finance.cash_flow.view'] as $report => $permission) {
            Route::get('/'.$report.'/catalog', [I14::class, 'catalog'])
                ->defaults('report', $report)->middleware('permission_or_snapshot:'.$permission)
                ->name('finance.coa-finance.v1.i14.'.$report.'.catalog');
            Route::get('/'.$report.'/audit', [I14::class, 'audit'])
                ->defaults('report', $report)->middleware('permission_or_snapshot:'.$permission)
                ->name('finance.coa-finance.v1.i14.'.$report.'.audit');
        }
    });
