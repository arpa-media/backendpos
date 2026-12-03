<?php

use App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingAutoPostingSettingController;
use Illuminate\Support\Facades\Route;

// Reuse FnB Finance Access Matrix: only Finance mapping managers can enable auto GL posting.
Route::prefix('api/v1/outlet-shopping/finance-posting')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('outlet-shopping.finance-autopost.')
    ->group(function (): void {
        Route::post('/auto-setting', [OutletShoppingAutoPostingSettingController::class, 'update'])
            ->middleware('permission_or_snapshot:outlet_shopping.finance.manage')
            ->name('update');
    });
