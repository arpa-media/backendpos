<?php

use App\Http\Controllers\Api\V1\Spv\SpvI10HrController;
use App\Http\Controllers\Api\V1\Warehouse\HousemadeSpvApprovalController;
use Illuminate\Support\Facades\Route;

// Imported under existing auth:sanctum + outlet_scope + outlet_timezone.
Route::prefix('warehouse/spv/i10')->group(function (): void {
    Route::get('/context/schedule', [SpvI10HrController::class, 'context'])
        ->defaults('menu', 'schedule')->middleware('permission_or_snapshot:warehouse.spv.schedule.view');
    Route::get('/context/late', [SpvI10HrController::class, 'context'])
        ->defaults('menu', 'late')->middleware('permission_or_snapshot:warehouse.spv.late.view');
    Route::get('/schedule/mapping', [SpvI10HrController::class, 'i05MappingMonth'])
        ->middleware('permission_or_snapshot:warehouse.spv.schedule.view');
    Route::post('/schedule/bulk', [SpvI10HrController::class, 'i05MappingBulk'])
        ->middleware('permission_or_snapshot:warehouse.spv.schedule.view');
    Route::get('/schedule/export-xlsx', [SpvI10HrController::class, 'i05MappingExport'])
        ->middleware('permission_or_snapshot:warehouse.spv.schedule.view');
    Route::post('/schedule/import-xlsx', [SpvI10HrController::class, 'i05MappingImport'])
        ->middleware('permission_or_snapshot:warehouse.spv.schedule.view');
    Route::delete('/schedule/mapping/{id}', [SpvI10HrController::class, 'i05MappingDelete'])
        ->middleware('permission_or_snapshot:warehouse.spv.schedule.view');
    Route::get('/late', [SpvI10HrController::class, 'late'])
        ->middleware('permission_or_snapshot:warehouse.spv.late.view');
});

Route::prefix('warehouse/spv/attendance-approval')->group(function (): void {
    Route::get('/options', [HousemadeSpvApprovalController::class, 'options'])
        ->middleware('permission_or_snapshot:warehouse.spv.approval.view');
    Route::get('', [HousemadeSpvApprovalController::class, 'index'])
        ->middleware('permission_or_snapshot:warehouse.spv.approval.view');
    Route::post('/{attendanceId}/spv', [HousemadeSpvApprovalController::class, 'decide'])
        ->middleware('permission_or_snapshot:warehouse.spv.approval.approve');
});
