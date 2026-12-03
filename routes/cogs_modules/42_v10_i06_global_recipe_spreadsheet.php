<?php

/** ERP-SKU I06: additive routes; earlier COGS and legacy recipe routes untouched. */
use App\Http\Controllers\Api\V1\Cogs\V10\GlobalRecipeSpreadsheetI06Controller;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/cogs/v10/recipes')
    ->middleware(['api', 'auth:sanctum'])
    ->group(function (): void {
        Route::get('xlsx/template', [GlobalRecipeSpreadsheetI06Controller::class, 'template'])
            ->middleware('permission_or_snapshot:v10.cogs.recipe.view')->name('cogs.v10.recipes.i06.template');
        Route::get('xlsx/export', [GlobalRecipeSpreadsheetI06Controller::class, 'export'])
            ->middleware('permission_or_snapshot:v10.cogs.recipe.view')->name('cogs.v10.recipes.i06.export');
        Route::post('xlsx/import', [GlobalRecipeSpreadsheetI06Controller::class, 'import'])
            ->middleware('permission_or_snapshot:v10.cogs.recipe.view')->name('cogs.v10.recipes.i06.import');
    });
