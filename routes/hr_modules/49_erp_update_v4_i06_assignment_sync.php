<?php

use App\Http\Controllers\Api\V1\HumanResource\HrSquadController;
use Illuminate\Support\Facades\Route;

// Included inside hr.php: auth:sanctum + outlet_scope + outlet_timezone + auth.me.
// Reuse existing Data Squad update permission: no new Access Matrix grant.
Route::get('/squads/assignment-sync/preview', [HrSquadController::class, 'previewAssignmentSync'])
    ->middleware('permission_or_snapshot:hr.squad.update');
Route::post('/squads/assignment-sync/apply', [HrSquadController::class, 'applyAssignmentSync'])
    ->middleware('permission_or_snapshot:hr.squad.update');
