<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpPdFixV1\I25PoCommitmentReadService;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class ErpPdFixV1I25CommitmentController extends Controller
{
    public function __construct(private readonly I25PoCommitmentReadService $service) {}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'company_code' => ['required', 'in:BKJB,MDMF,APB'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        try {
            return ApiResponse::ok($this->service->list(
                $request, $filters['company_code'], (int)($filters['per_page'] ?? 30)
            ));
        } catch (InvalidArgumentException $exception) {
            return ApiResponse::error($exception->getMessage(), 'ERP_PD_I25_PREREQUISITE', 422);
        }
    }
}
