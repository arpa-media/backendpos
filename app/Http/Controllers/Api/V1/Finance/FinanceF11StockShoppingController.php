<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceF11StockShoppingService;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class FinanceF11StockShoppingController extends Controller
{
    public function __construct(private readonly FinanceF11StockShoppingService $service) {}

    private function safe(callable $callback)
    {
        try { return ApiResponse::ok($callback()); }
        catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'F11_FINANCE_VALIDATION', 422);
        }
    }

    private function assertActionScope(Request $r, string $outlet): void
    {
        $scope = BackofficeOutletScope::resolve($r, FinanceOutletFilter::FILTER_ALL, false);
        $allowed = array_map('strval', $scope['outlet_ids'] ?? []);
        $corporate = (bool) $r->attributes->get('outlet_scope_can_adjust', false) && !OutletScope::isLocked($r);
        if (!$corporate && !in_array($outlet, $allowed, true)) {
            abort(403, 'Aksi Finance di luar scope outlet.');
        }
    }

    public function workspace(Request $r)
    {
        $d = $r->validate(['company_code' => ['required', Rule::in(['BKJB','MDMF','APB'])]]);
        return $this->safe(fn () => $this->service->workspace($d['company_code']));
    }

    public function details(Request $r, string $kind, string $id)
    {
        if (!in_array($kind, ['STOCK','SHOPPING'], true) || !preg_match('/^[a-zA-Z0-9]{26}$/D', $id)) abort(404);
        return $this->safe(fn () => $this->service->details($kind, $id));
    }

    public function mappings(Request $r)
    {
        $d = $r->validate(['company_code' => ['required', Rule::in(['BKJB','MDMF'])],
            'outlet_id' => ['required','string','size:26']]);
        return $this->safe(fn () => $this->service->mappings($d['company_code'], $d['outlet_id']));
    }

    public function saveMapping(Request $r)
    {
        $d = $r->validate([
            'company_code' => ['required', Rule::in(['BKJB','MDMF'])],
            'outlet_id' => ['required','string','size:26'],
            'role' => ['required', Rule::in(['INVENTORY','SUPPLIER_AP','INPUT_TAX','PRICE_VARIANCE'])],
            'v11_coa_id' => ['required','string','size:26'],
        ]);
        $this->assertActionScope($r, $d['outlet_id']);
        return $this->safe(fn () => $this->service->saveMapping($d['company_code'], $d['outlet_id'],
            $d['role'], $d['v11_coa_id'], (string) $r->user()?->getAuthIdentifier()));
    }

    private function grInput(Request $r): array
    {
        return $r->validate(['gr_id'=>['required','string','size:26'],
            'variance_evidence_ref'=>['nullable','string','max:300']]);
    }

    public function preview(Request $r)
    {
        $d=$this->grInput($r);
        return $this->safe(fn () => $this->service->previewAccrual($d['gr_id'], $d['variance_evidence_ref'] ?? ''));
    }

    public function draft(Request $r)
    {
        $d=$this->grInput($r);
        $extra=$r->validate([
            'source_sha256'=>['required','regex:/^[a-f0-9]{64}$/D'],
            'plan_sha256'=>['required','regex:/^[a-f0-9]{64}$/D'],
            'confirm_stock_valuation'=>['required','accepted'],
            'confirm_no_legacy'=>['required','accepted'],
        ]);
        return $this->safe(function()use($r,$d,$extra){
            $p=$this->service->previewAccrual($d['gr_id'], $d['variance_evidence_ref'] ?? '');
            $this->assertActionScope($r, (string) $p['source']['outlet_id']);
            if (!hash_equals($p['source_sha256'],$extra['source_sha256'])
                || !hash_equals($p['plan_sha256'],$extra['plan_sha256'])) {
                throw new InvalidArgumentException('Valuasi/mapping berubah sejak review.');
            }
            return $this->service->stageAccrual($d['gr_id'],$d['variance_evidence_ref']??'',
                $extra['source_sha256'],$extra['plan_sha256'],(string)$r->user()?->getAuthIdentifier());
        });
    }
}
