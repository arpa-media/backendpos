<?php

/** ERP V10 I02: automatically loaded by existing CogsRouteServiceProvider module glob. */
use App\Http\Controllers\Api\V1\Cogs\V10\GlobalRecipeController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/cogs/v10/recipes')
    ->middleware(['api', 'auth:sanctum'])
    ->group(function (): void {
        Route::get('catalogs', [GlobalRecipeController::class, 'catalogs'])
            ->middleware('permission_or_snapshot:v10.cogs.recipe.view')->name('cogs.v10.recipes.catalogs');
        Route::get('uom-preview', [GlobalRecipeController::class, 'preview'])
            ->middleware('permission_or_snapshot:v10.cogs.recipe.view')->name('cogs.v10.recipes.uom-preview');
        Route::get('legacy-references', [GlobalRecipeController::class, 'legacyReferences'])
            ->middleware('permission_or_snapshot:v10.cogs.recipe.view')->name('cogs.v10.recipes.legacy');
        Route::get('/', [GlobalRecipeController::class, 'index'])
            ->middleware('permission_or_snapshot:v10.cogs.recipe.view')->name('cogs.v10.recipes.index');
        Route::post('/', [GlobalRecipeController::class, 'store'])
            ->middleware('permission_or_snapshot:v10.cogs.recipe.create')->name('cogs.v10.recipes.store');
        Route::get('{id}', [GlobalRecipeController::class, 'show'])
            ->middleware('permission_or_snapshot:v10.cogs.recipe.view')->name('cogs.v10.recipes.show');
        Route::put('{id}/versions/{versionId}/draft', [GlobalRecipeController::class, 'updateDraft'])
            ->middleware('permission_or_snapshot:v10.cogs.recipe.update')->name('cogs.v10.recipes.draft');
        Route::post('{id}/versions/{versionId}/clone', [GlobalRecipeController::class, 'cloneVersion'])
            ->middleware('permission_or_snapshot:v10.cogs.recipe.create')->name('cogs.v10.recipes.clone');
        Route::post('{id}/versions/{versionId}/publish', [GlobalRecipeController::class, 'publish'])
            ->middleware('permission_or_snapshot:v10.cogs.recipe.update')->name('cogs.v10.recipes.publish');
        Route::post('{id}/archive', [GlobalRecipeController::class, 'archive'])
            ->middleware('permission_or_snapshot:v10.cogs.recipe.delete')->name('cogs.v10.recipes.archive');
    });
