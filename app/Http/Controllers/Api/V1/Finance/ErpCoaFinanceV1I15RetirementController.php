<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpCoaFinanceV1\I15LegacyCoaRetirementGateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ErpCoaFinanceV1I15RetirementController extends Controller
{
    public function __construct(private readonly I15LegacyCoaRetirementGateService $gate) {}

    public function catalog(Request $request): JsonResponse
    {
        return $this->respond($this->gate->catalog($request));
    }

    public function audit(Request $request): JsonResponse
    {
        return $this->respond($this->gate->audit($request));
    }

    private function respond(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])
            ->header('Cache-Control', 'private, no-store');
    }
}
