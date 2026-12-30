<?php

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\AppUpdateController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\OutletController;
use App\Http\Controllers\Api\V1\PaymentMethodController;
use App\Http\Controllers\Api\V1\PosController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\SalesController;
use App\Http\Controllers\Api\V1\SaleCancelRequestController;
use App\Http\Controllers\Api\V1\SavedBillDeleteHistoryController;
use App\Http\Controllers\Api\V1\Finance\SalesCollectedController;
use App\Http\Controllers\Api\V1\Finance\FinanceOverviewController;
use App\Http\Controllers\Api\V1\Finance\ItemSummaryController;
use App\Http\Controllers\Api\V1\Finance\CategorySummaryController;
use App\Http\Controllers\Api\V1\Finance\SalesSummaryController;
use App\Http\Controllers\Api\V1\AddonController;
use App\Http\Controllers\Api\V1\TaxController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\ReportPortalController;
use App\Http\Controllers\Api\V1\OwnerOverviewController;
use App\Http\Controllers\Api\V1\UserManagementController;
use App\Http\Controllers\Api\V1\ModifierController;


use App\Http\Resources\Api\V1\Common\ApiResponse;

Route::prefix('v1')->group(function () {

    /**
     * PUBLIC
     */
    Route::prefix('auth')->group(function () {
        Route::post('/login', [AuthController::class, 'login']);
        Route::get('/pos-outlets', [OutletController::class, 'posLoginOptions']);
    });

    Route::prefix('public')->group(function () {
        Route::get('/app-update/android', [AppUpdateController::class, 'android']);
    });

    /**
     * AUTHENTICATED (Sanctum)
     */
    // outlet_scope MUST run after auth:sanctum so it can lock cashier by user.outlet_id
    // and allow admin to select outlet via header X-Outlet-Id.
    Route::middleware(['auth:sanctum', 'outlet_scope', 'outlet_timezone'])->group(function () {

        // V17-R01: company + chamber resolver; additive read-only routes.
        require __DIR__ . '/backoffice_v17_r01.php';
        // GA I13: bounded requester gateway, independent from retired V17 report launcher.
        require __DIR__ . '/ga_i13.php';
        // SPV I11: read-only menu and dashboard, with authoritative Matrix + outlet checks.
        require __DIR__ . '/spv_i11.php';
        // SPV I12: Cashier/Overhandle/Petty Cash/KPI review under same Sanctum scope.
        require __DIR__ . '/spv_i12.php';
        // ERP UPDATE V4 I11: scoped Data Squad gateway; inside Sanctum + outlet middleware.
        require __DIR__ . '/erp_v4_i11_spv_data_squad.php';
        // ERP UPDATE V4 I10: SPV HR View/Create-only gateway within Sanctum outlet middleware.
        require __DIR__ . '/spv_i10_hr.php';
        // S05: separate SPV absence approval permissions and outlet-authorized gateway.
        require __DIR__ . '/spv_s05_attendance_approval.php';

        // ERP PURCHASING V2 / I20: activate the I04-I17 API route files already
        // shipped by I19. Keep every endpoint inside existing v1 Sanctum,
        // outlet_scope and outlet_timezone middleware; do not expose public routes.
        // Preserve each iteration's controllers, transitions and policy checks.
        foreach (range(4, 17) as $purchasingV2Iteration) {
            $purchasingV2RouteFile = __DIR__ . '/purchasing_v2_i'
                . str_pad((string) $purchasingV2Iteration, 2, '0', STR_PAD_LEFT) . '.php';
            if (!is_file($purchasingV2RouteFile)) {
                throw new \RuntimeException('Purchasing V2 I20: missing route file '
                    . basename($purchasingV2RouteFile));
            }
            require $purchasingV2RouteFile;
        }
        // SOT I09: chamber-bound My Submissions and approval navigation.
        require __DIR__ . '/purchasing_v2_sot_i09.php';
// I21 admin correction; remains inside Sanctum, outlet_scope and timezone.
        require __DIR__ . '/purchasing_v2_i21_admin_override.php';
        // ERP V8 I03: read-only Executive approval pairs, behind existing Sanctum/outlet scope.
        require __DIR__ . '/erp_v8_i03_executive_context.php';

        /**
         * AUTH (me, logout)
         */
        Route::prefix('auth')->group(function () {
            Route::post('/logout', [AuthController::class, 'logout']);
            Route::put('/change-password', [AuthController::class, 'changePassword']);
            // ERP-PERMISSION-V1-I03: self-session hydration requires auth:sanctum
            // (inherited from this group), not an extra Spatie grant that may drift.
            // This endpoint returns only the authenticated user's own snapshot.
            Route::get('/me', [AuthController::class, 'me']);
            Route::get('/pos-provision-payload', [AuthController::class, 'posProvisionPayload']);
            Route::post('/pos-device-bind', [AuthController::class, 'posDeviceBind']);
        });

        /**
         * DASHBOARD (sesuai UI: /dashboard/summary)
         */
        Route::get('/dashboard/summary', [DashboardController::class, 'summary'])
            ->middleware('permission_or_snapshot:dashboard.view');
        Route::get('/dashboard/summary/download', [DashboardController::class, 'downloadSummary'])
            ->middleware('permission_or_snapshot:dashboard.view');

        /**
         * REPORT PORTALS (Patch-02)
         */

        Route::get('/owner-overview', [OwnerOverviewController::class, 'index'])
            // Access Matrix is the source of truth. Do not restrict Owner Overview to admin role only.
            ->middleware(['report_observe', 'permission_or_snapshot:dashboard.view']);

        Route::get('/owner-overview/sales/{saleId}', [OwnerOverviewController::class, 'saleDetail'])
            // Access Matrix is the source of truth. Support both the explicit detail permission
            // and the legacy sale.view permission used by the menu catalog.
            ->middleware(['report_observe', 'permission_or_snapshot:owner_overview.sale_detail.view,sale.view']);

        Route::prefix('report-portals/{portalCode}')->middleware('report_observe')->group(function () {
            Route::get('/dashboard', [ReportPortalController::class, 'dashboard'])
                ->middleware('permission:dashboard.view');

            Route::get('/dashboard/summary-download', [ReportPortalController::class, 'downloadSummary'])
                ->middleware('permission:dashboard.view');

            Route::get('/ledger', [ReportPortalController::class, 'ledger'])
                ->middleware('permission:report.view');

            Route::get('/recent-sales', [ReportPortalController::class, 'recentSales'])
                ->middleware('permission:report.view');

            Route::get('/item-sold', [ReportPortalController::class, 'itemSold'])
                ->middleware('permission:report.view');

            Route::get('/item-by-product', [ReportPortalController::class, 'itemByProduct'])
                ->middleware('permission:report.view');

            Route::get('/item-by-variant', [ReportPortalController::class, 'itemByVariant'])
                ->middleware('permission:report.view');

            Route::get('/tax', [ReportPortalController::class, 'tax'])
                ->middleware('permission:report.view');

            Route::get('/sales/{saleId}', [ReportPortalController::class, 'saleDetail'])
                ->middleware('permission:sale.view');
        });


        /**
         * POS
         */
        Route::prefix('pos')->group(function () {
            Route::get('/discounts', [PosController::class, 'discounts'])
                ->middleware('permission_or_snapshot:discount.view');

            // FIX-POS-3 I01: exact lookup reads the current Matrix; do not hydrate report permissions.
            Route::get('/squad-users', [PosController::class, 'squadUsers'])
                ->middleware(\App\Http\Middleware\FixPos3I01SquadLookupMatrix::class);

            Route::post('/open-bills/verify-delete-pin', [UserManagementController::class, 'verifyOutletDeleteBillPin'])
                ->middleware('permission_or_snapshot:sale.cancel.approve');

            Route::post('/open-bills/delete-history', [SavedBillDeleteHistoryController::class, 'store'])
                ->middleware('permission_or_snapshot:sale.cancel.approve');

            // Patch-04: read alias for Cancel Save Bill history.
            // Kept under POS prefix as a safe fallback for clients that cannot hit /cancel-save-bills yet.
            Route::get('/open-bills/delete-history', [SavedBillDeleteHistoryController::class, 'index'])
                ->middleware('permission_or_snapshot:sale.cancel.approve');
        });


        /**
         * CUSTOMERS
         */
        Route::prefix('customers')->group(function () {
            Route::get('/', [CustomerController::class, 'index'])
                ->middleware('permission:customer.view');

            Route::get('/search', [CustomerController::class, 'search'])
                ->middleware('permission:customer.view');

            Route::get('/{id}', [CustomerController::class, 'show'])
                ->middleware('permission:customer.view');

            Route::get('/{id}/stats', [CustomerController::class, 'stats'])
                ->middleware('permission:customer.view');

            Route::post('/', [CustomerController::class, 'store'])
                ->middleware('permission:customer.create');
        });

         /**
         * MODIFIERS (POS outlet auto notes)
         * Additive endpoints: legacy APKs do not call these routes.
         */
        Route::prefix('modifiers')->group(function () {
            Route::get('/', [ModifierController::class, 'index'])
                ->middleware('permission_or_snapshot:modifier.view');
            Route::get('/catalog-options', [ModifierController::class, 'catalogOptions'])
                ->middleware('permission_or_snapshot:modifier.view');
            Route::post('/', [ModifierController::class, 'store'])
                ->middleware('permission_or_snapshot:modifier.create');
            Route::get('/{id}', [ModifierController::class, 'show'])
                ->middleware('permission_or_snapshot:modifier.view');
            Route::put('/{id}', [ModifierController::class, 'update'])
                ->middleware('permission_or_snapshot:modifier.update');
            Route::delete('/{id}', [ModifierController::class, 'destroy'])
                ->middleware('permission_or_snapshot:modifier.delete');
        });

        /**
         * ADD-ONS
         */
        Route::prefix('addons')->group(function () {
            Route::get('/', [AddonController::class, 'index'])
                ->middleware('permission:addon.view');

            Route::post('/', [AddonController::class, 'store'])
                ->middleware('permission:addon.create');

            Route::get('/{id}', [AddonController::class, 'show'])
                ->middleware('permission:addon.view');

            Route::put('/{id}', [AddonController::class, 'update'])
                ->middleware('permission:addon.update');

            Route::delete('/{id}', [AddonController::class, 'destroy'])
                ->middleware('permission:addon.delete');
        });

        /**
         * SALES
         */
        Route::get('/sales', [SalesController::class, 'index'])
            ->middleware('permission_or_snapshot:sale.view');

        Route::get('/finance/sales-collected', [SalesCollectedController::class, 'index'])
            ->middleware(['report_observe', 'permission:sale.view']);

        Route::get('/finance/sales-collected/items', [SalesCollectedController::class, 'items'])
            ->middleware(['report_observe', 'permission:sale.view']);

        Route::get('/finance/sales-collected/{saleId}', [SalesCollectedController::class, 'detail'])
            ->middleware(['report_observe', 'permission:sale.view']);

        Route::get('/finance/overview', [FinanceOverviewController::class, 'index'])
            ->middleware(['report_observe', 'permission:report.view']);

        Route::get('/finance/item-summary', [ItemSummaryController::class, 'index'])
            ->middleware(['report_observe', 'permission:report.view']);

        Route::get('/finance/category-summary', [CategorySummaryController::class, 'index'])
            ->middleware(['report_observe', 'permission:report.view']);

        Route::get('/finance/sales-summary', [SalesSummaryController::class, 'index'])
            ->middleware(['report_observe', 'permission:sale.view']);

        Route::get('/sales/{id}', [SalesController::class, 'show'])
            ->middleware('permission_or_snapshot:sale.view,pos.checkout');

        // Patch-8 (extra): Admin cancel bill and confirm delete
        Route::post('/sales/{id}/cancel', [SalesController::class, 'cancel'])
            ->middleware('permission_or_snapshot:sale.cancel.approve');

        Route::delete('/sales/{id}', [SalesController::class, 'destroy'])
            ->middleware('permission_or_snapshot:sale.cancel.approve');

        // Patch-8: Cancel bill request flow
        Route::post('/sales/{id}/cancel-requests', [SaleCancelRequestController::class, 'store'])
            ->middleware('permission_or_snapshot:sale.cancel.request,sale.cancel.approve');
        Route::post('/sales/{id}/void-requests', [SaleCancelRequestController::class, 'storeVoid'])
            ->middleware('permission_or_snapshot:sale.cancel.request,sale.cancel.approve');
        Route::get('/sales/{id}/cancel-requests', [SaleCancelRequestController::class, 'listForSale'])
            ->middleware('permission_or_snapshot:sale.cancel.request,sale.cancel.approve');
        Route::get('/sales/{saleId}/cancel-requests/{requestId}', [SaleCancelRequestController::class, 'showForSale'])
            ->middleware('permission_or_snapshot:sale.cancel.request,sale.cancel.approve');

        Route::get('/cancel-requests', [SaleCancelRequestController::class, 'index'])
            ->middleware('permission_or_snapshot:sale.cancel.approve');
        Route::get('/cancel-save-bills', [SavedBillDeleteHistoryController::class, 'index'])
            ->middleware('permission_or_snapshot:sale.cancel.approve');

        // Patch-04: finance namespace alias, so the backoffice finance portal can use either URL.
        Route::get('/finance/cancel-save-bills', [SavedBillDeleteHistoryController::class, 'index'])
            ->middleware(['report_observe', 'permission_or_snapshot:sale.cancel.approve']);
        Route::get('/cancel-requests/{id}', [SaleCancelRequestController::class, 'show'])
            ->middleware('permission_or_snapshot:sale.cancel.approve');

        Route::post('/cancel-requests/{id}/decide', [SaleCancelRequestController::class, 'decide'])
            ->middleware('permission_or_snapshot:sale.cancel.approve');

        Route::post('/cancel-requests/{id}/confirm-delete', [SaleCancelRequestController::class, 'confirmDelete'])
            ->middleware('permission_or_snapshot:sale.cancel.approve');

        /**
         * REPORTS
         */
        Route::prefix('reports')->middleware(['report_observe', 'permission:report.view'])->group(function () {
            Route::get('/ledger', [ReportController::class, 'ledger']);
            Route::get('/marking', [ReportController::class, 'marking']);
            Route::get('/marking/config', [ReportController::class, 'markingConfig']);
            Route::get('/marking/configs', [ReportController::class, 'markingConfigs']);
            Route::get('/marking/config/{outletId}', [ReportController::class, 'markingConfigByOutlet']);
            Route::post('/marking/config', [ReportController::class, 'updateMarkingConfig']);
            Route::post('/marking/config/{outletId}', [ReportController::class, 'updateMarkingConfigByOutlet']);
            Route::post('/marking/apply-existing', [ReportController::class, 'applyExistingMarking']);
            Route::post('/marking/remove-all', [ReportController::class, 'removeAllMarking']);
            Route::post('/marking/{saleId}/toggle', [ReportController::class, 'toggleMarking']);
            Route::get('/item-sold', [ReportController::class, 'itemSold']);
            Route::get('/recent-sales', [ReportController::class, 'recentSales']);
            Route::get('/item-by-product', [ReportController::class, 'itemByProduct']);
            Route::get('/item-by-variant', [ReportController::class, 'itemByVariant']);
            Route::get('/rounding', [ReportController::class, 'rounding']);
            Route::get('/tax', [ReportController::class, 'tax']);
            Route::get('/discount', [ReportController::class, 'discount']);
            Route::get('/cashier-report', [ReportController::class, 'cashierReport']);
            Route::get('/cashier-report/cashiers', [ReportController::class, 'cashierReportCashiers']);
            Route::get('/cashier-report/{cashierId}', [ReportController::class, 'cashierReportByCashier']);
        });

       /**
 * OUTLET
 */
Route::get('/outlet', [OutletController::class, 'show'])
    ->middleware('permission:outlet.view');

// Multi-outlet admin: list all outlets
Route::get("/outlets", [OutletController::class, "index"])
    ->middleware("permission:auth.me");

Route::put('/outlet', [OutletController::class, 'update'])
    ->middleware('permission:outlet.update');

        /**
         * ADMIN (test)
         */
        Route::get('/admin/ping', function () {
            return ApiResponse::ok(['pong' => true], 'OK');
        })->middleware('permission:admin.access');

        // ERP-FIX-V1-I09: read the current role+level Matrix, not stale Spatie
        // pivots, for the Matrix administration bootstrap itself.
        Route::prefix('user-management')->middleware(\App\Http\Middleware\ErpFixV1I09MatrixPermission::class.':user_management.view')->group(function () {
            Route::get('/overview', [UserManagementController::class, 'overview']);

            Route::middleware(\App\Http\Middleware\ErpFixV1I09MatrixPermission::class.':user_management.edit')->group(function () {
                Route::post('/roles', [UserManagementController::class, 'storeRole']);
                Route::put('/roles/{id}', [UserManagementController::class, 'updateRole']);
                Route::post('/levels', [UserManagementController::class, 'storeLevel']);
                Route::put('/levels/{id}', [UserManagementController::class, 'updateLevel']);
                Route::post('/users', [UserManagementController::class, 'storeUser']);
                // ERP-PD-FIX-V1-I10: read-only guarded role-pivot preflight.
                // Existing UM Matrix View+Edit gates remain mandatory; no mutation endpoint.
                Route::get('/users/{userId}/role-pivot-preflight',
                    [\App\Http\Controllers\Api\V1\ErpPdFixV1I10RolePivotPreflightController::class, '__invoke']);
                Route::put('/users/{userId}/access', [UserManagementController::class, 'updateUserAccess']);
                // ERP-PD-FIX-V1-I18: guarded role migration route; inherits UM Matrix View+Edit and Sanctum.
                Route::get('/users/{userId}/i18-role-guard', [\App\Http\Controllers\Api\V1\ErpPdFixV1I18GuardedReassignmentController::class, 'preflight']);
                Route::post('/users/{userId}/i18-role-guard', [\App\Http\Controllers\Api\V1\ErpPdFixV1I18GuardedReassignmentController::class, 'apply']);
                Route::put('/users/bulk-access', [UserManagementController::class, 'bulkUpdateUserAccess']);
                Route::put('/users/{userId}/stakeholder-observer-scope', [UserManagementController::class, 'updateStakeholderObserverScope']);
                Route::put('/users/{userId}/profile', [UserManagementController::class, 'updateUserProfile']);
                Route::put('/users/{userId}/provision-control', [UserManagementController::class, 'updateUserProvisionControl']);
                Route::put('/outlets/{outletId}/delete-open-bill-pin', [UserManagementController::class, 'updateOutletDeleteBillPin']);
            });
            // I02: existing general editor OR dedicated Matrix edit action.
            Route::middleware(\App\Http\Middleware\ErpFixV1I09MatrixPermission::class.':user_management.matrix.edit')->group(function () {
                Route::put('/portal-permissions', [UserManagementController::class, 'updatePortalPermission']);
                Route::put('/portal-permissions/bulk', [UserManagementController::class, 'bulkPortalPermissions']);
                Route::put('/menu-permissions', [UserManagementController::class, 'updateMenuPermission']);
                Route::put('/menu-permissions/bulk', [UserManagementController::class, 'bulkMenuPermissions']);
            });
        });

        /**
         * CATEGORIES
         */
        Route::prefix('categories')->group(function () {
            Route::get('/', [CategoryController::class, 'index'])
                ->middleware('permission:category.view');

            Route::post('/', [CategoryController::class, 'store'])
                ->middleware('permission:category.create');

            Route::get('/{id}', [CategoryController::class, 'show'])
                ->middleware('permission:category.view');

            Route::put('/{id}', [CategoryController::class, 'update'])
                ->middleware('permission:category.update');

            Route::delete('/{id}', [CategoryController::class, 'destroy'])
                ->middleware('permission:category.delete');
        });

        /**
         * PRODUCTS
         */
        Route::prefix('products')->group(function () {
            Route::get('/', [ProductController::class, 'index'])
                ->middleware('permission_or_snapshot:product.view');

            Route::post('/', [ProductController::class, 'store'])
                ->middleware('permission:product.create');

            Route::get('/category-options', [ProductController::class, 'categoryOptions'])
                ->middleware('permission:product.view');

            Route::get('/{id}', [ProductController::class, 'show'])
                ->middleware('permission:product.view');

            Route::put('/{id}', [ProductController::class, 'update'])
                ->middleware('permission:product.update');

            Route::put('/{id}/outlet-active', [ProductController::class, 'setOutletActive'])
                ->middleware('permission:product.update');

            Route::delete('/{id}', [ProductController::class, 'destroy'])
                ->middleware('permission:product.delete');
        });

                /**
         * DISCOUNTS (Package Discount per outlet)
         */
        Route::prefix('discounts')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\DiscountController::class, 'index'])
                ->middleware('permission:discount.view');

            Route::post('/', [\App\Http\Controllers\Api\V1\DiscountController::class, 'store'])
                ->middleware('permission:discount.create');

            Route::get('/{id}', [\App\Http\Controllers\Api\V1\DiscountController::class, 'show'])
                ->middleware('permission:discount.view');

            Route::put('/{id}', [\App\Http\Controllers\Api\V1\DiscountController::class, 'update'])
                ->middleware('permission:discount.update');

            Route::delete('/{id}', [\App\Http\Controllers\Api\V1\DiscountController::class, 'destroy'])
                ->middleware('permission:discount.delete');
        });

