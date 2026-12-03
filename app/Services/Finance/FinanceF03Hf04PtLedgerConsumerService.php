<?php

namespace App\Services\Finance;

use App\Services\ErpV11\I09CompanyCoaMappingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;

/**
 * New PT-only readers for I12 settlement source and I17 sales reclassification.
 * They are NOT wired into the existing I12/I17 production methods by HF04.
 * They never fall back to finance_journal_entries / finance_journal_entry_lines.
 */
final class FinanceF03Hf04PtLedgerConsumerService
{
    private const REFS = 'finance_f03_hf03_pt_domain_journal_refs';

    /** Up to 100 already-posted PT receivable allocations, tenant/outlet isolated. */
    public function settlementSources(string $company, array $allowedOutlets, array $filters = []): array
    {
        $company = self::company($company);
        if (!Schema::hasTable(self::REFS)) throw new LogicException('HF03 PT domain FK belum dimigrasi.');
        $outlets = array_values(array_unique(array_filter(array_map('strval', $allowedOutlets))));
        if ($outlets === []) return [];
        if (count($outlets) > 200) throw new InvalidArgumentException('Batas maksimal audit 200 outlet.');
        $q = DB::table('finance_reconciliation_payment_allocations as a')
            ->join('finance_reconciliation_payments as p', 'p.id', '=', 'a.reconciliation_payment_id')
            ->join('finance_reconciliations as r', 'r.id', '=', 'a.reconciliation_id')
            ->join('finance_v11_i11_sales_recon_links as l', function ($join): void {
                $join->on('l.reconciliation_id', '=', 'r.id')->on('l.marking', '=', 'a.marking')
                    ->on('l.reconciliation_version', '=', 'r.posting_version');
            })
            ->join('finance_general_postings as g', 'g.id', '=', 'l.general_posting_id')
            ->join(self::REFS.' as d', function ($join): void {
                $join->on('d.general_posting_id', '=', 'g.id')
                    ->on('d.source_row_id', '=', 'l.id')
                    ->on('d.company_code', '=', 'r.company_code')
                    ->on('d.posting_version', '=', 'g.posting_version')
                    ->where('d.module', '=', 'I11')
                    ->where('d.source_table', '=', 'finance_v11_i11_sales_recon_links')
                    ->where('d.status', '=', 'POSTED');
            })
            ->join('finance_pt_general_posting_links as gp_link', function ($join): void {
                $join->on('gp_link.general_posting_id', '=', 'g.id')
                    ->on('gp_link.posting_version', '=', 'd.posting_version')
                    ->on('gp_link.company_code', '=', 'd.company_code')
                    ->on('gp_link.journal_entry_id', '=', 'd.journal_entry_id');
            })
            ->join('finance_pt_journal_entries as j', function ($join): void {
                $join->on('j.id', '=', 'd.journal_entry_id')
                    ->on('j.company_code', '=', 'd.company_code');
            })
            ->where('r.company_code', $company)->whereIn('r.outlet_id', $outlets)
            ->where('r.status', 'POSTED')->where('g.status', 'POSTED')->where('j.status', 'POSTED')
            ->whereNull('l.posted_journal_id')
            ->whereNull('j.reversal_journal_id')->whereNull('d.reversal_journal_id')
            ->whereColumn('d.source_fingerprint', 'g.source_fingerprint')
            ->where('a.effective_actual_amount', '>', 0)->whereNotNull('p.payment_method_id')
            ->whereColumn('g.company_code', 'r.company_code')
            ->whereColumn('g.outlet_id', 'r.outlet_id')
            ->whereColumn('g.business_date', 'r.business_date')
            ->whereColumn('g.marking', 'a.marking')
            ->whereNotExists(function ($sub): void {
                // No active legacy posting for the same recon / marking.
                $sub->selectRaw('1')->from('finance_reconciliation_postings as old')
                    ->whereColumn('old.reconciliation_id', 'r.id')
                    ->whereColumn('old.marking', 'a.marking')
                    ->whereNull('old.reversal_journal_id');
            });
        foreach (['outlet_id' => 'r.outlet_id', 'marking' => 'a.marking'] as $param => $column) {
            if (!empty($filters[$param])) $q->where($column, $filters[$param]);
        }
        foreach (['date_from' => '>=', 'date_to' => '<='] as $param => $operator) {
            if (!empty($filters[$param])) $q->where('r.business_date', $operator, $filters[$param]);
        }
        $rows = $q->orderByDesc('r.business_date')->orderBy('a.id')->limit(100)
            ->get(['a.id as allocation_id','a.effective_actual_amount','a.marking',
                'p.payment_method_id','p.payment_method_name','r.id as reconciliation_id',
                'r.reconciliation_no','r.company_code','r.outlet_id','r.business_date',
                'g.id as general_posting_id','g.posting_version','d.source_row_id as i11_link_id',
                'd.journal_entry_id as pt_journal_id','j.journal_no as pt_journal_no']);
        return $rows->map(static fn ($row) => (array) $row)->all();
    }

