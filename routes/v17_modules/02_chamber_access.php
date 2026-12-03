<?php

use App\Http\Controllers\Api\V1\Backoffice\V17ChamberAccessController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/user-management/v17')
    ->middleware(['auth:sanctum','permission:user_management.view', \App\Http\Middleware\ErpV7I09RetiredHierarchyEndpoint::class])
    ->group(function (): void {
        Route::get('/catalog', [V17ChamberAccessController::class, 'catalog']);
        Route::get('/users', [V17ChamberAccessController::class, 'users']);
        Route::get('/users/{userId}/companies', [V17ChamberAccessController::class, 'show']);
        Route::put('/users/{userId}/companies/{companyCode}', [V17ChamberAccessController::class, 'save'])
            ->middleware('permission:user_management.edit');
    });
