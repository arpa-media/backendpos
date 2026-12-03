<?php

use App\Http\Controllers\Api\V1\Backoffice\V17NavigationContextController;
use Illuminate\Support\Facades\Route;

// Included inside v1 / auth:sanctum / outlet_scope / outlet_timezone group.
// Do not add this to the Android POS routes or remove any existing endpoints.
Route::get('/backoffice/navigation-context', [V17NavigationContextController::class, 'index'])
    ->name('v17.backoffice.navigation-context');
Route::get('/backoffice/navigation-context/groups/{groupCode}', [V17NavigationContextController::class, 'group'])
    ->whereIn('groupCode', ['tkj', 'warehouse'])
    ->name('v17.backoffice.navigation-context.group');

// V17-R04: explicit item-level Access Matrix validation; preserve R01 endpoints.
Route::get('/backoffice/navigation-context/report-request/{chamberCode}/{itemCode}',
    [\App\Http\Controllers\Api\V1\Backoffice\V17ReportRequestController::class, 'show'])
    ->where('chamberCode', '[a-z-]+')
    ->where('itemCode', '[a-z-]+')
    ->name('v17.backoffice.navigation-context.report-request');

// V17-R05: scoped PT/outlet options, protected by Backoffice token and R01 assignment resolver.
Route::get('/backoffice/navigation-context/scopes/{groupCode}',
    [\App\Http\Controllers\Api\V1\Backoffice\V17CompanyScopeController::class, 'show'])
    ->whereIn('groupCode', ['tkj', 'warehouse'])
    ->name('v17.backoffice.navigation-context.scopes');
