<?php

namespace App\Services\ErpCoaFinanceV1;

use App\Support\Finance\FinanceGeneralPostingReadGate;
use App\Support\OutletScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** I14: corporate-only, EXPLAIN-only diagnostic; no queries for GL amounts. */
final class I14PerformanceAccessAuditService
{
    public const CONTRACT = 'ERP-COA-FINANCE-V1-I14';
    public const GATE = 'BLOCKED_PENDING_FINANCE_AND_LIVE_DB_SIGNOFF';
    private const REPORTS = ['profit-loss', 'balance-sheet', 'cash-flow'];
    private const COMPANIES = ['BKJB', 'MDMF', 'APB'];
    private const WINDOWS = [1, 3, 12];

    public function __construct(
        private readonly I05OutletPaymentMappingService $outlets,
        private readonly I13ReportScopeMarkingPreviewService $i13
    ) {}

    private function guard(Request $request, string $report): void
    {
        if (!in_array($report, self::REPORTS, true)) abort(404, 'Jenis laporan tidak dikenal.');
        // Report view permission is also applied by the route for each report.
        if (!(bool) $request->attributes->get('outlet_scope_can_adjust', false)
            || OutletScope::isLocked($request)) abort(403, 'Audit performa hanya tersedia untuk corporate Finance unlocked.');
        if (DB::connection()->getDriverName() !== 'mysql')
            throw ValidationException::withMessages(['database' => ['EXPLAIN I14 hanya diverifikasi untuk MySQL staging.']]);
        foreach ([I03CanonicalCoaService::MASTER, I06CanonicalGlBridgeService::MAP,
            'finance_journal_entries', 'finance_journal_entry_lines',
            'finance_general_postings', 'finance_general_posting_journals',
            'finance_outlet_company_mappings', 'outlets'] as $table) {
            if (!Schema::hasTable($table))
                throw ValidationException::withMessages(['setup' => ["Tabel {$table} belum tersedia; I14 ditahan."]]);
        }
        FinanceGeneralPostingReadGate::assertAvailable();
    }

    public function catalog(Request $request, string $report): array
    {
        $this->guard($request, $report);
        $i13 = $this->i13->catalog($request);
        return [
            'contract' => self::CONTRACT, 'report' => $report,
            'today' => CarbonImmutable::now('Asia/Makassar')->toDateString(),
            'business_timezone' => 'Asia/Makassar', 'companies' => self::COMPANIES,
            'outlets' => $i13['outlets'], 'corporate_scope' => true,
            'combined_scope' => 'BKJB_MDMF_ONLY', 'apb_independent' => true,
            'marking' => 'UNMARKING', 'windows_months' => self::WINDOWS,
            'runtime_cache_armed' => false, 'data_writes' => 0,
            'production_readiness' => self::GATE,
        ];
    }

    private function scope(Request $request, array $filters): array
    {
        $mode = $filters['scope'];
        $company = $filters['company_code'] ?? null;
        $outlet = $filters['outlet_id'] ?? null;
        if ($mode === 'COMBINED') {
            if ($company !== null || $outlet !== null) abort(422, 'Agregat hanya BKJB+MDMF tanpa filter lain.');
            $companies = ['BKJB', 'MDMF'];
        } else {
            if (!in_array($company, self::COMPANIES, true)) abort(422, 'PT tidak valid.');
            if ($mode === 'OUTLET' && (!$outlet || $company === 'APB'))
                abort(422, 'Outlet harus BKJB/MDMF terotorisasi; APB hanya PT-wide.');
            if ($mode === 'PT' && $outlet !== null) abort(422, 'Cakupan PT tidak menerima outlet.');
            $companies = [$company];
        }
        $allowed = [];
        foreach ($companies as $pt) {
            $this->outlets->assertReady($pt);
            $allowed[$pt] = $pt === 'APB' ? [] : $this->outlets->allowedOutlets($request, $pt);
        }
        if ($mode === 'OUTLET') {
            $this->outlets->requireOutlet($company, $outlet, $allowed[$company]);
            $allowed[$company] = [$outlet];
        }
        return ['mode' => $mode, 'companies' => $companies, 'outlet' => $outlet,
            'allowed' => $allowed];
    }

