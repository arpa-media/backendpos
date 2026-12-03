<?php

namespace App\Console\Commands;

use App\Support\ErpV11\I23AuditRules as Rules;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Read-only go-live diagnostics. No writes, DDL, deletes, journal actions or
 * cache/materialization updates. Uses bounded anomaly samples, not full dumps.
 * Scope all large fact queries by business date and (where available) company.
 */
final class ErpV11I23LedgerIntegrityCommand extends Command
{
    protected $signature = 'erp-v11:i23-ledger-audit
        {--company=ALL : ALL, BKJB, MDMF, APB}
        {--from= : Business date YYYY-MM-DD; default 7-day window}
        {--to= : Business date YYYY-MM-DD; defaults to today Asia/Makassar}
        {--sample=10 : Maximum anomaly samples per check (1–20)}
        {--json : Emit JSON only for CI and review}
        {--strict : Treat warnings as failures}
        {--preflight : Verify installation tables and CoA coverage only}';

    protected $description = 'ERP V11 I23: strictly read-only, date-scoped ledger and posting lineage UAT audit.';

    /** @var list<string> */
    private array $companies = [];
    private string $from = '';
    private string $to = '';
    private int $sample = 10;
    private bool $silent = false;

    /** @var list<array<string,mixed>> */
    private array $results = [];

    private const REQUIRED = [
        'finance_chart_of_accounts', 'finance_journal_entries', 'finance_journal_entry_lines',
        'finance_general_postings', 'finance_general_posting_journals',
        'finance_v11_company_coas', 'finance_v11_outlet_aliases', 'finance_v11_coa_mappings',
        'finance_v11_i10_coa_gl_bridges', 'finance_v11_i11_sales_recon_links',
        'finance_v11_i12_settlements', 'finance_v11_i12_settlement_allocations',
        'finance_v11_i13_payroll_accruals', 'finance_v11_i13_payroll_payments',
        'finance_v11_i14_events', 'finance_v11_i15_events', 'finance_v11_i16_events',
        'finance_v11_i17_events', 'finance_v11_i18_events', 'finance_v11_i19_manual_events',
        'finance_reconciliation_payment_allocations', 'finance_reconciliations',
    ];

    public function handle(): int
    {
        $this->silent = (bool) $this->option('json');
        $company = strtoupper(trim((string) $this->option('company')));
        $this->sample = (int) $this->option('sample');
        $today = now('Asia/Makassar')->toDateString();
        $this->from = trim((string) $this->option('from')) ?: date('Y-m-d', strtotime($today.' -6 days'));
        $this->to = trim((string) $this->option('to')) ?: $today;

        if (!Rules::validCompany($company) || $this->sample < 1 || $this->sample > 20
            || !Rules::isBusinessDate($this->from) || !Rules::isBusinessDate($this->to)
            || $this->from > $this->to) {
            $this->emitError('Invalid arguments: --company=ALL|BKJB|MDMF|APB, --sample=1..20 and ordered YYYY-MM-DD business dates required.');
            return self::FAILURE;
        }
        // A bounded window avoids unplanned full-ledger scans on ~40 GB databases.
        if ((strtotime($this->to) - strtotime($this->from)) > 31 * 86400) {
            $this->emitError('The audit window may not exceed 32 business dates. Run multiple monthly windows instead.');
            return self::FAILURE;
        }
        $this->companies = $company === 'ALL' ? ['BKJB', 'MDMF', 'APB'] : [$company];
        if (!$this->silent) {
            $this->line("I23 READ-ONLY ledger audit | {$company} | {$this->from}..{$this->to} | sample {$this->sample}");
            $this->warn('Anomaly counts are samples (not full counts). PASS means no issue found by these checks in this window; it does not certify go-live.');
        }

        try {
            $missing = array_values(array_filter(self::REQUIRED, static fn (string $table) => !Schema::hasTable($table)));
            $this->add('schema_migrations', !$missing ? 'PASS' : 'BLOCKER',
                $missing ? 'Missing I08–I19/legacy table(s).' : 'Required legacy and V11 tables exist.',
                array_map(static fn ($name) => ['missing_table'=>$name], $missing));
            if ($missing) return $this->finish(); // fail closed rather than querying partial schema

            $this->checkCoaCoverage();
            if (!$this->option('preflight')) {
                $this->runDataChecks();
            }
        } catch (Throwable $e) {
            // Do not print SQL bindings or private data in error output.
            $this->add('audit_execution', 'BLOCKER', 'Database audit failed ('.get_class($e).'). Check server logs and schema, then rerun.', []);
        }
        return $this->finish();
    }

