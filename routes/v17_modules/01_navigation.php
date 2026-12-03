<?php

use App\Http\Controllers\Api\V1\Backoffice\V17NavigationContextController;
use Illuminate\Support\Facades\Route;

// Intentionally separate from the legacy POS and report routes. Auth required.
// Loaded from routes/api.php, which Laravel already prefixes with /api.
Route::prefix('v1')
    ->middleware(['auth:sanctum'])
    ->group(function (): void {
        Route::get('/backoffice/navigation-context', [V17NavigationContextController::class, 'show'])
            ->name('v17.backoffice.navigation-context');
    });