    private function query(array $scope, string $marking, string $dateColumn, string $from, string $to): Builder
    {
        $q = DB::table('finance_journal_entries as e')
            ->join('finance_journal_entry_lines as l', 'l.journal_entry_id', '=', 'e.id')
            ->leftJoin(I06CanonicalGlBridgeService::MAP.' as m', function ($join): void {
                $join->on('m.legacy_coa_id', '=', 'l.account_id')
                    ->on('m.company_code', '=', 'e.company_code');
            })->leftJoin(I03CanonicalCoaService::MASTER.' as c', function ($join): void {
                $join->on('c.id', '=', 'm.canonical_coa_id')
                    ->on('c.company_code', '=', 'e.company_code')
                    ->where('c.workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256);
            })
            ->where('e.status', 'POSTED')->whereNull('e.reversal_of_journal_id')
            ->whereNull('e.reversal_journal_id')->where('e.marking', $marking)
            ->whereBetween($dateColumn, [$from, $to]);
        FinanceGeneralPostingReadGate::applyActive($q, 'e');
        $q->where(function (Builder $outer) use ($scope): void {
            foreach ($scope['companies'] as $pt) {
                $ids = $scope['allowed'][$pt];
                $outer->orWhere(function (Builder $part) use ($pt, $ids, $scope): void {
                    $part->where('e.company_code', $pt)->where(function (Builder $which) use ($ids, $scope): void {
                        if ($ids) $which->whereIn('e.outlet_id', $ids);
                        if ($scope['mode'] !== 'OUTLET') {
                            if ($ids) $which->orWhereNull('e.outlet_id');
                            else $which->whereNull('e.outlet_id');
                        }
                    });
                });
            }
        });
        return $q->select('e.company_code', 'l.account_id', 'c.code')
            ->selectRaw('SUM(l.debit) AS debit, SUM(l.credit) AS credit, COUNT(l.id) AS line_count')
            ->groupBy('e.company_code', 'l.account_id', 'c.code');
    }

    private function indexMetadata(): array
    {
        // information_schema is metadata-only. Never run ALTER/CREATE INDEX automatically.
        $tables = ['finance_journal_entries', 'finance_journal_entry_lines',
            'finance_general_posting_journals', I06CanonicalGlBridgeService::MAP,
            I03CanonicalCoaService::MASTER];
        $rows = DB::table('information_schema.STATISTICS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')->whereIn('TABLE_NAME', $tables)
            ->orderBy('TABLE_NAME')->orderBy('INDEX_NAME')->orderBy('SEQ_IN_INDEX')
            ->get(['TABLE_NAME', 'INDEX_NAME', 'SEQ_IN_INDEX', 'COLUMN_NAME']);
        $result = [];
        foreach ($rows as $r) $result[$r->TABLE_NAME][$r->INDEX_NAME][] = $r->COLUMN_NAME;
        return $result;
    }

    private function indexAdvisories(array $index, string $date): array
    {
        $recommendations = [
            ['table' => 'finance_journal_entries', 'prefix' => ['company_code', $date, 'marking']],
            ['table' => 'finance_journal_entries', 'prefix' => ['outlet_id', $date, 'marking']],
            ['table' => 'finance_journal_entry_lines', 'prefix' => ['journal_entry_id']],
            ['table' => 'finance_general_posting_journals', 'prefix' => ['journal_entry_id']],
            ['table' => I06CanonicalGlBridgeService::MAP, 'prefix' => ['company_code', 'legacy_coa_id']],
        ];
        return array_map(static function (array $rule) use ($index): array {
            $found = false;
            foreach (($index[$rule['table']] ?? []) as $columns) {
                if (array_slice($columns, 0, count($rule['prefix'])) === $rule['prefix']) {
                    $found = true; break;
                }
            }
            return $rule + ['status' => $found ? 'COVERED_BY_LEFT_PREFIX' : 'REVIEW_INDEX_ON_STAGING'];
        }, $recommendations);
    }

    public function audit(Request $request, string $report, array $filters): array
    {
        $this->guard($request, $report);
        $scope = $this->scope($request, $filters);
        $marking = $filters['marking'] ?? 'UNMARKING';
        $date = $report === 'cash-flow' ? 'journal_date' : 'business_date';
        $end = CarbonImmutable::parse($filters['as_of'] ?? CarbonImmutable::now('Asia/Makassar')->toDateString(), 'Asia/Makassar');
        if ($end->toDateString() > CarbonImmutable::now('Asia/Makassar')->toDateString())
            throw ValidationException::withMessages(['as_of' => ['Tanggal akhir tidak boleh melewati business date Asia/Makassar hari ini.']]);
        $plans = [];
        foreach (self::WINDOWS as $months) {
            $from = $end->subMonthsNoOverflow($months)->addDay()->toDateString();
            $query = $this->query($scope, $marking, 'e.'.$date, $from, $end->toDateString());
            $explain = DB::select('EXPLAIN '.$query->toSql(), $query->getBindings());
            $tables = []; $warnings = [];
            foreach ($explain as $step) {
                $tables[] = ['table' => (string) ($step->table ?? '?'),
                    'access_type' => (string) ($step->type ?? ''),
                    'index_used' => $step->key ?? null,
                    'estimated_rows' => is_numeric($step->rows ?? null) ? (int) $step->rows : null,
                    'extra' => (string) ($step->Extra ?? '')];
                if (in_array((string) ($step->type ?? ''), ['ALL', 'index'], true))
                    $warnings[] = 'EXPLAIN_FULL_SCAN_REVIEW';
                if (is_numeric($step->rows ?? null) && (int) $step->rows > 200000)
                    $warnings[] = 'ESTIMATED_ROWS_OVER_200K_REVIEW';
            }
            $plans[] = ['months' => $months, 'date_from' => $from,
                'date_to' => $end->toDateString(), 'date_basis' => strtoupper(str_replace('_date', '', $date)),
                'steps' => $tables, 'warnings' => array_values(array_unique($warnings)),
                'actual_latency_ms' => null, 'rows_examined_actual' => null,
                'execution_performed' => false];
        }
        $indexes = $this->indexMetadata();
        $scopePublic = ['mode' => $scope['mode'], 'companies' => $scope['companies'],
            'outlet_id' => $scope['outlet']];
        // SOURCE VERSION AND INVALIDATION ARE NOT PROVEN: never use this key to cache money.
        $cacheFingerprint = hash('sha256', json_encode([$report, $scopePublic, $marking,
            $date, $end->toDateString(), self::WINDOWS, I03CanonicalCoaService::WORKBOOK_SHA256,
            'SOURCE_VERSION_UNVERIFIED'], JSON_THROW_ON_ERROR));
        return ['contract' => self::CONTRACT, 'report' => $report,
            'scope' => $scopePublic, 'marking' => $marking,
            'windows' => $plans, 'index_advisories' => $this->indexAdvisories($indexes, $date),
            'index_metadata' => $indexes, 'cache' => [
                'fingerprint_for_design_only' => $cacheFingerprint,
                'key_includes' => ['report', 'scope', 'company', 'outlet', 'marking',
                    'date_basis', 'date_end', 'window', 'workbook_sha256', 'source_version'],
                'source_version' => 'UNVERIFIED', 'posting_invalidation_hook' => 'NOT_INSTALLED',
                'armed' => false, 'result_cached' => false],
            'access' => ['sanctum' => true, 'report_view_permission_on_route' => true,
                'corporate_unlocked_required' => true, 'apb_separate' => true,
                'negative_http_tests' => 'PENDING_STAGING'],
            'data_mutations' => 0, 'index_ddl_executed' => false,
            'sql_executed' => 'EXPLAIN_ONLY', 'actual_load_test' => 'PENDING_40GB_STAGING',
            'production_readiness' => self::GATE];
    }
}