/**
         * PAYMENT METHODS
         */
        Route::prefix('payment-methods')->group(function () {
            Route::get('/', [PaymentMethodController::class, 'index'])
                ->middleware('permission:payment_method.view');

            Route::post('/', [PaymentMethodController::class, 'store'])
                ->middleware('permission:payment_method.create');

            Route::get('/{id}', [PaymentMethodController::class, 'show']);

            Route::put('/{id}', [PaymentMethodController::class, 'update'])
                ->middleware('permission:payment_method.update');

            // Outlet-specific active toggle (admin selects outlet scope)
            Route::put('/{id}/outlet-active', [PaymentMethodController::class, 'setOutletActive'])
                ->middleware('permission:payment_method.update');

            Route::delete('/{id}', [PaymentMethodController::class, 'destroy'])
                ->middleware('permission:payment_method.delete');
        });

        /**
         * TAXES (global)
         */
        Route::prefix('taxes')->group(function () {
            Route::get('/', [TaxController::class, 'index'])
                ->middleware('permission:taxes.view');

            Route::post('/', [TaxController::class, 'store'])
                ->middleware('permission:taxes.create');

            // Used by POS bootstrap (cashier). Do NOT require taxes.* permission.
            // POS always uses default active tax automatically.
            Route::get('/default', [TaxController::class, 'default']);

            Route::get('/{id}', [TaxController::class, 'show'])
                ->middleware('permission:taxes.view');

            Route::put('/{id}', [TaxController::class, 'update'])
                ->middleware('permission:taxes.update');

            Route::put('/{id}/status', [TaxController::class, 'updateStatus'])
                ->middleware('permission:taxes.update');

            Route::delete('/{id}', [TaxController::class, 'destroy'])
                ->middleware('permission:taxes.delete');

            Route::post('/{id}/set-default', [TaxController::class, 'setDefault'])
                ->middleware('permission:taxes.update');
        });

    });


    Route::middleware(['pos_sync_auth', 'outlet_scope', 'outlet_timezone'])->group(function () {
        Route::get('/auth/pos-device-session', [AuthController::class, 'posDeviceSession']);

        Route::prefix('pos')->group(function () {
            Route::post('/checkout', [PosController::class, 'checkout'])
                ->middleware('permission:pos.checkout');

            Route::post('/offline-sync-audit', [PosController::class, 'offlineSyncAudit'])
                ->middleware('permission:pos.checkout');

            Route::post('/offline-sync-rescue', [PosController::class, 'offlineSyncRescue'])
                ->middleware('permission:pos.checkout');

            Route::post('/offline-sync-reconcile', [PosController::class, 'offlineSyncReconcile'])
                ->middleware('permission:pos.checkout');
        });
    });

});
