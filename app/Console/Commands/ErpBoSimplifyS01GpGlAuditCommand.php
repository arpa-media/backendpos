<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\UserManagementService;
use App\Services\Finance\FinanceF15ALocalGpWriterService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * S01: bounded, read-only diagnosis. No transactions, locks, writes or POST API.
 * This is deliberately an Artisan-only command: no new HTTP/menu permissions.
 */
final class ErpBoSimplifyS01GpGlAuditCommand extends Command
{
    protected $signature = 'erp-bo:s01-gp-gl-audit
        {--company=ALL : ALL|BKJB|MDMF|APB}
        {--posting= : Exact General Posting ULID; recommended for a specific issue}
        {--user= : Optional exact NISJ or user ULID for read-only Matrix/Spatie inspection}
        {--status=ALL : ALL|DRAFT|POSTED}
        {--limit=5 : Max sample per status, 1-10}
        {--json : Print JSON output}';

    protected $description = 'S01 read-only General Posting to current PT ledger diagnosis';

    private const COMPANIES = ['BKJB', 'MDMF', 'APB'];
    private const REQUIRED = [
        'finance_general_postings', 'finance_v11_company_coas',
        'finance_pt_general_posting_links', 'finance_pt_journal_entries',
        'finance_pt_journal_lines', 'finance_v1_i06_period_controls',
        'finance_general_posting_journals', 'permissions',
    ];

