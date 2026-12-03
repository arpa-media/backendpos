<?php

namespace App\Http\Controllers\Api\V1\OutletShopping;

use App\Http\Controllers\Api\V1\StockInventory\StockInventoryBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\OutletShopping\OutletShoppingGoodsReceiptService;
use App\Services\OutletShopping\OutletShoppingPoExecutionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OutletShoppingGoodsReceiptController extends StockInventoryBaseController
{
    public function __construct(
        private readonly OutletShoppingGoodsReceiptService $service,
        private readonly OutletShoppingPoExecutionService $execution,
    )
    {
    }

    public function index(Request $request): JsonResponse
    {
        $outletId = $this->listOutletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['draft', 'partial', 'completed'])],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        return ApiResponse::ok($this->service->index($outletId, $filters));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return ApiResponse::ok($this->service->detail($id, $outletId));
    }

    /** Read-only invoice preview under GR-view permission; no invoice re-upload. */
    public function invoiceDownload(Request $request, string $id, string $invoiceId): StreamedResponse|JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $gr = $this->service->detail($id, $outletId);
        return $this->execution->downloadInvoice((string) $gr['po_id'], $invoiceId, $outletId);
    }

    public function evidence(Request $request, string $id, string $itemId): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $data = $request->validate([
            'client_upload_key' => ['required', 'string', 'min:16', 'max:64'],
            'proof' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ]);
        return ApiResponse::ok($this->service->uploadEvidence($id, $itemId, $outletId,
            $data['client_upload_key'], $request->file('proof'), $request->user()?->id),
            'Bukti per baris tersimpan privat.');
    }

    public function downloadEvidence(Request $request, string $id, string $evidenceId): StreamedResponse|JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return $this->service->downloadEvidence($id, $evidenceId, $outletId);
    }

    private function validatedBatch(Request $request): array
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

    /** Only this method is exposed to gr.receive: partial receipt; it can NEVER close the GR. */
    public function receive(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $data = $this->validatedBatch($request);
        $data['mode'] = 'partial'; // Server-owned constant; discard any client-provided mode.
        return ApiResponse::ok($this->service->confirmBatch($id, $outletId, $data, $request->user()?->id),
            'Batch parsial diposting; finalisasi tetap memerlukan izin gr.complete.');
    }

    /** Dedicated gr.complete permission; caller can finalize short receipt with documented evidence. */
    public function close(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $data = $this->validatedBatch($request);
        $data['mode'] = 'final'; // Server-owned constant; cannot be spoofed through /receive.
        return ApiResponse::ok($this->service->confirmBatch($id, $outletId, $data, $request->user()?->id),
            'GR Completed. Semua batch stok telah diposting idempotent; event Finance PENDING dibuat.');
    }
}
