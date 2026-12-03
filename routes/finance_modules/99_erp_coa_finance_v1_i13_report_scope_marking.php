<?php

use App\Http\Controllers\Api\V1\Finance\ErpCoaFinanceV1I13ReportPreviewController as I13;
use Illuminate\Support\Facades\Route;

// Read-only report previews, existing Finance view permissions and Access Matrix.
Route::prefix('api/v1/finance/v1/i13/reports')
    ->middleware(['api','auth:sanctum'])->group(function (): void {
        Route::get('/catalog', [I13::class, 'catalog'])
            ->middleware('permission_or_snapshot:finance.balance_sheet.view,finance.profit_loss.view,finance.cash_flow.view')
            ->name('finance.coa-finance.v1.i13.catalog');
        foreach (['profit-loss' => 'finance.profit_loss.view',
            'balance-sheet' => 'finance.balance_sheet.view',
            'cash-flow' => 'finance.cash_flow.view'] as $report => $permission) {
            Route::get('/'.$report.'/preview', [I13::class, 'preview'])
                ->defaults('report', $report)->middleware('permission_or_snapshot:'.$permission)
                ->name('finance.coa-finance.v1.i13.'.$report.'.preview');
        }
    });
