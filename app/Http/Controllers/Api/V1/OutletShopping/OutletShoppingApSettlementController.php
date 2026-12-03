<?php

namespace App\Http\Controllers\Api\V1\OutletShopping;

use App\Http\Controllers\Api\V1\StockInventory\StockInventoryBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\OutletShopping\OutletShoppingApSettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class OutletShoppingApSettlementController extends StockInventoryBaseController
{
    public function __construct(private readonly OutletShoppingApSettlementService $settlements) {}

    public function overview(Request $request): JsonResponse
    {
        return $this->scoped($request, fn ($outlet) => $this->settlements->overview($outlet));
    }

    public function settle(Request $request, string $poId): JsonResponse
    {
        $data = $request->validate([
            'amount_idr' => ['required', 'regex:/^\d{1,15}(?:\.\d{1,2})?$/'],
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'payment_reference' => ['required', 'string', 'min:3', 'max:100'],
            'cash_bank_account_id' => ['required', 'string', 'max:36'],
            'client_request_key' => ['required', 'string', 'min:16', 'max:80', 'regex:/^[A-Za-z0-9:_\-]+$/'],
            'payment_proof' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
        ]);
        return $this->scoped($request, fn ($outlet) => $this->settlements->settle(
            $outlet, $poId, $data, $request->file('payment_proof'), $request->user()?->id));
    }

    public function reverse(Request $request, string $paymentId): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']]);
        return $this->scoped($request, fn ($outlet) => $this->settlements->reverse(
            $outlet, $paymentId, (string) $data['reason'], $request->user()?->id));
    }

    public function proof(Request $request, string $paymentId): BinaryFileResponse|JsonResponse
    {
        $outlet = $this->outletId($request);
        if ($outlet instanceof JsonResponse) return $outlet;
        try {
            $file = $this->settlements->proof($outlet, $paymentId);
            $mime = in_array($file['mime'], ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)
                ? $file['mime'] : 'application/octet-stream';
            return response()->file(Storage::disk('local')->path($file['path']), [
                'Content-Type' => $mime,
                'Content-Disposition' => 'inline; filename="payment-proof"',
                'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'OUTLET_SHOPPING_PAYMENT_PROOF', 404);
        }
    }

    private function scoped(Request $request, callable $call): JsonResponse
    {
        $outlet = $this->outletId($request);
        if ($outlet instanceof JsonResponse) return $outlet;
        try {
            return ApiResponse::ok($call($outlet));
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'OUTLET_SHOPPING_SETTLEMENT_GUARD', 422);
        }
    }
}
