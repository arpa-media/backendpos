<?php

namespace App\Http\Controllers\Api\V1\OutletShopping;

use App\Http\Controllers\Api\V1\StockInventory\StockInventoryBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\OutletShopping\OutletShoppingStagedGrCompletionService;
use App\Services\OutletShopping\OutletShoppingAutoPostingService;
use App\Services\OutletShopping\OutletShoppingGoodsReceiptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OutletShoppingStagedGrCompletionController extends StockInventoryBaseController
{
    public function __construct(
        private readonly OutletShoppingStagedGrCompletionService $completion,
        private readonly OutletShoppingAutoPostingService $autoPosting,
        private readonly OutletShoppingGoodsReceiptService $goodsReceipts,
    )
    {
    }

    public function complete(Request $request, string $grId): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $payload = $request->validate([
            'lock_version' => ['required', 'integer', 'min:1'],
            'completion_key' => ['required', 'string', 'min:16', 'max:64'],
            'tax_idr' => ['nullable', 'regex:/^\d{1,15}$/'],
            'shipping_idr' => ['nullable', 'regex:/^\d{1,15}$/'],
            'discount_idr' => ['nullable', 'regex:/^\d{1,15}$/'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.gr_item_id' => ['required', 'string', 'distinct', 'max:36'],
            'items.*.qty_received_uom' => ['required', 'regex:/^\d{1,7}(?:\.\d{1,4})?$/'],
            'items.*.unit_price_idr' => ['required', 'regex:/^\d{1,15}$/'],
            'items.*.adjustment_reason' => ['nullable', 'string', 'max:1000'],
            'items.*.short_reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $this->completion->complete($grId, $outletId, $payload, $request->user()?->id);
        // This is called AFTER canonical stock+GR commit. Finance failures remain
        // visible in the existing outbox and cannot roll back receipt/stok.
        $this->autoPosting->afterGrCompleted($grId, $outletId, $request->user()?->id);
        return ApiResponse::ok($this->goodsReceipts->detail($grId, $outletId),
            'Goods Receipt Completed; Finance posted jika auto-post diaktifkan, jika tidak tetap antre.');
    }
}
