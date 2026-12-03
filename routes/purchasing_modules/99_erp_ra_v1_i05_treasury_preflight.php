<?php

declare(strict_types=1);

// Auto-loaded via PurchasingRouteServiceProvider. All authorization is enforced
// again in the controller (role/level, PT, Matrix, Spatie and Backoffice token).
use App\Http\Controllers\Api\V1\PurchasingV2\ErpRaV1I05TreasuryPreflightController;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', 'auth:sanctum'])
    ->get('api/v1/purchasing-v2/erp-ra-v1-i05/treasury-preflight',
        [ErpRaV1I05TreasuryPreflightController::class, 'show'])
    ->name('erp-ra-v1.i05.treasury-preflight');
