<?php

namespace App\Http\Controllers\Api\V1\OutletShopping;

use App\Http\Controllers\Api\V1\StockInventory\StockInventoryBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\OutletShopping\OutletShoppingPoExecutionService;
use App\Services\OutletShopping\OutletShoppingReceivingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OutletShoppingReceivingController extends StockInventoryBaseController
{
    public function __construct(
        private readonly OutletShoppingReceivingService $receiving,
        private readonly OutletShoppingPoExecutionService $execution,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $id = $this->outletId($request);
        if ($id instanceof JsonResponse) return $id;
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['approved', 'realizing', 'completed'])],
            'q' => ['nullable', 'string', 'max:120'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        return ApiResponse::ok($this->receiving->index($id, $filters));
    }

    public function show(Request $request, string $poId): JsonResponse
    {
        $id = $this->outletId($request);
        if ($id instanceof JsonResponse) return $id;
        return ApiResponse::ok($this->receiving->detail($poId, $id));
    }

    public function start(Request $request, string $poId): JsonResponse
    {
        $id = $this->outletId($request);
        if ($id instanceof JsonResponse) return $id;
        $data = $request->validate(['lock_version' => ['required', 'integer', 'min:1']]);
        $this->execution->startRealization($poId, $id, (int) $data['lock_version'], $request->user());
        return ApiResponse::ok($this->receiving->detail($poId, $id));
    }

    public function prices(Request $request, string $poId): JsonResponse
    {
        $id = $this->outletId($request);
        if ($id instanceof JsonResponse) return $id;
        $idr = ['required', 'regex:/^\d{1,15}$/'];
        $data = $request->validate([
            'lock_version' => ['required', 'integer', 'min:1'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.po_item_id' => ['required', 'string', 'distinct', 'max:36'],
            'items.*.unit_price_idr' => $idr,
            'items.*.price_note' => ['nullable', 'string', 'max:1000'],
            'tax_idr' => ['nullable', 'regex:/^\d{1,15}$/'],
            'shipping_idr' => ['nullable', 'regex:/^\d{1,15}$/'],
            'discount_idr' => ['nullable', 'regex:/^\d{1,15}$/'],
        ]);
        $this->execution->savePrices($poId, $id, $data, $request->user());
        return ApiResponse::ok($this->receiving->detail($poId, $id));
    }

    public function invoice(Request $request, string $poId): JsonResponse
    {
        $id = $this->outletId($request);
        if ($id instanceof JsonResponse) return $id;
        $data = $request->validate([
            'client_upload_key' => ['required', 'string', 'min:16', 'max:64'],
            'invoice' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ]);
        $this->execution->uploadInvoice($poId, $id, $data['client_upload_key'],
            $request->file('invoice'), $request->user());
        return ApiResponse::ok($this->receiving->detail($poId, $id));
    }

    public function invoiceDownload(Request $request, string $poId, string $invoiceId): StreamedResponse|JsonResponse
    {
        $id = $this->outletId($request);
        if ($id instanceof JsonResponse) return $id;
        return $this->execution->downloadInvoice($poId, $invoiceId, $id);
    }

    public function prepare(Request $request, string $poId): JsonResponse
    {
        $id = $this->outletId($request);
        if ($id instanceof JsonResponse) return $id;
        $data = $request->validate([
            'lock_version' => ['required', 'integer', 'min:1'],
            'completion_key' => ['required', 'string', 'min:16', 'max:64'],
        ]);
        $this->execution->prepareReceiving($poId, $id, (int) $data['lock_version'], $request->user());
        // I05: no PO/GR finance posting during Receiving; Finance follows GR Complete.
        return ApiResponse::ok($this->receiving->detail($poId, $id));
    }

    public function proof(Request $request, string $poId): JsonResponse
    {
        $id = $this->outletId($request);
        if ($id instanceof JsonResponse) return $id;
        $data = $request->validate([
            'client_upload_key' => ['required', 'string', 'min:16', 'max:64'],
            'gr_item_ids' => ['required', 'array', 'min:1', 'max:100'],
            'gr_item_ids.*' => ['required', 'string', 'distinct', 'max:36'],
            'proof' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ]);
        return ApiResponse::ok($this->receiving->uploadProofs($poId, $id, $data['gr_item_ids'],
            $data['client_upload_key'], $request->file('proof'), $request->user()?->id));
    }

    public function proofDownload(Request $request, string $poId, string $proofId): StreamedResponse|JsonResponse
    {
        $id = $this->outletId($request);
        if ($id instanceof JsonResponse) return $id;
        return $this->receiving->downloadProof($poId, $id, $proofId);
    }

    private function validateBatch(Request $request): array
    {
        return $request->validate([
            'lock_version' => ['required', 'integer', 'min:1'],
            'batch_key' => ['required', 'string', 'min:16', 'max:64'],
            'receipt_date' => ['required', 'date_format:Y-m-d'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.gr_item_id' => ['required', 'string', 'distinct', 'max:36'],
            'items.*.qty_delta_uom' => ['required', 'regex:/^\d{1,7}(?:\.\d{1,4})?$/'],
            'items.*.short_reason' => ['nullable', 'string', 'max:1000'],
        ]);
    }

    public function partial(Request $request, string $poId): JsonResponse
    {
        $id = $this->outletId($request);
        if ($id instanceof JsonResponse) return $id;
        return ApiResponse::ok($this->receiving->stage($poId, $id,
            $this->validateBatch($request), 'partial', $request->user()?->id));
    }

    public function confirm(Request $request, string $poId): JsonResponse
    {
        $id = $this->outletId($request);
        if ($id instanceof JsonResponse) return $id;
        return ApiResponse::ok($this->receiving->stage($poId, $id,
            $this->validateBatch($request), 'final', $request->user()?->id),
            'Penerimaan dikonfirmasi. Draft Goods Receipt tersedia untuk review FnB Purchasing.');
    }
}
