<?php

use App\Http\Controllers\Api\V1\GeneralAffair\GaAssetRepairV19I08Controller;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/general-affair/asset-repairs')
    ->middleware(['api', 'auth:sanctum'])
    ->group(function (): void {
        Route::get('/meta', [GaAssetRepairV19I08Controller::class, 'meta'])
            ->middleware('permission_or_snapshot:ga.asset-repairs.view');
        Route::get('/cards', [GaAssetRepairV19I08Controller::class, 'cards'])
            ->middleware('permission_or_snapshot:ga.asset-repairs.view');
        Route::get('/tickets', [GaAssetRepairV19I08Controller::class, 'tickets'])
            ->middleware('permission_or_snapshot:ga.asset-repairs.view');
        Route::get('/cards/{type}/{id}', [GaAssetRepairV19I08Controller::class, 'card'])
            ->middleware('permission_or_snapshot:ga.asset-repairs.view');
        Route::get('/', [GaAssetRepairV19I08Controller::class, 'index'])
            ->middleware('permission_or_snapshot:ga.asset-repairs.view');
        Route::post('/', [GaAssetRepairV19I08Controller::class, 'store'])
            ->middleware('permission_or_snapshot:ga.asset-repairs.create');
        Route::post('/{id}', [GaAssetRepairV19I08Controller::class, 'update'])
            ->middleware('permission_or_snapshot:ga.asset-repairs.update');
        Route::get('/{id}/evidence', [GaAssetRepairV19I08Controller::class, 'evidence'])
            ->middleware('permission_or_snapshot:ga.asset-repairs.view');
    });