    private function checkCoaCoverage(): void
    {
        foreach ($this->companies as $company) {
            $active = DB::table('finance_v11_company_coas')
                ->where('company_code', $company)->where('is_active', true)->where('is_postable', true)->count();
            $bridges = DB::table('finance_v11_i10_coa_gl_bridges')
                ->where('company_code', $company)->where('is_active', true)->count();
            $maps = DB::table('finance_v11_coa_mappings')
                ->where('company_code', $company)->where('is_active', true)->count();
            $this->add('coa_ready_'.$company, $active > 0 && $bridges > 0 && $maps > 0 ? 'PASS' : 'BLOCKER',
                "postable_active={$active}; gl_bridges={$bridges}; active_mappings={$maps}; no auto-import or automatic mapping", []);
        }
    }

    private function runDataChecks(): void
    {
        $this->probe('coa_mapping_integrity', 'BLOCKER', function (): Builder {
            return DB::table('finance_v11_coa_mappings as m')
                ->leftJoin('finance_v11_company_coas as c', 'c.id', '=', 'm.coa_id')
                ->whereIn('m.company_code', $this->companies)->where('m.is_active', true)
                ->where(static fn (Builder $q) => $q->whereNull('c.id')->orWhereColumn('m.company_code','!=','c.company_code')
                    ->orWhere('c.is_active', '!=', 1)->orWhere('c.is_postable', '!=', 1))
                ->select('m.id', 'm.company_code');
        });
        $this->probe('coa_bridge_integrity', 'BLOCKER', function (): Builder {
            return DB::table('finance_v11_i10_coa_gl_bridges as b')
                ->leftJoin('finance_v11_company_coas as c','c.id','=','b.v11_coa_id')
                ->leftJoin('finance_chart_of_accounts as l','l.id','=','b.legacy_coa_id')
                ->whereIn('b.company_code', $this->companies)->where('b.is_active', true)
                ->where(static fn (Builder $q) => $q->whereNull('c.id')->orWhereNull('l.id')
                    ->orWhereColumn('b.company_code','!=','c.company_code')
                    ->orWhere('c.is_active','!=',1)->orWhere('c.is_postable','!=',1)
                    ->orWhere('l.is_active','!=',1)->orWhere('l.is_postable','!=',1))
                ->select('b.id','b.company_code');
        });

        $this->probe('posted_journal_imbalance', 'BLOCKER', function (): Builder {
            return $this->dateCompany(DB::table('finance_journal_entries as e'), 'e.business_date', 'e.company_code')
                ->where('e.status','POSTED')
                ->leftJoin('finance_journal_entry_lines as l','l.journal_entry_id','=','e.id')
                ->groupBy('e.id','e.journal_no','e.total_debit','e.total_credit')
                ->havingRaw('ABS(COALESCE(SUM(l.debit),0) - COALESCE(SUM(l.credit),0)) >= 0.005')
                ->orHavingRaw('ABS(COALESCE(SUM(l.debit),0) - e.total_debit) >= 0.005')
                ->orHavingRaw('ABS(COALESCE(SUM(l.credit),0) - e.total_credit) >= 0.005')
                ->orHavingRaw('COALESCE(SUM(l.debit),0) <= 0')
                ->select('e.id','e.journal_no','e.company_code');
        });
        $this->probe('posted_journal_invalid_lines', 'BLOCKER', function (): Builder {
            return $this->dateCompany(DB::table('finance_journal_entry_lines as l')
                ->join('finance_journal_entries as e','e.id','=','l.journal_entry_id'), 'e.business_date','e.company_code')
                ->where('e.status','POSTED')
                ->where(static fn (Builder $q) => $q->where('l.debit','<',0)->orWhere('l.credit','<',0)
                    ->orWhere(static fn (Builder $p) => $p->where('l.debit','>',0)->where('l.credit','>',0))
                    ->orWhere(static fn (Builder $p) => $p->where('l.debit','=',0)->where('l.credit','=',0)))
                ->select('l.id','e.journal_no','e.company_code');
        });
        $this->probe('posted_gp_missing_live_journal', 'BLOCKER', function (): Builder {
            return $this->dateCompany(DB::table('finance_general_postings as g'),'g.business_date','g.company_code')
                ->where('g.status','POSTED')
                ->whereNotExists(static fn ($sub) => $sub->selectRaw('1')->from('finance_general_posting_journals as gj')
                    ->whereColumn('gj.general_posting_id','g.id')->whereNull('gj.reversed_at'))
                ->select('g.id','g.company_code','g.source_code');
        });
        $this->probe('draft_gp_has_live_journal', 'BLOCKER', function (): Builder {
            return $this->dateCompany(DB::table('finance_general_postings as g'),'g.business_date','g.company_code')
                ->where('g.status','DRAFT')
                ->whereExists(static fn ($sub) => $sub->selectRaw('1')->from('finance_general_posting_journals as gj')
                    ->whereColumn('gj.general_posting_id','g.id')->whereNull('gj.reversed_at'))
                ->select('g.id','g.company_code','g.source_code');
        });
        $this->probe('gp_live_journal_mismatch', 'BLOCKER', function (): Builder {
            return $this->dateCompany(DB::table('finance_general_posting_journals as gj')
                ->join('finance_general_postings as g','g.id','=','gj.general_posting_id')
                ->leftJoin('finance_journal_entries as e','e.id','=','gj.journal_entry_id'), 'g.business_date','g.company_code')
                ->whereNull('gj.reversed_at')
                ->where(static fn (Builder $q) => $q->whereNull('e.id')->orWhere('e.status','!=','POSTED')
                    ->orWhereColumn('g.company_code','!=','e.company_code')
                    ->orWhereColumn('g.business_date','!=','e.business_date')
                    ->orWhereColumn('g.marking','!=','e.marking'))
                ->select('gj.id','g.id as general_posting_id','g.company_code');
        });
        $this->probe('multiple_live_journals_per_gp', 'BLOCKER', function (): Builder {
            return $this->dateCompany(DB::table('finance_general_posting_journals as gj')
                ->join('finance_general_postings as g','g.id','=','gj.general_posting_id'), 'g.business_date','g.company_code')
                ->whereNull('gj.reversed_at')->groupBy('g.id','g.company_code')
                ->havingRaw('COUNT(*) > 1')->select('g.id','g.company_code');
        });
        $this->probe('reversed_link_without_reversal', 'WARNING', function (): Builder {
            return $this->dateCompany(DB::table('finance_general_posting_journals as gj')
                ->join('finance_general_postings as g','g.id','=','gj.general_posting_id'), 'g.business_date','g.company_code')
                ->whereNotNull('gj.reversed_at')->whereNull('gj.reversal_journal_id')
                ->select('gj.id','g.company_code');
        });

        $this->probe('i11_sales_link_integrity','BLOCKER', function (): Builder {
            return $this->dateCompany(DB::table('finance_v11_i11_sales_recon_links as l')
                ->join('finance_reconciliations as r','r.id','=','l.reconciliation_id')
                ->leftJoin('finance_general_postings as g','g.id','=','l.general_posting_id'), 'r.business_date','r.company_code')
                ->where(static fn (Builder $q) => $q->whereNull('g.id')
                    ->orWhereColumn('r.company_code','!=','g.company_code')
                    ->orWhereColumn('r.business_date','!=','g.business_date')
                    ->orWhereColumn('r.outlet_id','!=','g.outlet_id')
                    ->orWhereColumn('l.marking','!=','g.marking'))
                ->select('l.id','r.company_code');
        });
        $this->probe('i12_settlement_amount_mismatch','BLOCKER', function (): Builder {
            return $this->dateCompany(DB::table('finance_v11_i12_settlements as s')
                ->leftJoin('finance_v11_i12_settlement_allocations as a','a.settlement_id','=','s.id'),
                's.latest_business_date','s.company_code')
                ->groupBy('s.id','s.company_code','s.gross_amount','s.bank_amount','s.mdr_amount','s.admin_amount')
                ->havingRaw('(ABS(COALESCE(SUM(a.gross_amount),0) - s.gross_amount) >= 0.005
                    OR ABS(s.gross_amount - (s.bank_amount + s.mdr_amount + s.admin_amount)) >= 0.005
                    OR s.gross_amount <= 0 OR s.bank_amount < 0 OR s.mdr_amount < 0 OR s.admin_amount < 0)')
                ->select('s.id','s.company_code');
        });
        $this->probe('i12_settlement_source_invalid','BLOCKER', function (): Builder {
            return $this->dateCompany(DB::table('finance_v11_i12_settlement_allocations as a')
                ->join('finance_v11_i12_settlements as s','s.id','=','a.settlement_id')
                ->leftJoin('finance_v11_i11_sales_recon_links as l', function ($join): void {
                    $join->on('l.reconciliation_id','=','a.reconciliation_id')->on('l.marking','=','s.marking');
                })
                ->leftJoin('finance_general_postings as g','g.id','=','l.general_posting_id'),
                's.latest_business_date','s.company_code')
                ->whereIn('s.status',['DRAFT','POSTED'])
                ->where(static fn (Builder $q) => $q->whereNull('l.id')->orWhereNull('g.id')
                    ->orWhere('g.status','!=','POSTED')
                    ->orWhereColumn('g.company_code','!=','s.company_code')
                    ->orWhereColumn('g.outlet_id','!=','s.outlet_id'))
                ->select('a.id','s.id as settlement_id','s.company_code');
        });
        $this->probe('i12_receivable_overallocation','BLOCKER', function (): Builder {
            // Scope by reconciliation business_date, but sum ALL allocations of those sources
            // (including settlements outside the audited period), so no false pass on H+N.
            return $this->dateCompany(DB::table('finance_reconciliation_payment_allocations as p')
                ->join('finance_reconciliations as r','r.id','=','p.reconciliation_id')
                ->join('finance_v11_i12_settlement_allocations as a','a.reconciliation_allocation_id','=','p.id')
                ->join('finance_v11_i12_settlements as s','s.id','=','a.settlement_id'), 'r.business_date','r.company_code')
                ->whereIn('s.status',['DRAFT','POSTED'])
                ->groupBy('p.id','r.company_code','p.effective_actual_amount')
                ->havingRaw('SUM(a.gross_amount) - p.effective_actual_amount >= 0.005')
                ->select('p.id','r.company_code');
        });

        foreach ([
            'finance_v11_i13_payroll_accruals' => ['date'=>'created_at','posted'=>true],
            'finance_v11_i13_payroll_payments' => ['date'=>'payment_date','posted'=>true],
            'finance_v11_i14_events' => ['date'=>'business_date','posted'=>true],
            'finance_v11_i15_events' => ['date'=>'business_date','posted'=>true],
            'finance_v11_i16_events' => ['date'=>'business_date','posted'=>true],
            'finance_v11_i17_events' => ['date'=>'business_date','posted'=>true],
            'finance_v11_i18_events' => ['date'=>'business_date','posted'=>true],
        ] as $table => $options) {
            $this->probe('posted_event_link_'.str_replace('finance_v11_','',$table),'BLOCKER', function () use ($table, $options): Builder {
                $q = DB::table($table.' as s')
                    ->leftJoin('finance_general_postings as g','g.id','=','s.general_posting_id')
                    ->whereIn('s.company_code',$this->companies)
                    ->where('s.status','POSTED');
                if ($options['date'] === 'created_at') {
                    // I13 accrual schema has no business_date; use creation window
                    // only for this check and label it accordingly in UAT notes.
                    $q->whereBetween('s.created_at',[$this->from.' 00:00:00',$this->to.' 23:59:59']);
                } else {
                    $q->whereBetween('s.'.$options['date'],[$this->from,$this->to]);
                }
                return $q->where(function (Builder $p) use ($options): void {
                    $p->whereNull('g.id')->orWhere('g.status','!=','POSTED')
                        ->orWhereColumn('g.company_code','!=','s.company_code');
                    if ($options['date'] === 'business_date') {
                        $p->orWhereColumn('g.business_date','!=','s.business_date')
                            ->orWhereRaw('NOT (g.outlet_id <=> s.outlet_id)');
                    }
                })->select('s.id','s.company_code');
            });
        }
        $this->probe('i15_intercompany_company_side', 'BLOCKER', function (): Builder {
            return $this->dateCompany(DB::table('finance_v11_i15_events as e'), 'e.business_date', 'e.company_code')
                ->where(static fn (Builder $q) => $q
                    ->where(static fn (Builder $p) => $p->whereIn('e.stage',['APB_RECEIVABLE','APB_COGS','APB_PAYMENT_RECEIVED','DISPATCH_TRANSIT'])
                        ->where('e.company_code','!=','APB'))
                    ->orWhere(static fn (Builder $p) => $p->whereIn('e.stage',['BUYER_RECEIPT','BUYER_PAYMENT'])
                        ->whereNotIn('e.company_code',['BKJB','MDMF'])))
                ->select('e.id','e.company_code','e.stage');
        });

        // I19 manual events deliberately retain references to deleted NEVER-POSTED drafts;
        // missing GP alone is not an error. A mismatched existing company is an error.
        $this->probe('i19_manual_event_company_mismatch','BLOCKER', function (): Builder {
            return $this->dateCompany(DB::table('finance_v11_i19_manual_events as m')
                ->join('finance_general_postings as g','g.id','=','m.posting_id'), 'm.business_date','m.company_code')
                ->whereColumn('m.company_code','!=','g.company_code')
                ->select('m.id','m.company_code');
        });
    }

