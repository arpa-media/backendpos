<?php

use App\Http\Controllers\Api\V1\Spv\SpvAttendanceApprovalController;
use Illuminate\Support\Facades\Route;

// Required inside auth:sanctum + outlet_scope + outlet_timezone only.
Route::prefix('spv/attendance-approval')->group(function (): void {
    Route::get('/options', [SpvAttendanceApprovalController::class, 'options'])
        ->middleware('permission_or_snapshot:spv.hr_approval.view')
        ->name('spv.attendance-approval.options');
    Route::get('', [SpvAttendanceApprovalController::class, 'index'])
        ->middleware('permission_or_snapshot:spv.hr_approval.view')
        ->name('spv.attendance-approval.index');
    Route::post('/{attendanceId}/spv', [SpvAttendanceApprovalController::class, 'decide'])
        ->middleware('permission_or_snapshot:spv.hr_approval.approve')
        ->name('spv.attendance-approval.decide');
});
