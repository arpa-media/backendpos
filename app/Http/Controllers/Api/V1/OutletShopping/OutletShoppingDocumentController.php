<?php

namespace App\Http\Controllers\Api\V1\OutletShopping;

use App\Http\Controllers\Api\V1\StockInventory\StockInventoryBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\OutletShopping\OutletShoppingDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class OutletShoppingDocumentController extends StockInventoryBaseController
{
    public function __construct(private readonly OutletShoppingDocumentService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $outletId = $this->listOutletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['draft', 'approved', 'realizing', 'completed', 'cancelled'])],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'q' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        return ApiResponse::ok($this->service->paginate($outletId, $filters));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return ApiResponse::ok($this->service->show($id, $outletId));
    }

    public function requestDocuments(Request $request, string $requestId): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return ApiResponse::ok($this->service->requestDocuments($requestId, $outletId));
    }

    public function ensure(Request $request, string $requestId): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return ApiResponse::ok($this->service->ensure($requestId, $outletId, $request->user()),
            'Approved Request dan draft PO digenerate idempotent.');
    }

    public function updateMessage(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $payload = $request->validate([
            'lock_version' => ['required', 'integer', 'min:1'],
            'message' => ['required', 'string', 'min:1', 'max:150000'],
        ]);
        return ApiResponse::ok($this->service->updateMessage($id, $outletId, $payload, $request->user()),
            'Pesan WA tersimpan sebagai versi baru; perubahan master supplier tidak mengubah snapshot.');
    }

    public function whatsappOpened(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $payload = $request->validate([
            'message_version' => ['required', 'integer', 'min:1'],
            'event_key' => ['required', 'string', 'min:16', 'max:64'],
        ]);
        return ApiResponse::ok($this->service->markWhatsappOpened($id, $outletId, $payload, $request->user()));
    }

    public function document(Request $request, string $id): Response|JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $query = $request->validate([
            'kind' => ['required', Rule::in(['request', 'approved', 'po'])],
            'download' => ['nullable', 'boolean'],
        ]);
        $po = $this->service->show($id, $outletId);
        $document = $this->service->renderDocument($po['request_id'], $outletId, $query['kind'], $id);
        return $this->htmlResponse($document, (bool) ($query['download'] ?? false));
    }

    public function requestDocument(Request $request, string $requestId): Response|JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $query = $request->validate([
            'kind' => ['required', Rule::in(['request', 'approved'])],
            'download' => ['nullable', 'boolean'],
        ]);
        $document = $this->service->renderDocument($requestId, $outletId, $query['kind']);
        return $this->htmlResponse($document, (bool) ($query['download'] ?? false));
    }

    private function htmlResponse(array $document, bool $download): Response
    {
        return response($document['html'], 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Disposition' => ($download ? 'attachment' : 'inline').'; filename="'.$document['filename'].'"',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
