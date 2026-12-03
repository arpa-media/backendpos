<?php

namespace App\Http\Controllers\Api\V1\OutletShopping;

use App\Http\Controllers\Api\V1\StockInventory\StockInventoryBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\OutletShopping\OutletShoppingApprovalListService;
use App\Services\OutletShopping\OutletShoppingApprovalService;
use App\Support\BackofficeOutletScope;
use App\Support\OutletScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OutletShoppingApprovalController extends StockInventoryBaseController
{
    public function __construct(private readonly OutletShoppingApprovalService $service)
    {
    }

    public function index(Request $request, OutletShoppingApprovalListService $listing): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['submitted', 'approved', 'partially_approved', 'rejected'])],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'q' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $outletId = OutletScope::id($request);
        if ($outletId !== null) {
            // Header X-Outlet-Id is validated by ResolveOutletScope middleware.
            $authorizedIds = [$outletId];
        } elseif ((bool) $request->attributes->get('outlet_scope_can_adjust', false)
            && OutletScope::mode($request) === 'ALL') {
            // Global listing is read-only. Every mutation still requires one outlet ID.
            $authorizedIds = BackofficeOutletScope::resolve($request, 'ALL', false)['outlet_ids'];
        } else {
            // An outlet-locked / unassigned user may not bypass outlet isolation.
            $missingOutlet = $this->outletId($request);
            if ($missingOutlet instanceof JsonResponse) return $missingOutlet;
            $authorizedIds = [$missingOutlet];
        }

        return ApiResponse::ok($listing->paginate($authorizedIds, $filters));
    }

    public function supplierOptions(Request $request): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return ApiResponse::ok($this->service->supplierOptions($outletId));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return ApiResponse::ok($this->service->show($id, $outletId));
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $payload = $request->validate([
            'decision_key' => ['required', 'string', 'min:16', 'max:64'],
            'request_lock_version' => ['required', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.request_item_id' => ['required', 'string', 'distinct'],
            'items.*.approved_qty' => ['required', 'numeric', 'min:0', 'max:99999999999999', 'decimal:0,4'],
            'items.*.supplier_id' => ['nullable', 'string', 'max:36'],
            'items.*.supplier_phone' => ['nullable', 'string', 'max:64'],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
        ]);
        return ApiResponse::ok($this->service->approve($id, $outletId, $payload, $request->user()),
            'Keputusan Outlet Request tersimpan dan terkunci. Draft PO dibuat di I05.');
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $payload = $request->validate([
            'decision_key' => ['required', 'string', 'min:16', 'max:64'],
            'request_lock_version' => ['required', 'integer', 'min:1'],
            'notes' => ['required', 'string', 'max:2000'],
        ]);
        return ApiResponse::ok($this->service->reject($id, $outletId, $payload, $request->user()),
            'Seluruh baris Outlet Request ditolak dengan alasan tercatat.');
    }
}
