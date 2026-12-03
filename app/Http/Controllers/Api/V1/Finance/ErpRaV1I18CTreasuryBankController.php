<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpRaV1\I12I13FinanceAuthority;
use App\Services\ErpRaV1\I18CTreasuryBankService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ErpRaV1I18CTreasuryBankController extends Controller
{
    public function __construct(
        private readonly I12I13FinanceAuthority $authority,
        private readonly I18CTreasuryBankService $service,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authority->actor($request, false);
        $data = $request->validate(['company_code' => 'required|in:BKJB,MDMF']);
        return response()->json(['data' => $this->service->catalog($data['company_code'])])
            ->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request): JsonResponse
    {
        $user = $this->authority->actor($request, true);
        $data = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'company_coa_id' => ['required', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'bank_name' => 'required|string|max:120',
            'account_name' => 'required|string|max:160',
            'account_number' => 'nullable|string|max:30',
            'treasury_account_id' => ['nullable', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'], // ERP_RA_V1_I18C_HF01_BANK_DIRECT_ENTRY
        ]);
        return response()->json(['data' => $this->service->save($data['company_code'],
            $data['company_coa_id'], $data, (string) $user->getKey())])
            ->header('Cache-Control', 'private, no-store');
    }
}
