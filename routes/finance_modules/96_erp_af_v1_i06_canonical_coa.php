<?php

use App\Http\Controllers\Api\V1\Finance\ErpAfV1I06CanonicalCoaController;
use Illuminate\Support\Facades\Route;

// Uses the existing finance COA view permission and existing access-matrix menu.
// I06 adds a read-only catalogue only; it does not grant any role or alter posting.
Route::get('api/v1/finance/v11/company-coas', [ErpAfV1I06CanonicalCoaController::class, 'index'])
    ->middleware(['api', 'auth:sanctum', 'permission_or_snapshot:finance.coa.view'])
    ->name('finance.v11.i06.canonical-coas');