    private function dateCompany(Builder $query, string $dateColumn, string $companyColumn): Builder
    {
        return $query->whereIn($companyColumn, $this->companies)->whereBetween($dateColumn,[$this->from,$this->to]);
    }

    /** @param callable():Builder $query */
    private function probe(string $code, string $severity, callable $query): void
    {
        try {
            $rows = $query()->limit($this->sample)->get()->map(static function ($row): array {
                // Only non-sensitive keys deliberately selected by the query are returned.
                return (array) $row;
            })->all();
            $this->add($code, $rows ? $severity : 'PASS',
                $rows ? 'Anomaly samples found; investigate source documents before go-live.' : 'No anomaly found in audit window.', $rows);
        } catch (Throwable $e) {
            $this->add($code,'BLOCKER','Check failed to execute ('.get_class($e).'); verify schema and query compatibility.', []);
        }
    }

    /** @param list<array<string,mixed>> $samples */
    private function add(string $code, string $status, string $message, array $samples): void
    {
        $item = ['check'=>$code,'status'=>$status,'message'=>$message,'samples'=>$samples];
        $this->results[] = $item;
        if (!$this->silent) {
            $this->line(sprintf('[%-7s] %-41s %s', $status, $code, $message));
            foreach ($samples as $sample) $this->line('    '.json_encode($sample, JSON_UNESCAPED_SLASHES));
        }
    }

