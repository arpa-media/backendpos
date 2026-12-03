<?php

namespace App\Http\Controllers\Api\V1\OutletShopping;

use App\Http\Controllers\Api\V1\StockInventory\StockInventoryBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\OutletShopping\OutletShoppingPoExecutionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OutletShoppingPoExecutionController extends StockInventoryBaseController
{
    public function __construct(private readonly OutletShoppingPoExecutionService $service)
    {
    }

    public function detail(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return ApiResponse::ok($this->service->detail($id, $outletId));
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $payload = $request->validate([
            'lock_version' => ['required', 'integer', 'min:1'],
            'approval_key' => ['required', 'string', 'min:16', 'max:64'],
        ]);
        return ApiResponse::ok($this->service->approve($id, $outletId, $payload, $request->user()),
            'Purchase Order disetujui.');
    }

    public function start(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $payload = $request->validate(['lock_version' => ['required', 'integer', 'min:1']]);
        return ApiResponse::ok($this->service->startRealization($id, $outletId,
            (int) $payload['lock_version'], $request->user()), 'Realisasi PO dimulai.');
    }

    public function prices(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $idr = ['required', 'regex:/^\d{1,15}$/'];
        $optionalIdr = ['nullable', 'regex:/^\d{1,15}$/'];
        $payload = $request->validate([
            'lock_version' => ['required', 'integer', 'min:1'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.po_item_id' => ['required', 'string', 'distinct', 'max:36'],
            'items.*.unit_price_idr' => $idr,
            'items.*.price_note' => ['nullable', 'string', 'max:1000'],
            'tax_idr' => $optionalIdr,
            'shipping_idr' => $optionalIdr,
            'discount_idr' => $optionalIdr,
        ]);
        return ApiResponse::ok($this->service->savePrices($id, $outletId, $payload, $request->user()),
            'Harga aktual setiap item dan total PO tersimpan.');
    }

    public function uploadInvoice(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $payload = $request->validate([
            'client_upload_key' => ['required', 'string', 'min:16', 'max:64'],
            'invoice' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ]);
        return ApiResponse::ok($this->service->uploadInvoice($id, $outletId,
            $payload['client_upload_key'], $request->file('invoice'), $request->user()),
            'Invoice tersimpan privat dan terhubung ke PO.');
    }

    public function invoice(Request $request, string $id, string $invoiceId): StreamedResponse|JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return $this->service->downloadInvoice($id, $invoiceId, $outletId);
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $payload = $request->validate([
            'lock_version' => ['required', 'integer', 'min:1'],
            'completion_key' => ['required', 'string', 'min:16', 'max:64'],
        ]);
        return ApiResponse::ok($this->service->complete($id, $outletId, $payload, $request->user()),
            'PO Completed; satu draft Goods Receipt dan satu event Finance PENDING dibuat.');
    }
}
