<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\Finance\FinanceF01V11CoaEditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class FinanceF01V11CoaEditController extends Controller
{
    public function __construct(private readonly FinanceF01V11CoaEditService $service) {}

    public function update(Request $request, string $id): JsonResponse
    {
        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $id) !== 1) abort(422, 'ID CoA tidak valid.');
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'expected_code' => ['required', 'string', 'max:32'],
            'expected_name' => ['required', 'string', 'max:180'],
            'expected_account_type' => ['required', 'string', 'max:40'],
            'expected_normal_balance' => ['present', 'nullable', Rule::in(['DEBIT', 'CREDIT'])],
            'code' => ['required', 'string', 'max:32', 'regex:/^[A-Z0-9][A-Z0-9._\/-]{0,31}$/D'],
            'name' => ['required', 'string', 'min:3', 'max:180'],
            'account_type' => ['required', Rule::in([
                'ASSET', 'LIABILITY', 'EQUITY', 'REVENUE', 'COGS', 'EXPENSE',
                'OTHER_INCOME', 'OTHER_EXPENSE', 'TAX',
            ])],
            'normal_balance' => ['present', 'nullable', Rule::in(['DEBIT', 'CREDIT'])],
        ]);
        return response()->json(['success' => true, 'data' => $this->service->update($request, $id, $data)]);
    }
}