    private function emitError(string $message): void
    {
        if ($this->silent) $this->line(json_encode(['status'=>'BLOCKER','error'=>$message]));
        else $this->error($message);
    }

    private function finish(): int
    {
        $blocked = count(array_filter($this->results, static fn ($x) => $x['status']==='BLOCKER'));
        $warnings = count(array_filter($this->results, static fn ($x) => $x['status']==='WARNING'));
        $status = $blocked > 0 ? 'BLOCKED' : ($warnings > 0 ? 'REVIEW' : 'CHECKS_PASS');
        if ($this->silent) {
            $this->line(json_encode([
                'version'=>'ERP-V11-I23','mode'=>'READ_ONLY','status'=>$status,
                'scope'=>['companies'=>$this->companies,'business_date_from'=>$this->from,'business_date_to'=>$this->to],
                'sample_limit'=>$this->sample,'not_a_full_accounting_certification'=>true,
                'checks'=>$this->results,
            ],JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line("Audit summary: {$status}; {$blocked} blocker check(s), {$warnings} warning check(s).");
            $this->warn('A zero-blocker run is only an automated gate. Complete UAT_MATRIX.md before cutover.');
        }
        return ($blocked || ($warnings && $this->option('strict'))) ? self::FAILURE : self::SUCCESS;
    }
}
