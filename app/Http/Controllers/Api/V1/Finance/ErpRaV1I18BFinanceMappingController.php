<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpRaV1\I12I13FinanceAuthority;
use App\Services\ErpRaV1\I18BFinanceBankMappingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ErpRaV1I18BFinanceMappingController extends Controller
{
    public function __construct(
        private readonly I12I13FinanceAuthority $rights,
        private readonly I18BFinanceBankMappingService $mapping,
    ) {}

    public function catalog(Request $request): JsonResponse
    {
        $input = $request->validate(['company_code' => 'required|in:BKJB,MDMF']);
        $this->rights->actor($request, false);
        return $this->ok($this->mapping->catalog((string) $input['company_code']));
    }

    public function save(Request $request): JsonResponse
    {
        $input = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'treasury_account_id' => ['required', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'company_coa_id' => ['required', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
        ]);
        $actor = $this->rights->actor($request, true);
        return $this->ok($this->mapping->save((string) $input['company_code'],
            (string) $input['treasury_account_id'], (string) $input['company_coa_id'],
            (string) $actor->getKey()));
    }

    private function ok(array $value): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $value])
            ->header('Cache-Control', 'private, no-store');
    }
}
