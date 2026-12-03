<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\Fz08BankSettlementRuleService;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class Fz08BankSettlementRuleController extends Controller
{
    public function __construct(private readonly Fz08BankSettlementRuleService $service) {}

    private function outlets(Request $request): array
    {
        $s = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        return array_values(array_map('strval', $s['outlet_ids'] ?? []));
    }

    private function safe(callable $callback)
    {
        try { return ApiResponse::ok($callback()); }
        catch (InvalidArgumentException $e) { return ApiResponse::error($e->getMessage(), 'FZ08_MAPPING_INVALID', 422); }
    }

    public function index(Request $request)
    {
        return $this->safe(function () use ($request): array {
            $outlets = $this->outlets($request);
            return ['items'=>$this->service->rows($outlets), 'options'=>$this->service->options($outlets)];
        });
    }

    public function save(Request $request, ?string $id = null)
    {
        $data = $request->validate([
            'company_code'=>['required','in:BKJB,MDMF'],
            'outlet_id'=>['required','string','size:26'],
            'payment_method_id'=>['required','string','size:26'],
            'marking'=>['required','in:ALL,MARKING,UNMARKING'],
            'bank_coa_id'=>['required','string','size:26'],
            'settlement_days'=>['required','integer','between:1,30'],
            'mdr_rate'=>['required','numeric','between:0,100','decimal:0,5'],
            'mdr_fixed'=>['required','numeric','between:0,999999999','decimal:0,2'],
            'admin_rate'=>['required','numeric','between:0,100','decimal:0,5'],
            'admin_fixed'=>['required','numeric','between:0,999999999','decimal:0,2'],
            'is_active'=>['required','boolean'],
        ]);
        return $this->safe(fn () => $this->service->save($data, $this->outlets($request), $id));
    }
}
