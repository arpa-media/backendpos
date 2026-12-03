<?php

use App\Http\Controllers\Api\V1\Spv\SpvI10HrController;
use Illuminate\Support\Facades\Route;

// This file MUST be required only within /api/v1 auth:sanctum + outlet_scope + outlet_timezone.
Route::prefix('spv/i10')->group(function (): void {
    Route::get('/context/{menu}', [SpvI10HrController::class, 'context'])->where('menu', 'schedule|late|punishment');
    Route::get('/schedule', [SpvI10HrController::class, 'schedules']);
    Route::post('/schedule', [SpvI10HrController::class, 'createSchedule']);
    // ERP-V5-I05: scoped SPV calendar parity with Human Resource Mapping Schedule.
    Route::get('/schedule/mapping', [SpvI10HrController::class, 'i05MappingMonth']);
    Route::post('/schedule/bulk', [SpvI10HrController::class, 'i05MappingBulk']);
    Route::get('/schedule/export-xlsx', [SpvI10HrController::class, 'i05MappingExport']);
    Route::post('/schedule/import-xlsx', [SpvI10HrController::class, 'i05MappingImport']);
    Route::delete('/schedule/mapping/{id}', [SpvI10HrController::class, 'i05MappingDelete']);
    Route::get('/late', [SpvI10HrController::class, 'late']);
    Route::get('/punishment', [SpvI10HrController::class, 'punishment']);
    Route::post('/punishment/violation', [SpvI10HrController::class, 'createViolation']);
    Route::post('/punishment/warning', [SpvI10HrController::class, 'createWarning']);
    // ERP-V5-I06: submit own draft only, never approve or bypass HR.
    Route::post('/punishment/violation/{id}/submit', [SpvI10HrController::class, 'submitExistingViolation'])->whereUlid('id');
    Route::post('/punishment/warning/{id}/submit', [SpvI10HrController::class, 'submitExistingWarning'])->whereUlid('id');
});

// S06: additive APB/Housemade gateway. No TKJ route or permission is expanded.
require __DIR__ . '/housemade_spv_s06.php';
