<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceF08PurchasingTimelineService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class FinanceF08PurchasingTimelineController extends Controller
{
    public function __construct(private readonly FinanceF08PurchasingTimelineService $service) {}

    private function assertBackoffice(Request $request): void
    {
        if (!$request->user() || !(bool) $request->user()->is_active) {
            throw new AuthorizationException('Akun Backoffice tidak aktif.');
        }
        $token = strtolower((string) ($request->user()->currentAccessToken()?->name ?? ''));
        if ($token === 'pos' || str_starts_with($token, 'pos:')) {
            throw new AuthorizationException('Token Android POS tidak berhak membuka Finance.');
        }
    }

    public function index(Request $request)
    {
        $this->assertBackoffice($request);
        $filters = $request->validate([
            'company_code' => ['nullable','in:BKJB,MDMF,APB'],
            'status' => ['nullable','string','max:48','regex:/^[A-Z_]+$/D'],
            'search' => ['nullable','string','min:3','max:64','regex:/^[A-Za-z0-9_-]+$/D'],
        ]);
        try {
            return ApiResponse::ok($this->service->index($filters));
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'ERP_FINANCE_F08_INVALID', 422);
        }
    }

    public function show(Request $request, string $id)
    {
        $this->assertBackoffice($request);
        try {
            return ApiResponse::ok($this->service->detail($id));
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'ERP_FINANCE_F08_INVALID', 422);
        }
    }
}
