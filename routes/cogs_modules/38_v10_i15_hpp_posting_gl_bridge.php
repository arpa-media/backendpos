<?php

declare(strict_types=1);
use App\Http\Controllers\Api\V1\Cogs\V10\I15HppPostingController;
use Illuminate\Support\Facades\Route;
Route::prefix('api/v1/hpp/v10/posting')
    ->middleware(['api','auth:sanctum','outlet_scope','outlet_timezone'])
    ->group(static function(): void {
        Route::get('outlets',[I15HppPostingController::class,'outlets'])
            ->middleware('permission_or_snapshot:v10.hpp.posting.view')->name('hpp.v10.i15.outlets');
        Route::get('status',[I15HppPostingController::class,'status'])
            ->middleware('permission_or_snapshot:v10.hpp.posting.view')->name('hpp.v10.i15.status');
        Route::post('post',[I15HppPostingController::class,'post'])
            ->middleware('permission_or_snapshot:v10.hpp.posting.post')->name('hpp.v10.i15.post');
        Route::post('reverse',[I15HppPostingController::class,'reverse'])
            ->middleware('permission_or_snapshot:v10.hpp.posting.reverse')->name('hpp.v10.i15.reverse');
    });
