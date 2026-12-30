<?php

use App\Http\Controllers\Api\V1\HumanResource\HrRegionController;
use Illuminate\Support\Facades\Route;

// Enclosed by hr.php auth:sanctum, outlet scope/timezone, and auth.me.
// Controller additionally enforces exact Matrix flags (no stale-Spatie bypass).
Route::get('/regions/lookup',[HrRegionController::class,'lookup'])
    ->middleware('permission_or_snapshot:hr.outlet.view,hr.outlet.create,hr.outlet.update,hr.region.view');
Route::get('/regions/dashboard',[HrRegionController::class,'dashboard']);
Route::get('/regions',[HrRegionController::class,'index'])->middleware('permission_or_snapshot:hr.region.view');
Route::post('/regions',[HrRegionController::class,'store'])->middleware('permission_or_snapshot:hr.region.create');
Route::put('/regions/{id}',[HrRegionController::class,'update'])->middleware('permission_or_snapshot:hr.region.update');
Route::delete('/regions/{id}',[HrRegionController::class,'destroy'])->middleware('permission_or_snapshot:hr.region.delete');
