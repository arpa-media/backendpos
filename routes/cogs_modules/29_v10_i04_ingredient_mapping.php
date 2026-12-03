<?php

/** ERP V10 I04: additive Ingredient mapping API; no rewiring of legacy COGS/POS endpoints. */
use App\Http\Controllers\Api\V1\Cogs\V10\IngredientMappingController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/cogs/v10/ingredients')
    ->middleware(['api', 'auth:sanctum', 'outlet_scope', 'outlet_timezone'])
    ->group(static function (): void {
        Route::get('outlets', [IngredientMappingController::class, 'outlets'])
            ->middleware('permission_or_snapshot:v10.cogs.ingredient.view')->name('cogs.v10.ingredients.outlets');
        Route::get('products', [IngredientMappingController::class, 'products'])
            ->middleware('permission_or_snapshot:v10.cogs.ingredient.view')->name('cogs.v10.ingredients.products');
        Route::get('variants', [IngredientMappingController::class, 'variants'])
            ->middleware('permission_or_snapshot:v10.cogs.ingredient.view')->name('cogs.v10.ingredients.variants');
        Route::get('modifiers', [IngredientMappingController::class, 'modifiers'])
            ->middleware('permission_or_snapshot:v10.cogs.ingredient.view')->name('cogs.v10.ingredients.modifiers');
        Route::get('published-recipes', [IngredientMappingController::class, 'publishedRecipes'])
            ->middleware('permission_or_snapshot:v10.cogs.ingredient.view')->name('cogs.v10.ingredients.published-recipes');
        Route::get('mappings', [IngredientMappingController::class, 'index'])
            ->middleware('permission_or_snapshot:v10.cogs.ingredient.view')->name('cogs.v10.ingredients.mappings');
        Route::post('mappings', [IngredientMappingController::class, 'store'])
            ->middleware('permission_or_snapshot:v10.cogs.ingredient.create')->name('cogs.v10.ingredients.store');
        Route::post('mappings/{id}/close', [IngredientMappingController::class, 'close'])
            ->middleware('permission_or_snapshot:v10.cogs.ingredient.update')->name('cogs.v10.ingredients.close');
        Route::post('resolve', [IngredientMappingController::class, 'resolve'])
            ->middleware('permission_or_snapshot:v10.cogs.ingredient.view')->name('cogs.v10.ingredients.resolve');
    });
