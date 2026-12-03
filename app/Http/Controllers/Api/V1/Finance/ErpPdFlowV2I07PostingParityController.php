<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpPdFixV1\ErpPdFlowV2I07PostingParityService;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** Three independent Access Matrix view routes, one identical scoped read-model. */
final class ErpPdFlowV2I07PostingParityController extends Controller
{
    public function __construct(private readonly ErpPdFlowV2I07PostingParityService $service) {}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'company_code' => ['required', 'in:BKJB,MDMF,APB'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
            'search' => ['nullable', 'string', 'min:3', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/D'],
        ]);
        try {
            return ApiResponse::ok($this->service->list($request, (string) $filters['company_code'],
                (int) ($filters['per_page'] ?? 40), $filters['search'] ?? null));
        } catch (InvalidArgumentException $exception) {
            return ApiResponse::error($exception->getMessage(), 'ERP_PD_V2_I07_READ_MODEL', 422);
        }
        // AuthorizationException is intentionally NOT caught: HTTP 403 must survive.
    }
}
