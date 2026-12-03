<?php

namespace App\Http\Controllers\Api\V1\OutletShopping;

use App\Http\Controllers\Api\V1\StockInventory\StockInventoryBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\OutletShopping\OutletShoppingRecapDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class OutletShoppingRecapDocumentController extends StockInventoryBaseController
{
    public function __construct(private readonly OutletShoppingRecapDocumentService $service)
    {
    }

    public function sources(Request $request): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $filters = $request->validate([
            'order_date' => ['required', 'date_format:Y-m-d'],
            'status' => ['required', Rule::in(['completed', 'realizing'])],
            'supplier_id' => ['required', 'string', 'max:36'],
            'supplier_name' => ['required', 'string', 'max:180'],
            'sku_id' => ['required', 'string', 'max:36'],
            'sku_code' => ['required', 'string', 'max:100'],
            'item_name' => ['required', 'string', 'max:255'],
            'order_uom_id' => ['required', 'string', 'max:36'],
            'order_uom' => ['required', 'string', 'max:50'],
            'base_uom' => ['present', 'nullable', 'string', 'max:50'],
            'base_uom_is_null' => ['required', 'boolean'],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        return ApiResponse::ok($this->service->sources($outletId, $filters));
    }

    public function show(Request $request, string $poId): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return ApiResponse::ok($this->service->dossier($poId, $outletId));
    }

    public function preview(Request $request, string $poId, string $kind): Response|JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        abort_unless(in_array($kind, ['request', 'approved', 'po', 'gr', 'timeline', 'message'], true), 404);
        $data = $request->validate([
            'version' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'download' => ['nullable', 'boolean'],
        ]);
        $doc = $this->service->document($poId, $outletId, $kind,
            isset($data['version']) ? (int) $data['version'] : null);
        $filename = str_replace(["\r", "\n", '"'], '', (string) $doc['filename']);
        $html = str_starts_with((string) $doc['mime'], 'text/html');
        return response($doc['bytes'], 200, [
            'Content-Type' => $doc['mime'],
            'Content-Disposition' => (! empty($data['download']) ? 'attachment' : 'inline').'; filename="'.$filename.'"',
            'Content-Security-Policy' => $html
                ? "default-src 'none'; style-src 'unsafe-inline'; sandbox; base-uri 'none'; form-action 'none'"
                : "default-src 'none'; sandbox",
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function attachment(Request $request, string $poId,
        string $kind, string $fileId): StreamedResponse|JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        abort_unless(in_array($kind, ['invoice', 'proof'], true), 404);
        $data = $request->validate(['download' => ['nullable', 'boolean']]);
        return $this->service->attachment($poId, $outletId, $kind, $fileId,
            (bool) ($data['download'] ?? false));
    }
}
