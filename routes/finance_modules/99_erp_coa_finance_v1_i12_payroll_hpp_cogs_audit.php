<?php

use App\Http\Controllers\Api\V1\Finance\ErpCoaFinanceV1I12AuditController as I12;
use Illuminate\Support\Facades\Route;

// Reuse existing view rights per domain; no new Spatie or Access Matrix rows.
// Three GET-only endpoints per source; no staging, cutover or GL writer routes.
Route::prefix('api/v1/finance/v1/i12/cost-coa')
    ->middleware(['api', 'auth:sanctum'])->group(function (): void {
        foreach (['payroll' => 'finance.payroll_posting.view',
            'hpp' => 'finance.cogs_posting.view', 'cogs' => 'finance.cogs_posting.view'] as $domain => $permission) {
            Route::prefix($domain)->middleware('permission_or_snapshot:'.$permission)
                ->group(function () use ($domain): void {
                    Route::get('/catalog', [I12::class, 'catalog'])->defaults('domain', $domain)
                        ->name('finance.coa-finance.v1.i12.'.$domain.'.catalog');
                    Route::get('/sources', [I12::class, 'sources'])->defaults('domain', $domain)
                        ->name('finance.coa-finance.v1.i12.'.$domain.'.sources');
                    Route::get('/events/{id}/preview', [I12::class, 'preview'])->defaults('domain', $domain)
                        ->name('finance.coa-finance.v1.i12.'.$domain.'.preview');
                });
        }
    });
