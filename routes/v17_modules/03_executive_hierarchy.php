<?php

use App\Http\Controllers\Api\V1\Backoffice\V17ExecutiveHierarchyController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/user-management/v17/executive')
    ->middleware(['auth:sanctum','permission:user_management.view', \App\Http\Middleware\ErpV7I09RetiredHierarchyEndpoint::class])
    ->group(function():void {
        Route::get('/hierarchy', [V17ExecutiveHierarchyController::class,'index']);
        Route::get('/eligible-users', [V17ExecutiveHierarchyController::class,'eligible']);
        Route::put('/companies/{companyCode}/ceo', [V17ExecutiveHierarchyController::class,'ceo'])
            ->middleware('permission:user_management.edit');
        Route::put('/companies/{companyCode}/chambers/{chamberCode}', [V17ExecutiveHierarchyController::class,'chamber'])
            ->middleware('permission:user_management.edit');
    });
