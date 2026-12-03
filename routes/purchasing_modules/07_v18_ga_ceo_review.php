<?php
use App\Http\Controllers\Api\V1\Purchasing\V18GaCeoReviewController;
use App\Http\Middleware\V18FundRequestChamberGate;
use Illuminate\Support\Facades\Route;
Route::prefix('api/v1/purchasing/fund-requests')
    ->middleware(['api','auth:sanctum',V18FundRequestChamberGate::class,'permission_or_snapshot:purchasing.fund_request.view'])
    ->group(function ():void {
        Route::get('/{id}/v18-review', [V18GaCeoReviewController::class,'show'])->name('purchasing.v18-review.show');
        Route::post('/{id}/v18-review/{step}',[V18GaCeoReviewController::class,'decide'])->whereIn('step',['ceo','ga'])->name('purchasing.v18-review.decide');
    });

Route::get('api/v1/purchasing/v18-fund-request-reviews/queue',[V18GaCeoReviewController::class,'queue'])->middleware(['api','auth:sanctum',V18FundRequestChamberGate::class,'permission_or_snapshot:purchasing.fund_request.view'])->name('purchasing.v18-review.queue');