    /** Exact net revenue using PT account ID; never compare V11 IDs to legacy account_id. */
    public function reclassRevenue(string $company, string $i11LinkId): array
    {
        $company = self::company($company);
        if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $i11LinkId)) {
            throw new InvalidArgumentException('ID link I11 tidak valid.');
        }
        $link = DB::table('finance_v11_i11_sales_recon_links as l')
            ->join('finance_general_postings as g', 'g.id', '=', 'l.general_posting_id')
            ->where('l.id', $i11LinkId)->where('g.company_code', $company)
            ->where('g.status', 'POSTED')
            ->first(['l.id','l.general_posting_id','l.marking','g.outlet_id',
                'g.company_code','g.posting_version','g.business_date']);
        if (!$link || !$link->outlet_id) throw new LogicException('I11 GP PT belum POSTED atau outlet tidak valid.');
        $domain = app(FinanceF03Hf03PtDomainJournalAdapter::class)
            ->inspect($company, (string) $link->general_posting_id);
        if ($domain['findings'] !== []) throw new LogicException('I11 PT lineage belum valid.');
        $matching = array_values(array_filter($domain['typed_pt_domain_references'], static fn ($row) =>
            $row['module'] === 'I11' && $row['source_row_id'] === $i11LinkId
            && $row['posting_version'] === (int) $link->posting_version
            && $row['status'] === 'POSTED' && $row['pt_fk_and_lineage_verified']));
        if (count($matching) !== 1) throw new LogicException('I11 belum memiliki satu PT POSTED journal reference aktif.');
        $key = I09CompanyCoaMappingService::mappingKey($company, (string) $link->outlet_id, null, 'SALES_REVENUE');
        $mapped = DB::table('finance_v11_coa_mappings as m')
            ->join('finance_v11_company_coas as c', 'c.id', '=', 'm.coa_id')
            ->where('m.mapping_key', $key)->where('m.company_code', $company)
            ->where('m.is_active', true)->where('c.company_code', $company)
            ->where('c.is_active', true)->where('c.is_postable', true)->where('c.is_header', false)
            ->first(['c.id as company_coa_id','c.code','c.account_type']);
        if (!$mapped || (string) $mapped->account_type !== 'REVENUE') {
            throw new LogicException('SALES_REVENUE belum terpetakan ke CoA pendapatan PT yang aktif.');
        }
        $lines = app(FinanceF03Hf03PtDomainJournalAdapter::class)
            ->readPtJournalLines($company, 'I11', $i11LinkId, (int) $link->posting_version);
        $net = 0;
        foreach ($lines as $line) {
            if ((string) $line['company_coa_id'] !== (string) $mapped->company_coa_id) continue;
            $net += PtJournalDraftPlanner::decimalToCents((string) $line['credit'])
                - PtJournalDraftPlanner::decimalToCents((string) $line['debit']);
        }
        if ($net <= 0) throw new LogicException('Tidak ada pendapatan PT positif pada jurnal I11.');
        return [
            'contract' => 'ERP-FIX-FINANCE-F03-HF04',
            'company_code' => $company,
            'reconciliation_link_id' => $i11LinkId,
            'general_posting_id' => (string) $link->general_posting_id,
            'pt_journal_entry_id' => (string) $matching[0]['pt_journal_id'],
            'revenue_company_coa_id' => (string) $mapped->company_coa_id,
            'revenue_account_code' => (string) $mapped->code,
            'revenue' => PtJournalDraftPlanner::centsToDecimal($net),
            'ledger_system' => 'PT_V11_JOURNAL',
            'database_writes' => 0,
        ];
    }

    private static function company(string $company): string
    {
        $company = strtoupper(trim($company));
        if (!in_array($company, ['BKJB','MDMF','APB'], true)) {
            throw new InvalidArgumentException('Company hanya BKJB/MDMF/APB.');
        }
        return $company;
    }
}
