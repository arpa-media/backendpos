<?php

use App\Http\Controllers\Api\V1\GeneralAffair\GaInventoryAuditMonthlyV19I09Controller;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/general-affair/audit-monthly-v19')
    // Resolve outlet authorization once after Sanctum, including ONE / ALL / NONE.
    ->middleware(['api', 'auth:sanctum', 'outlet_scope'])
    ->group(function (): void {
        Route::get('/meta', [GaInventoryAuditMonthlyV19I09Controller::class, 'meta'])
            ->middleware('permission_or_snapshot:ga.inventory_audit.view');
        Route::get('/summary', [GaInventoryAuditMonthlyV19I09Controller::class, 'summary'])
            ->middleware('permission_or_snapshot:ga.inventory_audit.view');
        Route::get('/export-xlsx', [GaInventoryAuditMonthlyV19I09Controller::class, 'export'])
            ->middleware('permission_or_snapshot:ga.inventory_audit.view');
        Route::get('/purchases', [GaInventoryAuditMonthlyV19I09Controller::class, 'purchases'])
            ->middleware('permission_or_snapshot:ga.inventory_audit.view');
        Route::post('/purchases/{movementId}', [GaInventoryAuditMonthlyV19I09Controller::class, 'verifyPurchase'])
            ->middleware('permission_or_snapshot:ga.inventory_audit.update');
        Route::get('/audit/{auditId}/lines', [GaInventoryAuditMonthlyV19I09Controller::class, 'lines'])
            ->middleware('permission_or_snapshot:ga.inventory_audit.view');
        Route::post('/audit/{auditId}/lines/{lineId}/damage', [GaInventoryAuditMonthlyV19I09Controller::class, 'saveDamage'])
            ->middleware('permission_or_snapshot:ga.inventory_audit.update');
    });
