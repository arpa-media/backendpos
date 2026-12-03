<?php

namespace App\Services\ErpCoaFinanceV1;

use App\Support\BackofficeOutletScope;
use App\Support\Finance\FinanceGeneralPostingReadGate;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * I13: bounded, source-backed PREVIEW of effective GL, scoped by source journal PT.
 * No journal mutations, balance snapshot assumptions, or automatic intercompany elimination.
 */
final class I13ReportScopeMarkingPreviewService
{
    public const CONTRACT = 'ERP-COA-FINANCE-V1-I13';
    public const GATE = 'BLOCKED_PENDING_FINANCE_AND_LIVE_DB_SIGNOFF';
    private const TYPES = ['profit-loss','balance-sheet','cash-flow'];
    private const COMPANIES = ['BKJB','MDMF','APB'];
    private const MAX_DAYS = 31;

    public function __construct(private readonly I05OutletPaymentMappingService $outlets) {}

    private function ready(): void
    {
        foreach ([I03CanonicalCoaService::MASTER, I06CanonicalGlBridgeService::MAP,
            'finance_journal_entries','finance_journal_entry_lines','finance_general_postings',
            'finance_general_posting_journals','finance_outlet_company_mappings',
            'finance_financial_statement_rules','outlets'] as $table) {
            if (!Schema::hasTable($table))
                throw ValidationException::withMessages(['setup' => ["I13 memerlukan tabel {$table} pada DB; migrasi I03/I06/Finance harus siap."]]);
        }
        FinanceGeneralPostingReadGate::assertAvailable();
    }

    private function corporate(Request $request): bool
    {
        return (bool) $request->attributes->get('outlet_scope_can_adjust', false)
            && !OutletScope::isLocked($request);
    }

    public function catalog(Request $request): array
    {
        $this->ready();
        $corporate = $this->corporate($request);
        $auth = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        $ids = array_values(array_unique(array_map('strval', $auth['outlet_ids'] ?? [])));
        $q = DB::table('outlets as o')->join('finance_outlet_company_mappings as f', 'f.outlet_id', '=', 'o.id')
            ->where('o.is_active', true)->where('f.is_active', true)
            ->whereIn('f.company_code', ['BKJB','MDMF']);
        if (!$corporate) {
            if (!$ids) abort(403, 'Tidak ada outlet Finance terotorisasi untuk preview laporan.');
            $q->whereIn('o.id', $ids);
        }
        $outlets = $q->orderBy('f.company_code')->orderBy('o.name')
            ->get(['o.id','o.name','o.code','f.company_code'])
            ->unique(fn ($o) => $o->company_code.'|'.$o->id)->values()->all();
        return ['contract' => self::CONTRACT,
            'today' => CarbonImmutable::now('Asia/Makassar')->toDateString(),
            'business_timezone' => 'Asia/Makassar', 'marking' => 'UNMARKING',
            'corporate_scope' => $corporate, 'outlets' => $outlets,
            'companies' => $corporate ? self::COMPANIES : [],
            'combined_scope' => $corporate ? 'BKJB_MDMF_ONLY' : null,
            'apb_independent' => true, 'read_only' => true,
            'posting_armed' => false, 'production_readiness' => self::GATE];
    }

    /** @return array{mode:string,companies:array,allowed:array,corporate:bool,outlet:?string} */
    private function scope(Request $request, array $filters): array
    {
        $mode = $filters['scope']; $company = $filters['company_code'] ?? null;
        $outlet = $filters['outlet_id'] ?? null;
        $corporate = $this->corporate($request);
        if ($mode !== 'OUTLET' && !$corporate) abort(403, 'Preview PT/Agregat hanya untuk corporate scope unlocked.');
        if ($mode === 'COMBINED') {
            if ($company || $outlet) abort(422, 'Gabungan hanya BKJB+MDMF, tanpa parameter PT/outlet.');
            $companies = ['BKJB','MDMF'];
        } else {
            if (!in_array($company, self::COMPANIES, true)) abort(422, 'Pilih PT BKJB/MDMF/APB.');
            if ($mode === 'OUTLET' && (!$outlet || $company === 'APB'))
                abort(422, 'Outlet wajib dari BKJB/MDMF; APB CoA berdiri sendiri PT-wide.');
            if ($mode === 'PT' && $outlet) abort(422, 'Filter outlet tidak diperkenankan untuk cakupan PT.');
            $companies = [$company];
        }
        $allowed = [];
        foreach ($companies as $pt) {
            $this->outlets->assertReady($pt);
            // APB has no approved outlet aliases in this contract: corporate journal
            // with NULL outlet_id only; never include a guessed buyer outlet.
            $allowed[$pt] = $pt === 'APB' ? [] : $this->outlets->allowedOutlets($request, $pt);
        }
        if ($mode === 'OUTLET') {
            $this->outlets->requireOutlet((string) $company, (string) $outlet, $allowed[$company]);
            $allowed[$company] = [$outlet];
        }
        return ['mode' => $mode, 'companies' => $companies, 'allowed' => $allowed,
            'corporate' => $corporate, 'outlet' => $outlet];
    }