    public function handle(): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        $status = strtoupper(trim((string) $this->option('status')));
        $posting = strtoupper(trim((string) $this->option('posting')));
        $userKey = trim((string) $this->option('user'));
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if (($company !== 'ALL' && !in_array($company, self::COMPANIES, true))
            || !in_array($status, ['ALL', 'DRAFT', 'POSTED'], true)
            || $limit === false || $limit < 1 || $limit > 10
            || ($posting !== '' && !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $posting))
            || ($userKey !== '' && !preg_match('/^[A-Za-z0-9_-]{5,40}$/D', $userKey))) {
            $this->emit([
                'contract' => 'ERP-BO-SIMPLIFY-S01', 'mode' => 'READ_ONLY',
                'status' => 'INVALID_OPTIONS',
                'usage' => '--company=ALL|BKJB|MDMF|APB --posting=ULID --user=NISJ --status=ALL|DRAFT|POSTED --limit=1..10 --json',
                'database_writes' => 0, 'gl_posted' => false,
            ]);
            return self::FAILURE;
        }

        $result = [
            'contract' => 'ERP-BO-SIMPLIFY-S01',
            'mode' => 'READ_ONLY_GP_GL_DIAGNOSIS',
            'status' => 'AUDIT_STARTED',
            'company_filter' => $company,
            'posting_filter' => $posting !== '' ? $posting : null,
            'status_filter' => $status,
            'sample_limit_per_status' => $limit,
            'runtime_http_verified' => false,
            'production_writer_armed_by_this_audit' => false,
            'legacy_coa_used' => false,
            'database_writes' => 0,
            'gp_drafts_created' => 0,
            'gl_posted' => false,
        ];

        try {
            $tables = [];
            foreach (self::REQUIRED as $table) $tables[$table] = Schema::hasTable($table);
            $result['tables'] = $tables;
            $result['missing_tables'] = array_keys(array_filter($tables, static fn (bool $present): bool => !$present));
            $result['route_contracts'] = $this->routeContracts();
            $result['permission_catalog'] = $tables['permissions']
                ? DB::table('permissions')->whereIn('name', [
                    'finance.general_posting.view',
                    'finance.general_posting.create',
                    'finance.general_posting.update',
                    'finance.general_posting.post',
                    'finance.general_posting.reopen',
                ])->orderBy('name')->pluck('name')->all()
                : [];

            $result['writer_lane'] = $this->writerLane();
            $result['actor_permissions'] = $this->actorPermissions($userKey);
            $result['reader_contract'] = [
                'source' => 'finance_pt_journal_entries + finance_pt_journal_lines + finance_v11_company_coas',
                'visible_header_status' => 'POSTED',
                'tkj_company_scope' => ['BKJB', 'MDMF'],
                'apb_is_housemade_separate' => true,
                'reader_file_present' => is_file(app_path('Services/Finance/FinanceF05V11LedgerReadService.php')),
            ];

            $important = [
                'finance_general_postings', 'finance_pt_general_posting_links',
                'finance_pt_journal_entries', 'finance_pt_journal_lines',
                'finance_v11_company_coas', 'finance_v1_i06_period_controls',
            ];
            $missingImportant = array_values(array_filter($important, static fn (string $table): bool => !$tables[$table]));
            if ($missingImportant !== []) {
                $result['status'] = 'SCHEMA_BLOCKED';
                $result['blocking_codes'] = ['REQUIRED_PT_LEDGER_TABLES_MISSING'];
                $result['next_step'] = 'Periksa migration yang belum terpasang. Audit tidak membuat atau memperbaiki tabel.';
                $this->emit($result);
                return self::SUCCESS;
            }

            $companies = $company === 'ALL' ? self::COMPANIES : [$company];
            $master = [];
            foreach ($companies as $code) {
                $master[$code] = [
                    'accounts' => DB::table('finance_v11_company_coas')->where('company_code', $code)->count(),
                    'active_postable' => DB::table('finance_v11_company_coas')
                        ->where('company_code', $code)->where('is_active', true)
                        ->where('is_header', false)->where('is_postable', true)->count(),
                ];
            }
            $result['company_coa'] = $master;

            $scope = DB::table('finance_general_postings');
            if ($company !== 'ALL') $scope->where('company_code', $company);
            $counts = (clone $scope)->whereIn('status', ['DRAFT', 'POSTED'])
                ->select(['company_code', 'status'])->selectRaw('COUNT(*) as total')
                ->groupBy('company_code', 'status')->orderBy('company_code')->get();
            $result['gp_counts'] = $counts->map(static fn ($r) => [
                'company' => (string) $r->company_code, 'status' => (string) $r->status,
                'total' => (int) $r->total,
            ])->all();

            if ($posting !== '') {
                $rows = (clone $scope)->where('id', $posting)->limit(1)->get();
            } elseif ($status !== 'ALL') {
                $rows = (clone $scope)->where('status', $status)
                    ->orderByDesc('created_at')->limit($limit)->get();
            } else {
                $rows = (clone $scope)->where('status', 'DRAFT')
                    ->orderByDesc('created_at')->limit($limit)->get()
                    ->concat((clone $scope)->where('status', 'POSTED')
                        ->orderByDesc('posted_at')->limit($limit)->get());
            }
            $result['postings'] = [];
            foreach ($rows as $row) $result['postings'][] = $this->inspectPosting($row, $tables, $result['writer_lane']);
            $result['status'] = $posting !== '' && count($result['postings']) === 0
                ? 'POSTING_NOT_FOUND_IN_SCOPE' : ($result['postings'] === [] ? 'NO_MATCHING_POSTINGS' : 'AUDIT_COMPLETE_REVIEW_RESULTS');
            $allCodes = [];
            foreach ($result['postings'] as $item) {
                foreach ($item['blocking_codes'] as $code) $allCodes[] = $code;
            }
            $result['blocking_codes'] = array_values(array_unique($allCodes));
            $result['interpretation'] = [
                'S01 does not authorize POST, UNPOST, production cutover or permission grants.',
                'CLI cannot prove the logged-in user effective HTTP Access Matrix; validate POST and GL endpoints with the actual actor during S02 UAT.',
                'Pilot F15A is local-only; period OPEN alone does not activate it.',
                'A PT journal may exist while the UI filters it out by company/outlet/date/marking; use read-model checks before changing the writer.',
            ];
            $this->emit($result);
            return self::SUCCESS;
        } catch (Throwable $e) {
            $result['status'] = 'SAFE_STOP_RUNTIME_ERROR';
            $result['error_class'] = get_class($e);
            $result['blocking_codes'] = ['RUNTIME_EXCEPTION_REVIEW_BACKEND_LOG'];
            $result['next_step'] = 'Periksa log Laravel untuk detail error; tidak ada mutasi dari command audit S01.';
            $this->emit($result);
            return self::FAILURE;
        }
    }

    private function writerLane(): array
    {
        if (!class_exists(FinanceF15ALocalGpWriterService::class)) {
            return ['enabled' => false, 'reason_code' => 'F15A_SERVICE_NOT_INSTALLED'];
        }
        try {
            $lane = app(FinanceF15ALocalGpWriterService::class)->laneStatus();
            return [
                'enabled' => (bool) ($lane['enabled'] ?? false),
                'environment_is_local' => (bool) ($lane['environment_is_local'] ?? false),
                'database_is_local_pos_jaya' => (bool) ($lane['database_is_local_pos_jaya'] ?? false),
                'mysql_loopback' => (bool) ($lane['mysql_loopback'] ?? false),
                'opt_in_configured' => (bool) ($lane['opt_in_configured'] ?? false),
                'petty_cash_domain_enabled' => (bool) ($lane['petty_cash_domain_enabled'] ?? false),
                'sales_settlement_domain_enabled' => (bool) ($lane['sales_settlement_domain_enabled'] ?? false),
                'payroll_purchasing_domain_enabled' => (bool) ($lane['payroll_purchasing_domain_enabled'] ?? false),
                'stock_hpp_domain_enabled' => (bool) ($lane['stock_hpp_domain_enabled'] ?? false),
                'i20_dummy_enabled' => (bool) ($lane['i20_dummy_enabled'] ?? false),
                'production_writer_switched' => false,
            ];
        } catch (Throwable $e) {
            return ['enabled' => false, 'reason_code' => 'F15A_LANE_STATUS_EXCEPTION', 'error_class' => get_class($e)];
        }
    }

    private function actorPermissions(string $userKey): array
    {
        if ($userKey === '') return [
            'status' => 'USER_NOT_SELECTED',
            'note' => 'Tambahkan --user=NISJ untuk membaca hak Matrix/Spatie; HTTP token aktual tetap harus diuji.',
        ];
        $user = User::query()->where('nisj', $userKey)
            ->orWhere('id', $userKey)->first();
        if (!$user) return ['status' => 'USER_NOT_FOUND'];
        try {
            // buildSessionAccess(..., readOnly: true) must never create an
            // assignment. Avoid currentSessionSnapshot side effects entirely.
            $access = app(UserManagementService::class)->buildSessionAccess($user, null, true);
            $spatie = $user->getAllPermissions()->pluck('name')
                ->map(static fn ($name): string => (string) $name)->all();
            $permissions = [
                'finance.general_posting.view', 'finance.general_posting.create',
                'finance.general_posting.update', 'finance.general_posting.post',
                'finance.general_posting.reopen',
            ];
            $spatieEffective = [];
            foreach ($permissions as $name) $spatieEffective[$name] = in_array($name, $spatie, true);
            $menu = collect($access['menus'] ?? [])->first(
                static fn (array $row): bool => ($row['path'] ?? '') === '/finance/general-posting'
            );
            $matrix = $menu ? [
                'can_view' => (bool) ($menu['can_view'] ?? false),
                'can_create' => (bool) ($menu['can_create'] ?? false),
                'can_edit' => (bool) ($menu['can_edit'] ?? false),
                'permission_view' => (string) ($menu['permission_view'] ?? ''),
                'permission_update' => (string) ($menu['permission_update'] ?? ''),
            ] : null;
            $matrixView = $matrix !== null && $matrix['can_view']
                && $matrix['permission_view'] === 'finance.general_posting.view';
            $matrixUpdate = $matrix !== null && $matrix['can_edit']
                && $matrix['permission_update'] === 'finance.general_posting.update';
            return [
                'status' => 'READ_ONLY_MATRIX_SPATIE_INSPECTED',
                'user_id' => (string) $user->id,
                'nisj' => (string) ($user->nisj ?? ''),
                'access_role' => (string) ($access['role']['code'] ?? ''),
                'access_level' => (string) ($access['level']['code'] ?? ''),
                'spatie_permissions' => $spatieEffective,
                'matrix_menu' => $matrix,
                'gp_view_potentially_allowed' => $matrixView || $spatieEffective['finance.general_posting.view'],
                'gp_post_potentially_allowed' => $matrixUpdate
                    || $spatieEffective['finance.general_posting.update']
                    || $spatieEffective['finance.general_posting.post'],
                'gp_reopen_potentially_allowed' => $matrixUpdate
                    || $spatieEffective['finance.general_posting.update']
                    || $spatieEffective['finance.general_posting.reopen'],
                'http_sanctum_session_verified' => false,
            ];
        } catch (Throwable $e) {
            return ['status' => 'ACTOR_READ_FAILED_SAFE_STOP', 'error_class' => get_class($e)];
        }
    }

    private function routeContracts(): array
    {
        $matched = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if (!str_contains($uri, 'finance/general-posting')) continue;
            $name = str_contains($uri, 'preflight') ? 'PREFLIGHT'
                : (str_ends_with($uri, '/post') ? 'POST'
                    : (str_ends_with($uri, '/reopen') ? 'UNPOST' : 'OTHER'));
            if ($name === 'OTHER' && !str_ends_with($uri, 'finance/general-posting')) continue;
            $matched[] = [
                'action' => $name, 'uri' => $uri, 'methods' => $route->methods(),
                'auth_sanctum' => in_array('auth:sanctum', $route->gatherMiddleware(), true),
                'permissions' => array_values(array_filter(
                    $route->gatherMiddleware(),
                    static fn ($m): bool => is_string($m) && str_starts_with($m, 'permission_or_snapshot:'),
                )),
            ];
            if (count($matched) >= 20) break;
        }
        return $matched;
    }

    private function inspectPosting(object $row, array $tables, array $lane): array
    {
        $meta = json_decode((string) ($row->metadata ?? ''), true);
        if (!is_array($meta)) $meta = [];
        $company = (string) $row->company_code;
        $mode = (string) ($meta['posting_mode'] ?? '');
        $result = [
            'general_posting_id' => (string) $row->id,
            'posting_no' => (string) $row->posting_no,
            'company' => $company, 'outlet_id' => $row->outlet_id,
            'status' => (string) $row->status,
            'posting_version' => (int) $row->posting_version,
            'source_code' => (string) $row->source_code,
            'source_module' => (string) ($meta['source_module'] ?? ''),
            'source_identity' => (string) ($meta['source_identity'] ?? ''),
            'posting_mode' => $mode,
            'source_fingerprint_present' => (bool) preg_match('/^[a-f0-9]{64}$/iD', (string) $row->source_fingerprint),
            'business_date' => (string) $row->business_date,
            'journal_date' => (string) $row->journal_date,
            'periods' => $this->periods($company, (string) $row->business_date, (string) $row->journal_date),
            'pt_journals' => [],
            'legacy_link_count' => $tables['finance_general_posting_journals']
                ? DB::table('finance_general_posting_journals')->where('general_posting_id', $row->id)->count() : null,
            'blocking_codes' => [],
        ];

        $links = DB::table('finance_pt_general_posting_links')
            ->where('company_code', $company)->where('general_posting_id', $row->id)
            ->orderByDesc('posting_version')->limit(5)->get();
        foreach ($links as $link) {
            $entry = DB::table('finance_pt_journal_entries')
                ->where('company_code', $company)->where('id', $link->journal_entry_id)->first();
            if (!$entry) {
                $result['pt_journals'][] = [
                    'posting_version' => (int) $link->posting_version,
                    'journal_entry_id' => (string) $link->journal_entry_id,
                    'status' => 'MISSING_PT_JOURNAL',
                ];
                $result['blocking_codes'][] = 'PT_LINK_WITHOUT_JOURNAL';
                continue;
            }

            $lines = DB::table('finance_pt_journal_lines as l')
                ->leftJoin('finance_v11_company_coas as c', function ($join): void {
                    $join->on('c.id', '=', 'l.company_coa_id')->on('c.company_code', '=', 'l.company_code');
                })->where('l.company_code', $company)->where('l.journal_entry_id', $entry->id)
                ->selectRaw('COUNT(*) as line_count, COUNT(c.id) as reader_visible_lines, COALESCE(SUM(l.debit),0) as debit, COALESCE(SUM(l.credit),0) as credit')
                ->first();
            $lineCount = (int) $lines->line_count;
            $visible = (int) $lines->reader_visible_lines;
            $balance = $lineCount >= 2 && $visible === $lineCount
                && $this->centValue($lines->debit) > 0
                && $this->centValue($lines->debit) === $this->centValue($lines->credit)
                && $this->centValue($lines->debit) === $this->centValue($entry->total_debit)
                && $this->centValue($lines->credit) === $this->centValue($entry->total_credit);
            $result['pt_journals'][] = [
                'posting_version' => (int) $link->posting_version,
                'journal_entry_id' => (string) $entry->id,
                'journal_no' => (string) $entry->journal_no,
                'journal_status' => (string) $entry->status,
                'line_count' => $lineCount, 'reader_visible_lines' => $visible,
                'balanced_and_header_parity' => $balance,
                'reader_visible_if_filter_matches' => $company !== 'APB'
                    && $entry->status === 'POSTED' && $lineCount > 0 && $visible === $lineCount,
                'is_reversal' => $entry->reversal_of_journal_id !== null,
            ];
            if (!$balance) $result['blocking_codes'][] = 'PT_JOURNAL_LINES_OR_BALANCE_MISMATCH';
            if ($company !== 'APB' && $entry->status === 'POSTED' && $visible !== $lineCount) {
                $result['blocking_codes'][] = 'V11_GL_READER_COA_JOIN_MISMATCH';
            }
        }

        if ($company === 'APB') {
            $result['blocking_codes'][] = 'APB_NOT_IN_TKJ_GL_READER_OR_LOCAL_WRITER';
        }
        if ($result['legacy_link_count'] !== null && $result['legacy_link_count'] > 0) {
            $result['blocking_codes'][] = 'LEGACY_JOURNAL_LINK_PRESENT_NO_DUAL_WRITE';
        }
        if ($result['pt_journals'] !== [] && $result['legacy_link_count'] > 0) {
            $result['blocking_codes'][] = 'DUAL_LEDGER_LINK_REVIEW';
        }

        if ($row->status === 'DRAFT') {
            if ($mode !== 'V11_NATIVE_SNAPSHOT') $result['blocking_codes'][] = 'NOT_V11_NATIVE_DRAFT';
            if ((int) $row->posting_version !== 0) $result['blocking_codes'][] = 'REPOST_VERSION_OUTSIDE_LOCAL_PILOT';
            if (!str_starts_with((string) $row->source_key, 'ERP11:')) $result['blocking_codes'][] = 'SOURCE_KEY_NOT_NATIVE';
            if (!$result['source_fingerprint_present']) $result['blocking_codes'][] = 'FINGERPRINT_MISSING_OR_NON_SHA256';
            if (!$this->periodsOpen($result['periods'])) $result['blocking_codes'][] = 'BUSINESS_OR_JOURNAL_PERIOD_NOT_EXPLICITLY_OPEN_APPROVED';
            if (!($lane['enabled'] ?? false)) {
                $result['blocking_codes'][] = 'LOCAL_PILOT_NOT_ACTIVE_PRODUCTION_WRITER_LOCKED';
            } elseif ($company !== 'APB' && $mode === 'V11_NATIVE_SNAPSHOT'
                && class_exists(FinanceF15ALocalGpWriterService::class)) {
                try {
                    $preflight = app(FinanceF15ALocalGpWriterService::class)->preflight((string) $row->id, 'post');
                    $result['exact_local_preflight_status'] = $preflight['status'] ?? 'UNKNOWN';
                    $result['exact_local_preflight_blockers'] = $preflight['blockers'] ?? [];
                    if (($preflight['status'] ?? '') !== 'ELIGIBLE_FOR_EXPLICIT_LOCAL_ACTION') {
                        $result['blocking_codes'][] = 'EXACT_LOCAL_PREFLIGHT_BLOCKED';
                    }
                } catch (Throwable $e) {
                    $result['exact_local_preflight_status'] = 'BLOCKED';
                    $result['exact_local_preflight_reason'] = $e->getMessage();
                    $result['blocking_codes'][] = 'SOURCE_OR_DOMAIN_INELIGIBLE_FOR_LOCAL_PILOT';
                }
            }
            $result['classification'] = $result['blocking_codes'] === []
                ? 'ELIGIBLE_FOR_EXPLICIT_LOCAL_HTTP_POST_TEST' : 'POST_BLOCKED_REVIEW_CODES';
        } elseif ($row->status === 'POSTED') {
            if ($result['pt_journals'] === []) {
                $result['blocking_codes'][] = 'POSTED_GP_WITHOUT_PT_LINK';
                $result['classification'] = $result['legacy_link_count'] > 0
                    ? 'POSTED_ONLY_IN_LEGACY_NOT_VISIBLE_IN_PT_GL'
                    : 'POSTED_MISSING_LEDGER_LINK';
            } else {
                $active = array_filter($result['pt_journals'], static fn (array $journal): bool =>
                    ($journal['posting_version'] ?? -1) === (int) $row->posting_version
                    && ($journal['journal_status'] ?? '') === 'POSTED'
                    && ($journal['reader_visible_if_filter_matches'] ?? false)
                    && ($journal['balanced_and_header_parity'] ?? false));
                if ($active === []) $result['blocking_codes'][] = 'NO_VALID_CURRENT_VERSION_PT_LEDGER_ENTRY';
                $result['classification'] = $active !== [] && $result['blocking_codes'] === []
                    ? 'POSTED_PT_LEDGER_READ_MODEL_MATCH_STATIC' : 'POSTED_LEDGER_REQUIRES_REVIEW';
            }
        } else {
            $result['classification'] = 'OTHER_STATUS_NOT_ACTIONABLE';
        }

        $result['blocking_codes'] = array_values(array_unique($result['blocking_codes']));
        return $result;
    }

    private function periods(string $company, string $businessDate, string $journalDate): array
    {
        $months = array_values(array_unique([substr($businessDate, 0, 7), substr($journalDate, 0, 7)]));
        sort($months);
        $periods = [];
        foreach ($months as $month) {
            $row = DB::table('finance_v1_i06_period_controls')
                ->where('company_code', $company)->where('period_ym', $month)
                ->first(['is_locked', 'approval_reference']);
            $periods[] = [
                'month' => $month,
                'exists' => $row !== null,
                'locked' => $row ? (bool) $row->is_locked : null,
                'approval_present' => $row ? mb_strlen(trim((string) $row->approval_reference)) >= 10 : false,
            ];
        }
        return $periods;
    }

    private function periodsOpen(array $periods): bool
    {
        return $periods !== [] && collect($periods)->every(static fn (array $row): bool =>
            $row['exists'] && $row['locked'] === false && $row['approval_present'] === true);
    }

    private function centValue(mixed $value): int
    {
        // Avoid float rounding in accounting comparisons. MySQL DECIMAL is
        // returned as a string; values fit the DECIMAL(18,2) signed range.
        $raw = trim((string) $value);
        if (!preg_match('/^([0-9]{1,16})(?:\.([0-9]{1,2}))?$/D', $raw, $match)) {
            throw new \InvalidArgumentException('PT journal totals are not valid DECIMAL(18,2) values.');
        }
        return ((int) $match[1] * 100) + (int) str_pad((string) ($match[2] ?? ''), 2, '0', STR_PAD_RIGHT);
    }

    private function emit(array $result): void
    {
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));
            return;
        }
        $this->line('S01 GP → GL: '.$result['status']);
        foreach ($result['postings'] ?? [] as $row) {
            $this->line($row['company'].' '.$row['posting_no'].' '.$row['status']
                .' => '.$row['classification'].' ['.implode(', ', $row['blocking_codes']).']');
        }
        $this->line('READ_ONLY; tidak membuat jurnal, tidak mengubah periode atau permission.');
    }
}
