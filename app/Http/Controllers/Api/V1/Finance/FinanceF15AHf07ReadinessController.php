<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceF15AHf07ActivationReadinessService;
use Illuminate\Http\Request;
use Throwable;

/** Existing Sanctum + GP VIEW matrix; strictly local, GET-only. */
final class FinanceF15AHf07ReadinessController extends Controller
{
    public function __construct(private readonly FinanceF15AHf07ActivationReadinessService $audit) {}

    public function readiness(Request $request): mixed
    {
        if (!$this->audit->httpAllowed()) {
            return ApiResponse::error('HF07 HTTP read-only hanya tersedia pada MySQL loopback pos_jaya lokal dengan opt-in.',
                'F15A_HF07_LOCAL_HTTP_GATE_OFF', 403);
        }
        $data = $request->validate([
            'company' => ['required','in:ALL,BKJB,MDMF,APB'],
            'period' => ['required','date_format:Y-m'],
            'posting' => ['nullable','string','size:26'],
            'reversal_date' => ['nullable','date_format:Y-m-d'],
        ]);
        try {
            return ApiResponse::ok($this->audit->audit($data['company'], $data['period'],
                $data['posting'] ?? null, $data['reversal_date'] ?? null));
        } catch (\InvalidArgumentException $error) {
            return ApiResponse::error($error->getMessage(), 'F15A_HF07_BAD_REQUEST', 422);
        } catch (Throwable $error) {
            report($error);
            return ApiResponse::error('HF07 audit gagal; lihat log backend.', 'F15A_HF07_AUDIT_FAILED', 503);
        }
    }
}
