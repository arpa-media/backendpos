<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpRaV1\ErpRaV1I20ePurchasingControlService;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class ErpRaV1I20ePurchasingControlController extends Controller
{
    public function __construct(private readonly ErpRaV1I20ePurchasingControlService $service) {}

    public function show(Request $request, string $id)
    {
        return $this->safe(fn () => ApiResponse::ok($this->service->show($request, $id)));
    }

    public function reimburseStages(Request $request)
    {
        $data = $request->validate([
            'company_code' => ['required','in:BKJB,MDMF'],
            'request_ids' => ['required','array','min:1','max:40'],
            'request_ids.*' => ['required','string','size:26'],
        ]);
        return $this->safe(fn () => ApiResponse::ok($this->service->reimburseStages(
            $request, $data['company_code'], $data['request_ids'])));
    }

    public function correct(Request $request, string $id)
    {
        $data = $request->validate([
            'expected_fingerprint' => ['required','string','size:64'],
            'reason' => ['required','string','min:10','max:2000'],
            'description' => ['nullable','string','max:5000'],
            'lines' => ['required','array','min:2','max:100'],
            'lines.*.v11_coa_id' => ['required','string','size:26'],
            'lines.*.debit' => ['required','numeric','min:0'],
            'lines.*.credit' => ['required','numeric','min:0'],
            'lines.*.description' => ['nullable','string','max:2000'],
        ]);
        return $this->safe(fn () => ApiResponse::ok($this->service->correct($request, $id, $data), 'Koreksi draft dicatat.'));
    }

    public function control(Request $request, string $id)
    {
        $data = $request->validate([
            'action' => ['required','in:CANCEL,RESTORE,REVERSE'],
            'reason' => ['required','string','min:10','max:2000'],
            'expected_control_version' => ['required','integer','min:0'],
        ]);
        return $this->safe(fn () => ApiResponse::ok($this->service->control($request, $id,
            $data['action'], $data['reason'], $data['expected_control_version']), 'Kontrol Purchasing diperbarui.'));
    }

    private function safe(callable $callback)
    {
        try { return $callback(); }
        catch (InvalidArgumentException $error) {
            return ApiResponse::error($error->getMessage(), 'ERP_RA_I20E_INVALID', 422);
        }
    }
}