    private function window(array $filters, string $type): array
    {
        $today = CarbonImmutable::now('Asia/Makassar')->toDateString();
        if ($type === 'balance-sheet') {
            $asOf = !empty($filters['as_of']) ? $filters['as_of'] : $today;
            $from = CarbonImmutable::parse($asOf, 'Asia/Makassar')->subDays(30)->toDateString();
            return [$from, $asOf, 'BUSINESS'];
        }
        $from = !empty($filters['date_from']) ? $filters['date_from']
            : CarbonImmutable::parse($today)->subDays(30)->toDateString();
        $to = !empty($filters['date_to']) ? $filters['date_to'] : $today;
        if ($from > $to || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > self::MAX_DAYS)
            throw ValidationException::withMessages(['date_from' => ['Preview maksimal 31 hari per permintaan untuk mencegah scan histori berat.']]);
        return [$from, $to, $type === 'cash-flow' ? 'JOURNAL' : 'BUSINESS'];
    }

    private function base(array $scope, string $marking, string $column, string $from, string $to): Builder
    {
        $q = DB::table('finance_journal_entries as e')
            ->join('finance_journal_entry_lines as l', 'l.journal_entry_id', '=', 'e.id')
            ->where('e.status', 'POSTED')->whereNull('e.reversal_of_journal_id')
            ->whereNull('e.reversal_journal_id')->where('e.marking', $marking)
            ->whereBetween($column, [$from, $to]);
        FinanceGeneralPostingReadGate::applyActive($q, 'e');
        $this->applyReportScope($q, $scope);
        return $q;
    }

    private function applyReportScope(Builder $q, array $scope): void
    {
        $q->where(function ($outer) use ($scope): void {
            foreach ($scope['companies'] as $company) {
                $ids = $scope['allowed'][$company];
                $outer->orWhere(function ($group) use ($company, $ids, $scope): void {
                    $group->where('e.company_code', $company)->where(function ($outlet) use ($ids, $scope): void {
                        if ($ids) $outlet->whereIn('e.outlet_id', $ids);
                        if ($scope['corporate'] && $scope['mode'] !== 'OUTLET') {
                            if ($ids) $outlet->orWhereNull('e.outlet_id');
                            else $outlet->whereNull('e.outlet_id');
                        }
                    });
                });
            }
        });
    }

    /** Immutable same-PT, SHA-pinned LEFT crosswalk, preserves unmapped exposure. */
    private function canonical(Builder $q): Builder
    {
        return $q->leftJoin(I06CanonicalGlBridgeService::MAP.' as m', function ($j): void {
            $j->on('m.legacy_coa_id', '=', 'l.account_id')->on('m.company_code', '=', 'e.company_code');
        })->leftJoin(I03CanonicalCoaService::MASTER.' as c', function ($j): void {
            $j->on('c.id', '=', 'm.canonical_coa_id')->on('c.company_code', '=', 'e.company_code')
                ->where('c.workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256);
        });
    }

    private function aggregate(Builder $q, bool $legacyRules = false): array
    {
        $this->canonical($q);
        if ($legacyRules) $q->leftJoin('finance_financial_statement_rules as r', 'r.account_id', '=', 'l.account_id');
        $columns = ['e.company_code','l.account_id as legacy_account_id', 'c.id as canonical_account_id',
            'c.code','c.name','c.account_type','c.is_header','c.is_postable',
            'c.is_active as canonical_active','m.status as crosswalk_status','m.is_active as crosswalk_active'];
        if ($legacyRules) $columns[] = 'r.cash_flow_section';
        $group = ['e.company_code','l.account_id','c.id','c.code','c.name','c.account_type',
            'c.is_header','c.is_postable','c.is_active','m.status','m.is_active'];
        if ($legacyRules) $group[] = 'r.cash_flow_section';
        return $q->select($columns)
            ->selectRaw('SUM(l.debit) as debit, SUM(l.credit) as credit, COUNT(l.id) as line_count')
            ->groupBy(...$group)->orderBy('e.company_code')->orderBy('c.code')
            ->limit(1500)->get()->all();
    }

    /** Exact-cent ledger algebra is shared by all three report types. */
    public static function cents(mixed $amount): int
    {
        $s = trim((string) $amount);
        if (!preg_match('/^-?(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?$/D', $s))
            throw ValidationException::withMessages(['amount' => ['Nominal jurnal bukan angka desimal sen yang valid.']]);
        $negative = str_starts_with($s, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($s, '-'), 2), 2, '');
        $value = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        return $negative ? -$value : $value;
    }

