<?php

declare(strict_types=1);
use App\Http\Controllers\Api\V1\Cogs\V10\I14HppValueController;
use Illuminate\Support\Facades\Route;
Route::prefix('api/v1/hpp/v10/value-preposting')
    ->middleware(['api','auth:sanctum','outlet_scope','outlet_timezone'])
    ->group(static function (): void {
        Route::get('outlets',[I14HppValueController::class,'outlets'])
            ->middleware('permission_or_snapshot:v10.hpp.value.view')->name('hpp.v10.i14.outlets');
        Route::get('preview',[I14HppValueController::class,'preview'])
            ->middleware('permission_or_snapshot:v10.hpp.value.view')->name('hpp.v10.i14.preview');
        Route::post('prepare',[I14HppValueController::class,'prepare'])
            ->middleware('permission_or_snapshot:v10.hpp.value.prepare')->name('hpp.v10.i14.prepare');
    });
