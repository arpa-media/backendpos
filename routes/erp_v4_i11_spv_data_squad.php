<?php

use App\Http\Controllers\Api\V1\Spv\ErpV4I11SpvSquadController;
use Illuminate\Support\Facades\Route;

// Required only inside /api/v1 + auth:sanctum + outlet_scope + outlet_timezone.
Route::prefix('spv/i11/data-squad')->group(function (): void {
    Route::get('/context', [ErpV4I11SpvSquadController::class, 'context']);
    Route::get('/', [ErpV4I11SpvSquadController::class, 'index']);
    // I09: legacy POST is retained but controller always returns HTTP 403 (no write).
    Route::post('/', [ErpV4I11SpvSquadController::class, 'store']);
    Route::get('/{id}', [ErpV4I11SpvSquadController::class, 'show'])->whereNumber('id');
});
