<?php

use App\Http\Controllers\Api\V1\GeneralAffair\GaVideoV19I07Controller as Video;
use Illuminate\Support\Facades\Route;

// Additive v19 video endpoints: all legacy GA picture routes stay unchanged.
Route::prefix('api/v1/general-affair/ticketing')->middleware(['api', 'auth:sanctum'])->group(function (): void {
    Route::get('/{id}/videos-v19', [Video::class, 'ticketManagerList'])->middleware('permission_or_snapshot:ga.ticketing.view');
    Route::post('/{id}/videos-v19', [Video::class, 'ticketManagerUpload'])->middleware('permission_or_snapshot:ga.ticketing.update');
    Route::post('/{id}/videos-v19/{video}/retry', [Video::class, 'ticketManagerRetry'])->middleware('permission_or_snapshot:ga.ticketing.update');
});
Route::prefix('api/v1/report/general-affair/ticketing')->middleware(['api', 'auth:sanctum'])->group(function (): void {
    Route::get('/{id}/videos-v19', [Video::class, 'ticketRequesterList'])->middleware('permission_or_snapshot:report.ga.ticketing.view');
    Route::post('/{id}/videos-v19', [Video::class, 'ticketRequesterUpload'])->middleware('permission_or_snapshot:report.ga.ticketing.update');
    Route::post('/{id}/videos-v19/{video}/retry', [Video::class, 'ticketRequesterRetry'])->middleware('permission_or_snapshot:report.ga.ticketing.update');
});
Route::prefix('api/v1/general-affair/cctv-requests')->middleware(['api', 'auth:sanctum'])->group(function (): void {
    Route::get('/{id}/videos-v19', [Video::class, 'cctvManagerList'])->middleware('permission_or_snapshot:ga.cctv.view');
    Route::post('/{id}/videos-v19', [Video::class, 'cctvManagerUpload'])->middleware('permission_or_snapshot:ga.cctv.update');
    Route::post('/{id}/videos-v19/{video}/retry', [Video::class, 'cctvManagerRetry'])->middleware('permission_or_snapshot:ga.cctv.update');
});
Route::prefix('api/v1/report/general-affair/cctv')->middleware(['api', 'auth:sanctum'])->group(function (): void {
    Route::get('/{id}/videos-v19', [Video::class, 'cctvRequesterList'])->middleware('permission_or_snapshot:report.ga.cctv.view');
    Route::post('/{id}/videos-v19', [Video::class, 'cctvRequesterUpload'])->middleware('permission_or_snapshot:report.ga.cctv.update');
    Route::post('/{id}/videos-v19/{video}/retry', [Video::class, 'cctvRequesterRetry'])->middleware('permission_or_snapshot:report.ga.cctv.update');
});
Route::get('api/v1/general-affair/video-media-v19/{video}/{variant}', [Video::class, 'stream'])
    ->middleware(['api', 'signed', 'throttle:180,1'])
    ->where('variant', 'video|poster')->name('ga.v19.video.stream');
