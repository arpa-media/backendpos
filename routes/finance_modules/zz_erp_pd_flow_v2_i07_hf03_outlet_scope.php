<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Finance\ErpPdFlowV2I07PostingParityController;
use Illuminate\Support\Facades\Route;

/**
 * I07-HF03: apply the existing authenticated outlet-scope resolver to the
 * three I07 GET endpoints. FinanceRouteServiceProvider loads finance_modules
 * in sorted filename order, so this file is evaluated after the I07 `99_*`
 * route file. No duplicate route, permission override or ledger mutation.
 *
 * Without outlet_scope, I25 receives no outlet_scope_can_adjust attribute:
 * legitimate Corporate PRv2 rows (outlet_id NULL) are hidden as an empty 200.
 */
$i07Hf03Expected = [
    'api/v1/finance/erp-pd-v2-i07/purchasing' => true,
    'api/v1/finance/erp-pd-v2-i07/reconciliation' => true,
    'api/v1/finance/erp-pd-v2-i07/general-posting' => true,
];
$i07Hf03Controller = ErpPdFlowV2I07PostingParityController::class.'@index';

foreach (Route::getRoutes()->getRoutes() as $i07Hf03Route) {
    if (!isset($i07Hf03Expected[$i07Hf03Route->uri()])
        || !in_array('GET', $i07Hf03Route->methods(), true)
        || $i07Hf03Route->getActionName() !== $i07Hf03Controller) {
        continue;
    }

    // Existing `api`, `auth:sanctum` and per-page permission_or_snapshot
    // middleware remain mandatory. Resolver only fills trusted scope attrs.
    // Read action middleware directly. gatherMiddleware() may cache the list
    // before the new resolver is attached on Laravel 12.
    if (!in_array('outlet_scope', $i07Hf03Route->middleware(), true)) {
        $i07Hf03Route->middleware('outlet_scope');
    }
}

unset($i07Hf03Expected, $i07Hf03Controller, $i07Hf03Route);
