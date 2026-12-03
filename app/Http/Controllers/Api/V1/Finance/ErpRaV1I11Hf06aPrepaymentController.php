<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpRaV1\ErpRaV1I11Hf06aPrepaymentService;
use Illuminate\Http\{JsonResponse, Request};

final class ErpRaV1I11Hf06aPrepaymentController extends Controller
{
    public function __construct(private readonly ErpRaV1I11Hf06aPrepaymentService $prepayments) {}

    public function preview(Request $request, string $id): JsonResponse
    {
        $args = $request->validate(['company_code' => 'required|in:BKJB,MDMF']);
        return response()->json(['data' => $this->prepayments->preview($request, $args['company_code'], $id)]);
    }

    public function stage(Request $request, string $id): JsonResponse
    {
        $args = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'fingerprint' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'confirm_evidence' => 'required|accepted',
            'confirm_no_double_post' => 'required|accepted',
            'confirm_cutoff' => 'required|accepted',
        ]);
        return response()->json(['data' => $this->prepayments->stage(
            $request, $args['company_code'], $id, $args['fingerprint'],
        )]);
    }
}
