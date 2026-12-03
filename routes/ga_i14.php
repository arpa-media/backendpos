<?php

use App\Http\Controllers\Api\V1\GeneralAffair\GaI14TicketMediaController as MediaI14;
use Illuminate\Support\Facades\Route;

// Required by ga_i13.php *inside* the sanctum/backoffice API group.
Route::prefix('{chamber}/ticketing')->group(function (): void {
    Route::get('i14/config', [MediaI14::class, 'configuration']);
    Route::get('{id}/i14/media', [MediaI14::class, 'index']);
    Route::post('{id}/i14/video', [MediaI14::class, 'uploadVideo']);
    Route::post('{id}/i14/video/{video}/retry', [MediaI14::class, 'retryVideo']);
    Route::post('{id}/i14/note', [MediaI14::class, 'saveNote']);
});
