<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceF15AHf08LocalPeriodControlService;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;

final class FinanceF15AHf08LocalPeriodController extends Controller
{
    public function __construct(private readonly FinanceF15AHf08LocalPeriodControlService $periods) {}

    public function status(Request $request): mixed
    {
        $data = $request->validate([
            'company_code' => ['required', 'in:BKJB,MDMF'],
            'period_ym' => ['required', 'date_format:Y-m'],
        ]);
        try {
            return ApiResponse::ok($this->periods->status($data['company_code'], $data['period_ym']))
                ->header('Cache-Control', 'no-store');
        } catch (InvalidArgumentException|LogicException $error) {
            return ApiResponse::error($error->getMessage(), 'LOCAL_PERIOD_STATUS_FAILED', 422);
        }
    }

    public function apply(Request $request): mixed
    {
        $data = $request->validate([
            'company_code' => ['required', 'in:BKJB,MDMF'],
            'period_ym' => ['required', 'date_format:Y-m'],
            'action' => ['required', 'in:period-open,period-lock'],
            'plan_sha256' => ['required', 'regex:/^[a-f0-9]{64}$/i'],
            'approval_reference' => ['required', 'string', 'min:10', 'max:180'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $actor = (string) $request->user()?->getAuthIdentifier();
        if (!$actor) return ApiResponse::error('Sesi pengguna diperlukan.', 'UNAUTHENTICATED', 401);
        try {
            return ApiResponse::ok($this->periods->apply(
                $data['company_code'], $data['period_ym'], $data['action'],
                $data['plan_sha256'], $data['approval_reference'], $actor
            ))->header('Cache-Control', 'no-store');
        } catch (InvalidArgumentException|LogicException $error) {
            return ApiResponse::error($error->getMessage(), 'LOCAL_PERIOD_APPLY_BLOCKED', 422);
        }
    }
}
