<?php

use App\Http\Controllers\Api\V1\GeneralAffair\GeneralAffairTicketChecklistV19I06Controller as Checklist;
use Illuminate\Support\Facades\Route;

// Loaded AFTER 03_ticketing and 04_ticket_workflow by the numbered GA registry.
// Identical method/URI signatures intentionally replace only Ticketing actions.
Route::prefix('api/v1/general-affair')
    ->middleware(['api', 'auth:sanctum'])
    ->group(function (): void {
        Route::get('/ticketing-impact-assets', [Checklist::class, 'availableAssets'])
            ->middleware('permission_or_snapshot:ga.ticketing.view');
    });

Route::prefix('api/v1/general-affair/ticketing')
    ->middleware(['api', 'auth:sanctum'])
    ->group(function (): void {
        Route::get('/meta', [Checklist::class, 'managerMeta'])
            ->middleware('permission_or_snapshot:ga.ticketing.view');
        Route::get('/', [Checklist::class, 'managerIndex'])
            ->middleware('permission_or_snapshot:ga.ticketing.view');
        Route::post('/', [Checklist::class, 'managerStore'])
            ->middleware('permission_or_snapshot:ga.ticketing.create');
        Route::put('/{id}', [Checklist::class, 'managerUpdate'])
            ->middleware('permission_or_snapshot:ga.ticketing.update');
        Route::get('/{id}/workflow', [Checklist::class, 'managerShow'])
            ->middleware('permission_or_snapshot:ga.ticketing.view');
    });

Route::prefix('api/v1/report/general-affair/ticketing')
    ->middleware(['api', 'auth:sanctum'])
    ->group(function (): void {
        Route::get('/meta', [Checklist::class, 'requesterMeta'])
            ->middleware('permission_or_snapshot:report.ga.ticketing.view');
        Route::get('/', [Checklist::class, 'requesterIndex'])
            ->middleware('permission_or_snapshot:report.ga.ticketing.view');
        Route::post('/', [Checklist::class, 'requesterStore'])
            ->middleware('permission_or_snapshot:report.ga.ticketing.create');
        Route::put('/{id}', [Checklist::class, 'requesterUpdate'])
            ->middleware('permission_or_snapshot:report.ga.ticketing.update');
        Route::get('/{id}/workflow', [Checklist::class, 'requesterShow'])
            ->middleware('permission_or_snapshot:report.ga.ticketing.view');
    });
