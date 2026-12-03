<?php

use App\Http\Controllers\Api\V1\Backoffice\V17ChamberReportRequestController;
use Illuminate\Support\Facades\Route;

// Loaded by the V17-I01 modular route loader. No /report/* or POS endpoints changed.
Route::prefix('v1/backoffice/chamber-report-request')->middleware(['auth:sanctum'])->group(function (): void {
    Route::get('/', [V17ChamberReportRequestController::class, 'index'])->name('v17.backoffice.chamber-report-request.index');
    Route::post('/open', [V17ChamberReportRequestController::class, 'open'])->name('v17.backoffice.chamber-report-request.open');
});
