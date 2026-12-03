<?php
use App\Http\Controllers\Api\V1\Backoffice\V17TkjScopeController;
use Illuminate\Support\Facades\Route;
Route::prefix('v1')->middleware('auth:sanctum')->group(function (): void {
    Route::get('/backoffice/tkj/scope-options', [V17TkjScopeController::class, 'index'])
        ->name('v17.backoffice.tkj.scope-options');
});
