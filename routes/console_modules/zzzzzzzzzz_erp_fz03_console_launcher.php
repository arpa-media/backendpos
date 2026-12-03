<?php

use App\Http\Controllers\Api\V1\Console\Fz03ConsoleLauncherController;
use Illuminate\Support\Facades\Route;

// Read-only lightweight eligibility API; NEVER loads Control Center itself.
Route::get('api/v1/console/fz03/launcher', Fz03ConsoleLauncherController::class)
    ->middleware(['api','auth:sanctum','throttle:30,1'])
    ->name('console.fz03.launcher');
