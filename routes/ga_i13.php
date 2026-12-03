<?php

use App\Http\Controllers\Api\V1\GeneralAffair\GaI13ChamberRequestController as GA;
use Illuminate\Support\Facades\Route;

// Imported INSIDE /api/v1 auth:sanctum + outlet_scope + outlet_timezone.
Route::prefix('backoffice/ga-i13')->group(function (): void {
    Route::get('{chamber}/launcher', [GA::class, 'launcher']);
    // I14: evidence from the locked Ticketing requester, never the manager action.
    require __DIR__ . '/ga_i14.php';
    Route::prefix('{chamber}/{kind}')->where(['kind' => 'ticketing|cctv'])->group(function (): void {
        Route::get('meta', [GA::class, 'meta']);
        Route::get('/', [GA::class, 'index']);
        Route::post('/', [GA::class, 'store']);
        Route::get('{id}', [GA::class, 'show']);
        Route::put('{id}', [GA::class, 'update']);
        Route::post('{id}/attachments', [GA::class, 'attachments']);
    });
});
// Read-only I14 notes in the GA manager detail, under the existing GA Ticket View Matrix.
\Illuminate\Support\Facades\Route::get('general-affair/ticketing/{id}/i14/notes',
    [\App\Http\Controllers\Api\V1\GeneralAffair\GaI14TicketMediaController::class, 'managerNotes'])
    ->middleware('permission_or_snapshot:ga.ticketing.view');
