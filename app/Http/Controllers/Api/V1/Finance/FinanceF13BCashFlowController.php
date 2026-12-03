<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceF13BCashRuleService;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/** Finance VIEW is global; company-wide classification edits require corporate scope. */
final class FinanceF13BCashFlowController extends Controller
{
    public function __construct(private readonly FinanceF13BCashRuleService $rules) {}

    public function list(Request $request): mixed
    {
        $data=$request->validate(['company_code'=>['required',Rule::in(FinanceF13BCashRuleService::COMPANIES)],
            'q'=>['nullable','string','max:100']]);
        try { return ApiResponse::ok($this->rules->list($data['company_code'],$data['q']??'')); }
        catch(InvalidArgumentException $e) { return ApiResponse::error($e->getMessage(),'F13B_MAPPING',422); }
    }

    public function save(Request $request,string $coaId): mixed
    {
        if(!preg_match('/^[A-Za-z0-9]{26}$/D',$coaId)) abort(404);
        $data=$request->validate([
            'company_code'=>['required',Rule::in(FinanceF13BCashRuleService::COMPANIES)],
            'is_cash_account'=>['required','boolean'],
            'cash_flow_section'=>['nullable',Rule::in(FinanceF13BCashRuleService::SECTIONS)],
        ]);
        // PT-level classification changes all outlets, so never permit an outlet-scoped actor.
        abort_unless((bool)$request->attributes->get('outlet_scope_can_adjust',false)
            && !OutletScope::isLocked($request),403,'Mapping kas perusahaan memerlukan akses corporate Finance.');
        try { return ApiResponse::ok($this->rules->save($data['company_code'],$coaId,$data,
            (string)$request->user()?->getAuthIdentifier())); }
        catch(InvalidArgumentException $e) { return ApiResponse::error($e->getMessage(),'F13B_MAPPING',422); }
    }
}
