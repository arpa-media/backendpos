<?php

use App\Http\Controllers\Api\V1\Finance\ErpCoaFinanceV1I10CashPettyController as I10;
use Illuminate\Support\Facades\Route;

// Reuses existing Access Matrix. No I10 POST GL/mapping/approval/reversal API.
Route::prefix('api/v1/finance/v1/i10/cash-petty-coa')
    ->middleware(['api','auth:sanctum'])->group(function (): void {
        Route::get('/petty/catalog', [I10::class, 'pettyCatalog'])
            ->middleware('permission_or_snapshot:finance.expense_report.view')
            ->name('finance.coa-finance.v1.i10.petty.catalog');
        Route::get('/petty/reports', [I10::class, 'pettyReports'])
            ->middleware('permission_or_snapshot:finance.expense_report.view')
            ->name('finance.coa-finance.v1.i10.petty.reports');
        Route::post('/petty/preview', [I10::class, 'pettyPreview'])
            ->middleware('permission_or_snapshot:finance.expense_report.view')
            ->name('finance.coa-finance.v1.i10.petty.preview');

        foreach (['cash_in','cash_out','bank_in','bank_out','book_transfer'] as $type) {
            $permission = 'finance.treasury.'.str_replace('_', '.', $type).'.view';
            Route::get('/treasury/'.$type.'/catalog', [I10::class, 'treasuryCatalog'])
                ->defaults('type', $type)->middleware('permission_or_snapshot:'.$permission)
                ->name('finance.coa-finance.v1.i10.'.$type.'.catalog');
            Route::get('/treasury/'.$type.'/sources', [I10::class, 'treasurySources'])
                ->defaults('type', $type)->middleware('permission_or_snapshot:'.$permission)
                ->name('finance.coa-finance.v1.i10.'.$type.'.sources');
            Route::get('/treasury/'.$type.'/{id}/preview', [I10::class, 'treasuryPreview'])
                ->defaults('type', $type)->middleware('permission_or_snapshot:'.$permission)
                ->name('finance.coa-finance.v1.i10.'.$type.'.preview');
        }
    });
