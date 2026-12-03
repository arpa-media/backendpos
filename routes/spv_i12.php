<?php

use App\Http\Controllers\Api\V1\Spv\SpvI12Controller;
use Illuminate\Support\Facades\Route;

// I12: mounted inside existing /api/v1 Sanctum + outlet-scope middleware.
// SPV portal/menu Access Matrix and PT/outlet enforcement run on every action.
Route::prefix('spv/i12')->group(function (): void {
    Route::get('/context/{menu}', [SpvI12Controller::class, 'context'])
        ->where('menu', 'cashier|overhandle|petty-cash|kpi-squad');
    Route::get('/cashier', [SpvI12Controller::class, 'cashier']);
    Route::get('/cashier/{cashierId}', [SpvI12Controller::class, 'cashierDetail']);
    Route::get('/overhandle', [SpvI12Controller::class, 'overhandle']);
    Route::get('/petty-cash', [SpvI12Controller::class, 'pettyCash']);
    Route::get('/kpi-squad', [SpvI12Controller::class, 'kpiSquad']);
});

// I09: SPV create-only input routes. Mounted in existing Sanctum, PT and outlet-scope group.
Route::prefix('spv/i09')->group(function (): void {
    Route::get('/overhandle/snapshot', [\App\Http\Controllers\Api\V1\Spv\SpvI09InputController::class, 'overhandleSnapshot']);
    Route::post('/overhandle', [\App\Http\Controllers\Api\V1\Spv\SpvI09InputController::class, 'storeOverhandle']);
    Route::get('/petty-cash/coa', [\App\Http\Controllers\Api\V1\Spv\SpvI09InputController::class, 'coa']);
    Route::post('/petty-cash', [\App\Http\Controllers\Api\V1\Spv\SpvI09InputController::class, 'storePettyCash']);
    // ERP-V5-I04: SPV scoped balance requests, same Finance I18/I20 approval/fulfilment table.
    Route::get('/petty-cash/balance-requests', [\App\Http\Controllers\Api\V1\Spv\SpvPettyCashRequestV5I04Controller::class, 'mine']);
    Route::post('/petty-cash/balance-requests', [\App\Http\Controllers\Api\V1\Spv\SpvPettyCashRequestV5I04Controller::class, 'store']);
});

// ERP V7 I11: SPV KPI Squad, scoped by the existing Sanctum/Matrix SPV context.
require __DIR__ . '/erp_v7_i11_spv_kpi.php';
