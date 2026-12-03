<?php

use App\Http\Controllers\Api\V1\Spv\SpvV7I11KpiSquadController;
use Illuminate\Support\Facades\Route;

// Loaded from spv_i12.php inside v1 auth:sanctum + outlet_scope + outlet_timezone.
// No legacy /human-resource/kpi-squad action is exposed by the SPV interface.
Route::prefix('spv/v7-i11/kpi-squad')->group(static function (): void {
    Route::get('/context', [SpvV7I11KpiSquadController::class, 'context']);
    Route::get('/daily', [SpvV7I11KpiSquadController::class, 'daily']);
    Route::get('/period', [SpvV7I11KpiSquadController::class, 'period']);
    Route::put('/daily', [SpvV7I11KpiSquadController::class, 'save']);
    Route::post('/daily/{id}/lock', [SpvV7I11KpiSquadController::class, 'lock'])->where('id', '[a-zA-Z0-9_-]{1,64}');
    Route::post('/daily/{id}/reopen', [SpvV7I11KpiSquadController::class, 'reopen'])->where('id', '[a-zA-Z0-9_-]{1,64}');
    Route::post('/violation', [SpvV7I11KpiSquadController::class, 'violation']);
    Route::get('/export/daily', [SpvV7I11KpiSquadController::class, 'exportDaily']);
    Route::get('/export/period', [SpvV7I11KpiSquadController::class, 'exportPeriod']);
});
