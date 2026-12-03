<?php

namespace App\Http\Controllers\Api\V1\OutletShopping;

use App\Http\Controllers\Api\V1\StockInventory\StockInventoryBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\OutletShopping\OutletShoppingApSettlementService;
use App\Services\OutletShopping\OutletShoppingFinancePostingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/** V20 controller retained; V21-I10 protects paid AP from reversal of parent PO/GR. */
final class OutletShoppingFinancePostingController extends StockInventoryBaseController
{
    public function __construct(
        private readonly OutletShoppingFinancePostingService $service,
        private readonly OutletShoppingApSettlementService $settlements,
    ) {}

    public function options(Request $request): JsonResponse
    {
        return $this->withScope($request, fn (string $outlet) => $this->service->options($outlet));
    }

    public function mapping(Request $request): JsonResponse
    {
        $data = $request->validate([
            'transit_account_id' => ['required', 'string', 'size:26'],
            'ap_account_id' => ['required', 'string', 'size:26'],
            'inventory_account_id' => ['required', 'string', 'size:26'],
            'marking' => ['required', Rule::in(['MARKING', 'UNMARKING'])],
        ]);
        return $this->withScope($request,
            fn (string $outlet) => $this->service->saveMapping($outlet, $data, $request->user()?->id));
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['nullable', Rule::in(['PO', 'GR'])],
            'status' => ['nullable', Rule::in(['pending', 'failed', 'needs_mapping',
                'posted', 'reversed', 'not_applicable'])],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);
        return $this->withScope($request, fn (string $outlet) => $this->service->listing($outlet, $data));
    }

    public function retry(Request $request, string $kind, string $id): JsonResponse
    {
        return $this->withScope($request,
            fn (string $outlet) => $this->service->processOne(strtoupper($kind), $id, $outlet, $request->user()?->id));
    }

    public function reverse(Request $request, string $kind, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']]);
        return $this->withScope($request, function (string $outlet) use ($kind, $id, $data, $request) {
            return DB::transaction(function () use ($kind, $id, $outlet, $data, $request) {
                // Lock the parent PO outbox before checking payments and calling the old
                // reverse service. This lock is also acquired by new settlement writes.
                if (strtoupper($kind) === 'PO') {
                    $po = DB::table('fnb_os_po_finance_outbox')
                        ->where('id', $id)->where('outlet_id', $outlet)
                        ->first(['po_id']);
                } else {
                    $po = DB::table('fnb_os_gr_finance_outbox as gf')
                        ->join('fnb_os_goods_receipts as gr', 'gr.id', '=', 'gf.gr_id')
                        ->where('gf.id', $id)->where('gf.outlet_id', $outlet)
                        ->where('gr.outlet_id', $outlet)->first(['gr.po_id']);
                }
                if ($po) {
                    DB::table('fnb_os_po_finance_outbox')->where('po_id', $po->po_id)
                        ->where('outlet_id', $outlet)->lockForUpdate()->first(['id']);
                    $this->settlements->ensureNoActiveSettlement($outlet, (string) $po->po_id);
                }
                return $this->service->reverse(strtoupper($kind), $id, $outlet,
                    (string) $data['reason'], $request->user()?->id);
            }, 3);
        });
    }

    private function withScope(Request $request, callable $callback): JsonResponse
    {
        $outlet = $this->outletId($request);
        if ($outlet instanceof JsonResponse) return $outlet;
        try {
            return ApiResponse::ok($callback($outlet));
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'OUTLET_SHOPPING_FINANCE_GUARD', 422);
        }
    }
}
