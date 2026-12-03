<?php

use App\Http\Controllers\Api\V1\OutletShopping\OutletShoppingStagedGrCompletionController;
use Illuminate\Support\Facades\Route;

// Separate endpoint avoids changing /receive and /close legacy semantics.
// Same restricted FnB GR completion permission in the existing Access Matrix.
Route::prefix('api/v1/outlet-shopping/goods-receipts')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->name('outlet-shopping.staged-gr.')
    ->group(function (): void {
        Route::post('/{grId}/staged-complete', [OutletShoppingStagedGrCompletionController::class, 'complete'])
            ->middleware('permission_or_snapshot:outlet_shopping.gr.complete')
            ->name('complete');
    });
