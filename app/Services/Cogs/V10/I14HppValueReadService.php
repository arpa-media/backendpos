<?php

declare(strict_types=1);
namespace App\Services\Cogs\V10;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** I14 single-day HPP financial preflight. No journal/ledger writes. */
final class I14HppValueReadService
{
    private const MAX_SKUS = 2000;
    public function __construct(
        private readonly I13HppValuationReadService $i13,
        private readonly I09AllocationReadService $i09,
    ) {}
    public function assertReady(): void
    {
        $this->i13->assertReady(); $this->i09->assertReady();
        foreach (['cogs_v10_i14_posting_preparations','finance_cogs_postings','cogs_calculation_runs',
                  'finance_outlet_company_mappings','finance_cogs_account_mappings',
                  'finance_chart_of_accounts'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('I14 prerequisite missing: '.$table);
        }
    }
    public function outlets(?string $scope): array { return $this->i13->outlets($scope); }

    public function preview(string $outlet, string $date): array
    {
        $this->assertReady();
        // One single business date / submitted opname pair. Never silently extend the period.
        $v = $this->i13->preview($outlet, $date, $date, 1);
        if (($v['total_parts'] ?? 0) !== 1 || ($v['part_from'] ?? null) !== $date ||
            ($v['part_to'] ?? null) !== $date || count($v['days'] ?? []) !== 1) {
            throw new RuntimeException('I13 day coverage changed');
        }
        $opname = (string) ($v['days'][0]['stock_opname_id'] ?? '');
        $block = [];
        $a = $opname !== '' ? $this->i09->preview($outlet, $opname, 1, 1) : null;
        if ($opname === '') $block[] = 'MISSING_SUBMITTED_DAY_OPNAME';
        if (!($v['monetary_reconciled'] ?? false)) $block[] = 'I13_VALUATION_NOT_RECONCILED';
        if (!($a['ready_for_allocation'] ?? false)) $block[] = 'I09_ALLOCATION_NOT_READY';
        foreach ((array)($a['blockers'] ?? []) as $reason) $block[] = 'I09:'.$reason;
        if (($a['closing_date'] ?? $date) !== $date || ($a['stock_opname_id'] ?? $opname) !== $opname)
            $block[] = 'I09_DATE_OPNAME_DISAGREEMENT';
        $summary = I14HppValueMath::summarize($v, $a ?? []);
        foreach (['inventory_bridge_balance','hpp_allocation_difference','variance_allocation_difference'] as $field) {
            if ($summary[$field] !== '0.00') $block[] = 'RECONCILIATION_FAILED:'.$field;
        }
        if ($summary['hpp_cost_basis_bridge'] !== '0.00') $block[] = 'HISTORICAL_VS_CANONICAL_COST_BASIS_BRIDGE';
        // No silent netting of inventory adjustments into recipe HPP. I15 will specify their GL policy.
        foreach (['other_movement_signed_value','spoil_value','surplus_value',
                  'revaluation_value','rounding_adjustment_value'] as $field) {
            if ($summary[$field] !== '0.00') $block[] = 'UNMAPPED_ACCOUNTING_COMPONENT:'.$field;
        }
        if ($summary['actual_recipe_hpp_value'] === null ||
            ExactDecimal::compare($summary['actual_recipe_hpp_value'] ?? '0.00','0.00',2) <= 0)
            $block[] = 'NO_POSITIVE_HPP_TO_PREPARE';
        if (count($v['items'] ?? []) > self::MAX_SKUS) $block[] = 'SKU_LIMIT_EXCEEDED';
        if (count($v['items'] ?? []) === 0) $block[] = 'NO_PAR_STOCK_SKUS';
        foreach ($v['items'] as $r) {
            if (!($r['in_active_par'] ?? false) || !($r['monetary_reconciled'] ?? false) ||
                !($r['quantity_reconciled'] ?? false)) $block[] = 'SKU_COVERAGE_INCOMPLETE:'.($r['sku_id'] ?? 'unknown');
        }
        $mapping = $this->financeMapping($outlet, $date);
        $block = array_merge($block, $mapping['blockers']);
        $existingLegacy = $this->legacyPosting($outlet, $date);
        if ($existingLegacy['count'] > 0) $block[] = 'LEGACY_COGS_POSTING_OR_DRAFT_OVERLAPS_DATE';
        $journal = ['lines' => [], 'debit' => null,'credit' => null,'balanced' => false];
        if ($mapping['accounts'] !== null && $summary['historical_sold_hpp_value'] !== null &&
            $summary['allocated_variance_hpp_value'] !== null) {
            try {
                $journal = I14HppValueMath::journal(
                    $mapping['accounts']['cogs']['id'], $mapping['accounts']['variance']['id'],
                    $mapping['accounts']['inventory']['id'], $summary['historical_sold_hpp_value'],
                    $summary['allocated_variance_hpp_value']
                );
            } catch (\Throwable) { $block[] = 'JOURNAL_PREVIEW_INVALID'; }
        }
        if (!($journal['balanced'] ?? false)) $block[] = 'UNBALANCED_OR_EMPTY_JOURNAL_PREVIEW';
        // Check each SKU against I09 allocation; matching only the grand total is insufficient.
        $bySku = [];
        foreach ((array)($a['sku_summary'] ?? []) as $sku) {
            $id=(string)($sku['sku_id'] ?? '');
            if ($id === '' || isset($bySku[$id])) { $block[]='I09_DUPLICATE_ALLOCATION_SKU'; continue; }
            $bySku[$id]=$sku;
        }
        $rows=[]; $seen=[];
        foreach ($v['items'] as $sourceRow) {
            $row=I14HppValueMath::row($sourceRow);
            $id=$row['sku_id'];$seen[$id]=true;
            $aSku=$bySku[$id] ?? null;
            $allocated=I14HppValueMath::money($aSku['allocated_variance_value'] ?? null);
            $row['i09_allocated_variance_hpp_value']=$allocated;
            $row['i09_variance_qty_base']=$aSku['allocated_shortage_qty'] ?? null;
            if ($allocated === null || $allocated !== $row['residual_variance_value'])
                $block[]='I09_I13_SKU_ALLOCATION_MISMATCH:'.$id;
            $rows[]=$row;
        }
        foreach (array_keys($bySku) as $id) if (!isset($seen[$id])) $block[]='I09_ALLOCATION_SKU_NOT_IN_I13:'.$id;
        $block = array_values(array_unique($block)); sort($block, SORT_STRING);
        $fingerprint = I14HppValueMath::hash([
            'engine' => 'erp-v10-i14-preposting-v1', 'outlet' => $outlet, 'date' => $date,
            'i13' => $v['source_fingerprint'], 'i09' => $a['allocation_fingerprint'] ?? null,
            'scope' => $mapping['company_code'], 'accounts' => $mapping['accounts'],
            'legacy' => $existingLegacy, 'summary' => $summary, 'sku_rows' => $rows,
            'blockers' => $block,
        ]);
        $key = I14HppValueMath::hash(['erp-v10-i14-v1', $mapping['company_code'], $outlet, $date, $fingerprint]);
        $prepared = DB::table('cogs_v10_i14_posting_preparations')->where('outlet_id',$outlet)
            ->where('business_date',$date)->first(['id','source_fingerprint','idempotency_key','status','created_at']);
        $preparation = $prepared ? ['id'=>(string)$prepared->id,'status'=>(string)$prepared->status,
            'source_fingerprint'=>(string)$prepared->source_fingerprint,
            'source_matches'=>(bool)hash_equals((string)$prepared->source_fingerprint,$fingerprint),
            'idempotency_key'=>(string)$prepared->idempotency_key,
            'created_at'=>(string)$prepared->created_at] : null;
        if ($preparation && !$preparation['source_matches']) $block[] = 'OLD_PREPARATION_STALE';
        $block = array_values(array_unique($block)); sort($block,SORT_STRING);
        return [
            'engine' => 'erp-v10-i14-preposting-v1', 'read_only' => true, 'journal_posted' => false,
            'outlet_id' => $outlet, 'business_date' => $date, 'stock_opname_id' => $opname ?: null,
            'company_code' => $mapping['company_code'],
            'i13_source_fingerprint' => $v['source_fingerprint'],
            'i09_allocation_fingerprint' => $a['allocation_fingerprint'] ?? null,
            'source_fingerprint' => $fingerprint, 'idempotency_key' => $key,
            'coverage' => [
                'stock_days_expected'=>1, 'stock_days_verified'=>($v['monetary_reconciled'] ?? false) ? 1:0,
                'par_sku_count'=>count($rows), 'i09_ready'=>(bool)($a['ready_for_allocation'] ?? false),
                'unresolved_blockers'=>count($block),
            ],
            'summary' => $summary, 'items' => $rows,
            'journal_preview' => $journal, 'accounts' => $mapping['accounts'],
            'legacy' => $existingLegacy,
            'preparation' => $preparation,
            'can_prepare' => $block === [], 'posting_enabled' => false,
            'blockers' => $block,
            'notes' => [
                'I13 canonical date-end values and I09 historical recipe HPP are displayed separately.',
                'No implicit spoil, surplus, revaluation or cost-basis bridge journal.',
                'I14 preparation records ONLY immutable preview data, not a GL posting.',
                'I15 must independently recheck fresh source, COA, company, legacy, date lock and balanced journals.',
            ],
        ];
    }
    private function financeMapping(string $outlet,string $date): array
    {
        $block=[]; $company=null; $accounts=null;
        $mappings=DB::table('finance_outlet_company_mappings')->where('outlet_id',$outlet)
            ->where('is_active',true)->limit(2)->get(['company_code']);
        if ($mappings->count() !== 1) $block[] = 'FINANCE_COMPANY_MAPPING_MISSING_OR_AMBIGUOUS';
        else $company=strtoupper(trim((string)$mappings[0]->company_code));
        if ($company && !in_array($company,['BKJB','MDMF','APB'],true)) $block[]='UNSUPPORTED_COMPANY';
        if ($company) {
            $all=DB::table('finance_cogs_account_mappings')->where('company_code',$company)
                ->where('is_active',true)->where(static function($q) use($outlet): void {
                    $q->where('outlet_id',$outlet)->orWhereNull('outlet_id');
                })->get(['outlet_id','cogs_account_id','variance_account_id','inventory_account_id']);
            $specific=$all->filter(static fn($m) => (string)($m->outlet_id ?? '')===$outlet)->values();
            $global=$all->filter(static fn($m) => $m->outlet_id===null)->values();
            $selected=$specific->count() ? $specific : $global;
            if ($selected->count() !== 1) $block[]='FINANCE_COA_MAPPING_MISSING_OR_AMBIGUOUS';
            else {
                $map=$selected[0]; $accounts=[];
                foreach (['cogs'=>['cogs_account_id',['COGS','EXPENSE']],
                          'variance'=>['variance_account_id',['COGS','EXPENSE']],
                          'inventory'=>['inventory_account_id',['ASSET']]] as $purpose=>[$col,$types]) {
                    $account=DB::table('finance_chart_of_accounts')->where('id',(string)$map->{$col})->first(
                        ['id','code','name','account_type','is_active','is_postable']);
                    if (!$account || !(bool)$account->is_active || !(bool)$account->is_postable ||
                        !in_array(strtoupper((string)$account->account_type),$types,true)) {
                        $block[]='INVALID_COA:'.$purpose; $accounts=null; break;
                    }
                    $accounts[$purpose]=['id'=>(string)$account->id, 'code'=>(string)$account->code,
                        'name'=>(string)$account->name];
                }
            }
        }
        return ['company_code'=>$company,'accounts'=>$accounts,'blockers'=>$block];
    }
    private function legacyPosting(string $outlet,string $date): array
    {
        // Fail closed: a legacy draft/posted row overlapping the same date is not safe to duplicate.
        $rows=DB::table('finance_cogs_postings as p')
            ->join('cogs_calculation_runs as r','r.id','=','p.cogs_calculation_run_id')
            ->where('r.outlet_id',$outlet)->where('r.period_from','<=',$date)
            ->where('r.period_to','>=',$date)->whereIn('p.status',['DRAFT','POSTED'])
            ->orderBy('p.id')->limit(21)->get(['p.id','p.status']);
        return ['count'=>$rows->count(),'capped'=>$rows->count()===21,
            'references'=>$rows->take(20)->map(static fn($r) => ['id'=>(string)$r->id,'status'=>(string)$r->status])->all()];
    }
}
