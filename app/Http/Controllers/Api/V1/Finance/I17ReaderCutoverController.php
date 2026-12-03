<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpRaV1\{I17AccountingGateService, I17ReaderCutoverService};
use App\Support\ErpRaV1\I17ReaderAuthority;
use Illuminate\Http\{JsonResponse, Request};

final class I17ReaderCutoverController extends Controller
{
    public function __construct(
        private readonly I17ReaderAuthority $authority,
        private readonly I17AccountingGateService $gate,
        private readonly I17ReaderCutoverService $cutover,
    ) {}

    private function period(Request $request): array
    {
        $data = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'date_from' => 'required|date_format:Y-m-d',
            'date_to' => 'required|date_format:Y-m-d|after_or_equal:date_from',
            'marking' => 'required|in:ALL,MARKING,UNMARKING',
        ]);
        if ((new \DateTimeImmutable($data['date_from']))->diff(
            new \DateTimeImmutable($data['date_to']))->days > 31) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'date_from' => ['Periode pilot maksimal 31 hari.'],
            ]);
        }
        return $data;
    }

    private static function response(array $payload): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $payload])
            ->header('Cache-Control', 'private, no-store');
    }

    public function status(Request $request): JsonResponse
    {
        $company = $request->validate(['company_code' => 'required|in:BKJB,MDMF'])['company_code'];
        $this->authority->authorize($request, $company, 'view');
        return self::response($this->cutover->status($company));
    }

    public function audit(Request $request): JsonResponse
    {
        $data = $this->period($request);
        $actor = $this->authority->authorize($request, $data['company_code'], 'view');
        return self::response($this->gate->audit($data['company_code'], $data['date_from'],
            $data['date_to'], $data['marking'], $actor['outlet_ids'], true));
    }

    public function prepare(Request $request): JsonResponse
    {
        $data = $this->period($request) + $request->validate([
            'backup_sha256' => 'required|regex:/^[a-fA-F0-9]{64}$/D',
            'uat_sha256' => 'required|regex:/^[a-fA-F0-9]{64}$/D',
            'evidence_reference' => 'required|string|min:4|max:160',
            'uat_checklist' => 'required|array|size:8',
            'uat_checklist.*' => 'required|string|in:PL_BS_CF_PARITY,EXPORT_XLSX_PARITY,GL_TRIAL_BALANCE,HISTORICAL_OPENING_CUTOFF,OUTLET_MARKING_SCOPE,HTTP_NEGATIVE_PERMISSIONS,DUPLICATE_REPLAY_DRIFT,INVOICE_TAX_REVERSAL_RECONCILIATION',
        ]);
        $actor = $this->authority->authorize($request, $data['company_code'], 'prepare');
        return self::response($this->cutover->prepare($data, $actor));
    }

    public function activate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'deployment_reference' => 'required|string|min:4|max:160',
        ]);
        $actor = $this->authority->authorize($request, $data['company_code'], 'activate');
        return self::response($this->cutover->activate($data['company_code'],
            $data['deployment_reference'], $actor));
    }

    public function disable(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'reason' => 'required|string|min:8|max:250',
        ]);
        $actor = $this->authority->authorize($request, $data['company_code'], 'activate');
        return self::response($this->cutover->disable($data['company_code'], $data['reason'], $actor));
    }

    public function preview(Request $request, string $report): JsonResponse
    {
        if (!in_array($report, ['profit-loss', 'balance-sheet', 'cash-flow'], true)) abort(404);
        $data = $this->period($request);
        $actor = $this->authority->authorize($request, $data['company_code'], 'view');
        return self::response($this->cutover->pilotPreview($data['company_code'], $report,
            $data['date_from'], $data['date_to'], $data['marking'], $actor));
    }
}