    public static function money(int $cents): string
    {
        return ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'
            .str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function section(?string $code, ?string $type, string $report): string
    {
        if (!$code || !$type) return 'UNMAPPED';
        if ($report === 'balance-sheet') {
            return match ($type) {
                'ASSET','LIABILITY','EQUITY' => $type,
                'REVENUE','COGS','EXPENSE','OTHER_INCOME','OTHER_EXPENSE' => 'CURRENT_EARNINGS',
                default => 'UNMAPPED',
            };
        }
        return match ($type) {
            'REVENUE' => 'REVENUE', 'COGS' => 'COGS',
            'EXPENSE' => 'EXPENSE', 'OTHER_INCOME' => 'OTHER_INCOME',
            'OTHER_EXPENSE' => 'OTHER_EXPENSE',
            default => 'UNMAPPED',
        };
    }

    /** Pure: never combines APB; retains per-PT/account source provenance. */
    public static function compose(array $rows, array $companies, string $report): array
    {
        $sections = []; $summary = []; $warnings = [];
        foreach ($companies as $pt) {
            $summary[$pt] = ['debit_cents' => 0, 'credit_cents' => 0, 'unmapped_lines' => 0,
                'unapproved_lines' => 0, 'line_count' => 0];
        }
        if (count($companies) > 1 && $companies !== ['BKJB','MDMF'])
            throw ValidationException::withMessages(['scope' => ['Agregat I13 hanya boleh BKJB + MDMF.']]);
        foreach ($rows as $raw) {
            $r = (object) $raw; $pt = (string) $r->company_code;
            if (!array_key_exists($pt, $summary))
                throw ValidationException::withMessages(['scope' => ['Ditemukan baris jurnal lintas PT.']]);
            $d = self::cents($r->debit); $c = self::cents($r->credit);
            $valid = $r->canonical_account_id !== null && (bool) $r->canonical_active
                && (bool) $r->is_postable && !(bool) $r->is_header
                && $r->crosswalk_status === 'APPROVED' && (bool) $r->crosswalk_active;
            $class = self::section($r->code, $r->account_type, $report);
            if ($class === 'UNMAPPED') {
                $summary[$pt]['unmapped_lines'] += (int) $r->line_count;
                $warnings[] = 'COA_SECTION_UNMAPPED:'.$pt;
            }
            if (!$valid) {
                $summary[$pt]['unapproved_lines'] += (int) $r->line_count;
                $warnings[] = 'I06_CANONICAL_CROSSWALK_NOT_APPROVED_OR_LEAF:'.$pt;
            }
            $section = $report === 'cash-flow'
                ? (in_array((string) ($r->cash_flow_section ?? ''), ['OPERATING','INVESTING','FINANCING'], true)
                    ? (string) $r->cash_flow_section : 'UNMAPPED')
                : $class;
            if ($report === 'cash-flow' && $section === 'UNMAPPED')
                $warnings[] = 'CASH_FLOW_LEGACY_RULE_UNMAPPED_OR_PENDING_FINANCE';
            $balance = in_array($section, ['ASSET','EXPENSE','COGS','OTHER_EXPENSE'], true)
                ? $d - $c : $c - $d;
            if ($section === 'CURRENT_EARNINGS') {
                $balance = in_array((string) $r->account_type, ['REVENUE','OTHER_INCOME'], true)
                    ? $c - $d : $d - $c;
                // In the virtual equity section, expenses reduce current earnings.
                if (!in_array((string) $r->account_type, ['REVENUE','OTHER_INCOME'], true)) $balance *= -1;
            }
            if ($report === 'cash-flow') $balance = $c - $d;
            $sections[$section] ??= [];
            $sections[$section][] = ['company_code' => $pt, 'legacy_account_id' => (string) $r->legacy_account_id,
                'canonical_account_id' => $r->canonical_account_id, 'code' => $r->code,
                'name' => $r->name, 'account_type' => $r->account_type,
                'mapping_status' => $valid ? 'APPROVED' : 'REVIEW_REQUIRED',
                'debit' => self::money($d), 'credit' => self::money($c),
                'amount' => self::money($balance), 'line_count' => (int) $r->line_count];
            $summary[$pt]['debit_cents'] += $d;
            $summary[$pt]['credit_cents'] += $c;
            $summary[$pt]['line_count'] += (int) $r->line_count;
        }
        $totals = [];
        foreach ($summary as $pt => $value) {
            $totals[$pt] = ['debit' => self::money($value['debit_cents']),
                'credit' => self::money($value['credit_cents']), 'line_count' => $value['line_count'],
                'unmapped_lines' => $value['unmapped_lines'], 'unapproved_lines' => $value['unapproved_lines']];
        }
        return ['sections' => $sections, 'company_totals' => $totals,
            'warnings' => array_values(array_unique($warnings)),
            'complete_mapping' => !array_filter($summary, fn ($x) => $x['unmapped_lines'] || $x['unapproved_lines'])];
    }

    private function cashFlowRows(array $scope, string $marking, string $from, string $to): array
    {
        // Only actual CASH/BANK movement on the journal side; no sales-based
        // accrual is treated as received cash. Cash transfers with net zero
        // cannot create an operating/investing/financing inflow.
        $cash = $this->canonical($this->base($scope, $marking, 'e.journal_date', $from, $to))
            ->where(function ($q): void {
                $q->where('c.code', 'like', '101%')->orWhere('c.code', 'like', '102%');
            })->where('c.is_postable', true)->where('c.is_header', false)
            ->select('e.id')->selectRaw('SUM(l.debit-l.credit) as cash_net')
            ->groupBy('e.id')->havingRaw('SUM(l.debit-l.credit) <> 0');

        $q = $this->base($scope, $marking, 'e.journal_date', $from, $to)
            ->whereIn('e.id', $cash)
            ->whereNotExists(function ($sub): void {
                $sub->selectRaw('1')->from(I06CanonicalGlBridgeService::MAP.' as bm')
                    ->join(I03CanonicalCoaService::MASTER.' as cm', 'cm.id', '=', 'bm.canonical_coa_id')
                    ->whereColumn('bm.legacy_coa_id', 'l.account_id')
                    ->whereColumn('bm.company_code', 'e.company_code')
                    ->where('cm.workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256)
                    ->whereColumn('cm.company_code', 'e.company_code')
                    ->where(fn ($x) => $x->where('cm.code', 'like', '101%')->orWhere('cm.code', 'like', '102%'));
            });
        return $this->aggregate($q, true);
    }

    private function actualCashMovement(array $scope, string $marking, string $from, string $to): array
    {
        $q = $this->canonical($this->base($scope, $marking, 'e.journal_date', $from, $to));
        $q->where(fn ($x) => $x->where('c.code', 'like', '101%')->orWhere('c.code', 'like', '102%'))
            ->where('c.is_postable', true)->where('c.is_header', false);
        $rows = $q->select('e.company_code')->selectRaw('SUM(l.debit-l.credit) as cash_movement')
            ->groupBy('e.company_code')->get();
        return $rows->mapWithKeys(fn ($r) => [(string) $r->company_code => self::cents($r->cash_movement)])->all();
    }

    public function preview(Request $request, string $report, array $filters): array
    {
        if (!in_array($report, self::TYPES, true)) abort(404, 'Laporan tidak dikenal.');
        $this->ready();
        $marking = $filters['marking'] ?? 'UNMARKING';
        $scope = $this->scope($request, $filters);
        [$from, $to, $basis] = $this->window($filters, $report);
        $problems = ['I06_CANONICAL_GL_CUTOVER_NOT_ARMED',
            'LIVE_FK_BALANCE_BACKUP_RESTORE_AND_FINANCE_SIGNOFF_PENDING',
            'DETACHED_LEGACY_GL_EXCLUDED_BY_ACTIVE_GENERAL_POSTING_GATE'];
        $historical = null;
        if ($report === 'balance-sheet') {
            // No materialized opening balances exist in the attached source.
            // Full unbounded GL replays are not permitted on a ~40GB POS DB.
            $probe = DB::table('finance_journal_entries as e')->where('e.status', 'POSTED')
                ->where('e.marking', $marking)->where('e.business_date', '<', $from)
                ->whereNull('e.reversal_of_journal_id')->whereNull('e.reversal_journal_id');
            $this->applyReportScope($probe, $scope);
            $historical = $probe->limit(1)->exists();
            if ($historical) $problems[] = 'BALANCE_SHEET_OPENING_BALANCES_REQUIRED_PERIOD_MOVEMENT_ONLY';
        }
        $actualCash = [];
        if ($report === 'cash-flow') {
            $rows = $this->cashFlowRows($scope, $marking, $from, $to);
            $actualCash = $this->actualCashMovement($scope, $marking, $from, $to);
            $problems[] = 'CASH_FLOW_OPENING_ENDING_BALANCE_SNAPSHOT_NOT_VERIFIED';
            $problems[] = 'CASH_FLOW_LEGACY_COUNTERPART_CLASSIFICATION_REQUIRES_FINANCE_SIGNOFF';
            $problems[] = 'CASH_BANK_ACCOUNT_I06_APPROVAL_AND_NET_MOVEMENT_RECONCILIATION_PENDING';
        } else {
            $query = $this->base($scope, $marking,
                $basis === 'BUSINESS' ? 'e.business_date' : 'e.journal_date', $from, $to);
            // P&L must not flag balance-sheet assets/liabilities as unknown
            // revenue/expense; still retain legacy unknown type exposure.
            if ($report === 'profit-loss') $query->whereNotIn('l.account_type', ['ASSET','LIABILITY','EQUITY']);
            $rows = $this->aggregate($query);
        }
        if (count($rows) >= 1500) $problems[] = 'MAXIMUM_1500_GROUPS_REACHED_RESULT_MAY_BE_TRUNCATED';
        $composed = self::compose($rows, $scope['companies'], $report);
        $problems = array_values(array_unique(array_merge($problems, $composed['warnings'])));
        $cashReconciliation = null;
        if ($report === 'cash-flow') {
            $cashReconciliation = [];
            foreach ($scope['companies'] as $pt) {
                $t = $composed['company_totals'][$pt];
                $counterpart = self::cents($t['credit']) - self::cents($t['debit']);
                $cashNet = $actualCash[$pt] ?? 0;
                $cashReconciliation[$pt] = ['cash_net' => self::money($cashNet),
                    'counterpart_net' => self::money($counterpart), 'matched' => $cashNet === $counterpart];
                if ($cashNet !== $counterpart) $problems[] = 'CASH_COUNTERPART_NET_MISMATCH:'.$pt;
            }
        }
        if ($scope['mode'] === 'COMBINED') $problems[] = 'BKJB_MDMF_AGGREGATE_BEFORE_INTERCOMPANY_ELIMINATION';
        if ($scope['mode'] === 'PT') $problems[] = 'HISTORICAL_OUTLET_OWNERSHIP_AND_CORPORATE_COVERAGE_TO_VERIFY';
        if ($scope['companies'] === ['APB']) $problems[] = 'APB_SEPARATE_CORPORATE_LEDGER_NO_MIRROR';
        return ['contract' => self::CONTRACT, 'report' => $report,
            'scope' => ['mode' => $scope['mode'], 'companies' => $scope['companies'],
                'outlet_id' => $scope['outlet'], 'combined_apb_excluded' => true],
            'filters' => ['date_from' => $from, 'date_to' => $to,
                'as_of' => $report === 'balance-sheet' ? $to : null,
                'date_basis' => $basis, 'marking' => $marking],
            'data_kind' => $report === 'balance-sheet' && $historical
                ? 'INCOMPLETE_PERIOD_MOVEMENT_NOT_AS_OF_BALANCE'
                : ($report === 'cash-flow' ? 'CASH_MOVEMENT_COUNTERPART_PREVIEW' : 'PRELIMINARY_SOURCE_BACKED_GL'),
            'is_final_statement' => false, 'has_verified_opening_balance' => $report === 'balance-sheet' && !$historical,
            'elimination_status' => 'NOT_PERFORMED', 'segments' => $composed['sections'],
            'company_totals' => $composed['company_totals'],
            'cash_reconciliation' => $cashReconciliation,
            'complete_mapping' => $composed['complete_mapping'],
            'blockers' => $problems, 'posting_armed' => false,
            'production_readiness' => self::GATE, 'db_writes' => 0, 'gl_writes' => 0];
    }
}
