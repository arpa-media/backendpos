<?php

use App\Http\Controllers\Api\V1\Backoffice\V17NavigationSessionController;
use Illuminate\Support\Facades\Route;

// Separate additive endpoints. Existing /auth/login, /auth/me, /pos/* are untouched.
Route::prefix('v1/backoffice/navigation-session')->middleware(['auth:sanctum'])->group(function (): void {
    Route::get('/', [V17NavigationSessionController::class, 'show'])
        ->name('v17.backoffice.navigation-session.show');
    Route::post('/validate', [V17NavigationSessionController::class, 'validateSelection'])
        ->name('v17.backoffice.navigation-session.validate');
});
