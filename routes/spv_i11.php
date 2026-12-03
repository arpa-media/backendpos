<?php

use App\Http\Controllers\Api\V1\Spv\SpvI11Controller;
use Illuminate\Support\Facades\Route;

// Loaded inside /api/v1 Sanctum + outlet_scope + outlet_timezone.
// Every action verifies portal AND menu Access Matrix and server outlet scope.
Route::prefix('spv/i11')->group(function (): void {
    Route::get('/context', [SpvI11Controller::class, 'context']);
    Route::get('/dashboard', [SpvI11Controller::class, 'dashboard']);
    Route::get('/products', [SpvI11Controller::class, 'products']);
});
