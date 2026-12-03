<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpCoaFinanceV1\I08SettlementMappingService;
use App\Services\ErpCoaFinanceV1\I08SettlementMappingXlsxReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class ErpCoaFinanceV1I08SettlementMappingController extends Controller
{
    public function __construct(
        private readonly I08SettlementMappingService $service,
        private readonly I08SettlementMappingXlsxReader $reader,
    ) {}

    public function catalog(Request $request): JsonResponse
    {
        $c = $this->company($request);
        return $this->reply($this->service->catalog($c, $this->service->allowed($request, $c)));
    }

    public function export(Request $request): BinaryFileResponse
    {
        $data = $request->validate(['company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'outlet_id' => ['nullable', 'string', 'size:26']]);
        $company = $data['company_code'];
        $path = $this->service->exportXlsx($company, $this->service->allowed($request, $company),
            $data['outlet_id'] ?? null);
        return response()->download($path, "I08-BANK-SETTLEMENT-{$company}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
        ])->deleteFileAfterSend(true);
    }

    public function importPreview(Request $request): JsonResponse
    {
        $data = $request->validate(['company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'file' => ['required', 'file', 'mimes:xlsx', 'max:2048']]);
        $company = $data['company_code'];
        $allowed = $this->service->allowed($request, $company);
        $rows = $this->reader->read($data['file']->getRealPath());
        return $this->reply($this->service->preview($company, $rows, $allowed, (string) $request->user()->id));
    }

    public function manualPreview(Request $request): JsonResponse
    {
        $data = $request->validate(['company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'rows' => ['required', 'array', 'min:1', 'max:500'], 'rows.*' => ['required', 'array']]);
        $company = $data['company_code'];
        return $this->reply($this->service->preview($company, $data['rows'],
            $this->service->allowed($request, $company), (string) $request->user()->id));
    }

    public function commit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'issued_at' => ['required', 'integer', 'min:1'],
            'confirmation_token' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'signed_rows' => ['required', 'array', 'min:1', 'max:500'],
            'signed_rows.*' => ['required', 'array'],
            'signed_rows.*._base_revision' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
        ]);
        $company = $data['company_code'];
        return $this->reply($this->service->commit($company, $data['signed_rows'],
            (int) $data['issued_at'], $data['confirmation_token'],
            $this->service->allowed($request, $company), (string) $request->user()->id));
    }

    private function company(Request $request): string
    {
        return $request->validate(['company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])]])['company_code'];
    }

    private function reply(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])
            ->header('Cache-Control', 'private, no-store');
    }
}
