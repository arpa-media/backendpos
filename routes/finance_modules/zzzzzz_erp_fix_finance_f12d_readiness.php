<?php

use App\Http\Controllers\Api\V1\Finance\FinanceF12DReadinessController as F12D;
use Illuminate\Support\Facades\Route;

// Existing Finance General Posting VIEW; no Access Matrix menu/permission added.
Route::prefix('api/v1/finance/f12d')->middleware(['api','auth:sanctum'])->group(function():void {
    Route::get('/readiness',[F12D::class,'index'])
        ->middleware('permission_or_snapshot:finance.general_posting.view');
});
