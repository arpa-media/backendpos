<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\Finance\FinanceFz02CoaCreateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class FinanceFz02CoaCreateController extends Controller
{
    public function __construct(private readonly FinanceFz02CoaCreateService $service) {}

    public function options(Request $request): JsonResponse
    {
        $input = $request->validate(['company_code'=>['required',Rule::in(['BKJB','MDMF','APB'])]]);
        return response()->json(['success'=>true,'data'=>$this->service->options($request,$input['company_code'])])
            ->header('Cache-Control','no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'company_code'=>['required',Rule::in(['BKJB','MDMF','APB'])],
            'code'=>['required','string','max:32','regex:/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,31}$/D'],
            'name'=>['required','string','min:3','max:180'],
            'account_type'=>['required',Rule::in([
                'ASSET','LIABILITY','EQUITY','REVENUE','COGS','EXPENSE','OTHER_INCOME','OTHER_EXPENSE','TAX',
            ])],
            'normal_balance'=>['nullable',Rule::in(['DEBIT','CREDIT'])],
            'parent_account_id'=>['nullable','string','size:26'],
            'is_header'=>['required','boolean'],
        ]);
        return response()->json(['success'=>true,'data'=>$this->service->create($request,$input)],201)
            ->header('Cache-Control','no-store, private');
    }
}
