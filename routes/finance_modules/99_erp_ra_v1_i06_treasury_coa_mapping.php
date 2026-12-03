<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Finance\ErpRaV1I06TreasuryCoaMappingController as Mapping;
use Illuminate\Support\Facades\Route;

// Controller independently enforces Sanctum session, strict role/level,
// per-PT scope, and the matching Spatie + Access Matrix action.
Route::prefix('api/v1/finance/erp-ra-v1-i06/treasury-coa')
    ->middleware(['api', 'auth:sanctum'])
    ->group(static function (): void {
        Route::get('/', [Mapping::class, 'index'])->name('erp-ra-v1.i06.treasury-coa.index');
        Route::post('/proposals', [Mapping::class, 'propose'])->name('erp-ra-v1.i06.treasury-coa.propose');
        Route::post('/proposals/{mappingId}/decision', [Mapping::class, 'decide'])
            ->whereUlid('mappingId')->name('erp-ra-v1.i06.treasury-coa.decide');
    });
