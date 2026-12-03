<?php

namespace App\Http\Controllers\Api\V1\OutletShopping;

use App\Http\Controllers\Api\V1\StockInventory\StockInventoryBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\OutletShopping\OutletShoppingDocumentChainService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OutletShoppingDocumentChainController extends StockInventoryBaseController
{
    public function __construct(private readonly OutletShoppingDocumentChainService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $data = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'status' => ['nullable', Rule::in(['draft', 'approved', 'realizing', 'completed', 'cancelled'])],
            'q' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        return ApiResponse::ok($this->service->index($outletId, $data));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return ApiResponse::ok($this->service->chain($id, $outletId));
    }

    public function preview(Request $request, string $id, string $kind): Response|JsonResponse
    {
        return $this->document($request, $id, $kind, false);
    }

    public function download(Request $request, string $id, string $kind): Response|JsonResponse
    {
        return $this->document($request, $id, $kind, true);
    }

    private function document(Request $request, string $id, string $kind, bool $download): Response|JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        abort_unless(in_array($kind, ['request', 'approved', 'po', 'message', 'gr', 'timeline'], true),
            404, 'Jenis dokumen tidak dikenal.');
        $data = $request->validate(['version' => ['nullable', 'integer', 'min:1', 'max:1000000']]);
        $document = $this->service->render($id, $outletId, $kind,
            isset($data['version']) ? (int) $data['version'] : null);
        $filename = str_replace(["\r", "\n", '"'], '', (string) $document['filename']);
        $isHtml = str_starts_with((string) $document['mime'], 'text/html');
        return response($document['bytes'], 200, [
            'Content-Type' => $document['mime'],
            'Content-Disposition' => ($download ? 'attachment' : 'inline').'; filename="'.$filename.'"',
            'Content-Security-Policy' => $isHtml
                ? "default-src 'none'; style-src 'unsafe-inline'; sandbox; base-uri 'none'; form-action 'none'"
                : "default-src 'none'; sandbox",
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function previewAttachment(Request $request, string $id, string $kind, string $fileId): StreamedResponse|JsonResponse
    {
        return $this->attachment($request, $id, $kind, $fileId, false);
    }

    public function downloadAttachment(Request $request, string $id, string $kind, string $fileId): StreamedResponse|JsonResponse
    {
        return $this->attachment($request, $id, $kind, $fileId, true);
    }

    private function attachment(Request $request, string $id, string $kind,
        string $fileId, bool $download): StreamedResponse|JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        abort_unless(in_array($kind, ['invoice', 'proof'], true), 404);
        return $this->service->attachment($id, $outletId, $kind, $fileId, $download);
    }
}
