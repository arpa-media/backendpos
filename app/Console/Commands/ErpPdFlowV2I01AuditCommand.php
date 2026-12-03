<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpPdFixV1\I24PostingAuditService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * ERP-PD-FLOW-V2-I01: DIAGNOSTIC ONLY.
 * Every SQL operation is a bounded SELECT or schema read. No writes, cache flushes,
 * migrations, permission sync, file mutation, posting, or repair action.
 */
final class ErpPdFlowV2I01AuditCommand extends Command
{
    protected $signature = 'erp-pd-flow:v2-i01-audit
        {--company= : Wajib BKJB, MDMF, APB}
        {--request= : Opsional: ULID request atau nomor PRv2/RBv2}
        {--actor= : Opsional: username atau ULID user reviewer yang diaudit}
        {--limit=10 : Maksimum 1-30 request per audit, satu PT saja}
        {--hash-proof : Hitung hash file bukti transfer yang ditemukan (read-only, bisa lambat)}
        {--strict : Exit code 2 jika belum bersih/verified}
        {--json : Output JSON (default juga JSON)}';

    protected $description = 'ERP PD Flow V2 I01: audit read-only menu/role/queue/PRv2/transfer/I14/GP/GL tanpa DB write.';

    private const TABLE_COLUMNS = [
        'pur_v2_requests' => ['id', 'request_number', 'mode', 'status', 'company_code', 'outlet_id', 'category_code', 'source_chamber', 'created_at'],
        'pur_v2_purchase_orders' => ['id', 'request_id', 'order_number', 'status', 'company_code', 'estimated_total', 'issued_at'],
        'pur_v2_disbursements' => ['request_id', 'purchase_order_id', 'company_code', 'status', 'amount', 'funding_treasury_account_id', 'bank_transfer_reference', 'proof_storage_path', 'proof_sha256', 'release_event_id'],
        'pur_v2_ap_liabilities' => ['request_id', 'purchase_order_id', 'status', 'gl_posting_status', 'provisional_amount'],
        'pur_v2_approval_tasks' => ['request_id', 'step_code', 'status', 'assigned_role', 'assigned_access_level'],
        'pur_v2_realizations' => ['request_id', 'classification', 'actual_total', 'difference_amount'],
        'finance_v11_i14_events' => ['request_id', 'stage', 'status', 'company_code', 'general_posting_id'],
        'finance_general_postings' => ['id', 'company_code', 'source_key', 'reference_no', 'status', 'amount'],
        'finance_general_posting_journals' => ['general_posting_id', 'journal_entry_id', 'reversal_journal_id'],
        'finance_journal_entries' => ['id', 'status', 'company_code', 'total_debit', 'total_credit'],
        'finance_treasury_transactions' => ['company_code', 'reference_number', 'status', 'transaction_type'],
        'finance_outlet_company_mappings' => ['company_code', 'outlet_id', 'is_active', 'effective_from', 'effective_to'],
        'finance_v11_i14_account_maps' => ['company_code', 'outlet_id', 'role', 'is_active'],
        'access_menus' => ['id', 'path', 'code', 'permission_view', 'is_active'],
        'access_role_menu_permissions' => ['access_role_id', 'access_level_id', 'menu_id', 'can_view', 'can_create', 'can_edit'],
        'access_roles' => ['id', 'code'],
        'access_levels' => ['id', 'code'],
        'user_access_assignments' => ['user_id', 'access_role_id', 'access_level_id'],
        'users' => ['id', 'username', 'is_active', 'outlet_id'],
        'permissions' => ['id', 'name', 'guard_name'],
        'model_has_permissions' => ['model_id', 'model_type', 'permission_id'],
        'model_has_roles' => ['model_id', 'model_type', 'role_id'],
        'role_has_permissions' => ['role_id', 'permission_id'],
    ];

    private const PERMISSIONS = [
        'purchasing_v2.approval.finance_reviewer.view',
        'purchasing_v2.approval.finance_reviewer.process',
        'purchasing.order_management.view',
        'purchasing.realization_order.view',
        'finance.purchasing_posting.view',
        'finance.purchasing_posting.create',
        'finance.purchasing_posting.post',
        'finance.general_posting.view',
        'finance.general_posting.post',
    ];

    private const MENU_PATHS = [
        '/purchasing/order-management',
        '/purchasing/realization-orders',
        '/finance/purchasing-posting',
        '/finance/general-posting',
    ];

    /** @var array<string, bool> */
    private array $tableReady = [];

    /** @var array<int, array<string, string>> */
    private array $findings = [];

    public function handle(): int
    {
        $result = [
            'contract' => 'ERP-PD-FLOW-V2-I01',
            'mode' => 'READ_ONLY',
            'status' => 'SAFE_STOP',
            'database_writes' => 0,
            'files_written' => 0,
            'runtime_http_verified' => false,
            'posting_attempted' => false,
            'note' => 'CLI tidak dapat menggantikan HTTP negative tests dengan token Sanctum dan Access Matrix.',
        ];

        try {
            $company = strtoupper(trim((string) $this->option('company')));
            $reference = strtoupper(trim((string) $this->option('request')));
            $actor = trim((string) $this->option('actor'));
            $limitText = (string) $this->option('limit');
            if (!in_array($company, ['BKJB', 'MDMF', 'APB'], true)) {
                throw new InvalidArgumentException('--company harus BKJB, MDMF, atau APB.');
            }
            if (!preg_match('/^\d{1,2}$/D', $limitText) || (int) $limitText < 1 || (int) $limitText > 30) {
                throw new InvalidArgumentException('--limit harus 1 sampai 30.');
            }
            if ($reference !== '' && !preg_match('/^[A-Z0-9_-]{3,80}$/D', $reference)) {
                throw new InvalidArgumentException('--request hanya menerima ULID atau nomor dokumen yang valid.');
            }
            if ($actor !== '' && !preg_match('/^[a-zA-Z0-9_.-]{2,100}$/D', $actor)) {
                throw new InvalidArgumentException('--actor wajib username/ULID tanpa karakter khusus.');
            }
            $limit = (int) $limitText;
            $result['scope'] = [
                'company_code' => $company,
                'request' => $reference !== '' ? $reference : null,
                'actor' => $actor !== '' ? $actor : null,
                'sample_limit' => $limit,
                'not_database_wide' => true,
            ];
            $result['schema'] = $this->schemaAudit();
            $result['code_contract'] = $this->codeAudit();
            $result['route_signatures'] = $this->routeAudit();

            if (!$this->ready('pur_v2_requests')) {
                $this->flag('SOURCE_SCHEMA_MISSING', 'BLOCKER', 'Tabel pur_v2_requests atau kolom wajib tidak tersedia.');
                $result['status'] = 'BLOCKED_SCHEMA';
            } else {
                $result['matrix_catalog'] = $this->matrixCatalog();
                if ($actor !== '') $result['actor_snapshot'] = $this->actorAudit($actor);
                $result['samples'] = $this->sampleAudit($company, $reference, $limit);
                $requestId = $result['samples']['items'][0]['request_id'] ?? null;
                $lineageRequest = $reference !== '' ? $requestId : null;
                $result['i24_lineage'] = $this->i24Audit($company, $lineageRequest, $limit);
                if ($reference !== '' && $requestId === null) {
                    $this->flag('REQUEST_NOT_IN_COMPANY', 'BLOCKER', 'Nomor/ID tidak ditemukan pada PT yang diminta.');
                }
                if (($result['i24_lineage']['status'] ?? '') === 'BLOCKED_SCHEMA') {
                    $this->flag('I24_SCHEMA_BLOCKED', 'BLOCKER', 'Lineage I24 membutuhkan migrasi yang belum ada pada DB aktif.');
                }
                if (($result['i24_lineage']['status'] ?? '') === 'ERROR') {
                    $this->flag('I24_DIAGNOSTIC_ERROR', 'WARNING', 'I24 gagal membaca DB; jalankan audit I24 mandiri.');
                }
                if (($result['i24_lineage']['status'] ?? '') === 'REVIEW_REQUIRED') {
                    $this->flag('I24_LINEAGE_REVIEW_REQUIRED', 'WARNING', 'Audit I24 menemukan drift/blocker yang harus ditinjau sebelum perubahan Finance Posting.');
                }
                if (($result['samples']['sampled'] ?? 0) === 0) {
                    $result['status'] = 'NO_ROWS_IN_SCOPE';
                } else {
                    $actionable = array_filter($this->findings, static fn (array $f): bool => $f['severity'] !== 'INFO');
                    $result['status'] = $actionable ? 'REVIEW_REQUIRED' : 'READY_FOR_HTTP_VERIFICATION';
                }
            }
        } catch (Throwable $error) {
            // Do not leak SQL bindings, file paths, bank references, or personal information.
            $result['status'] = 'SAFE_STOP';
            $result['error_type'] = get_class($error);
            $result['error_category'] = $error instanceof InvalidArgumentException ? 'INVALID_OPTION' : 'RUNTIME_READ_ERROR';
            $result['next_step'] = 'Validasi opsi, koneksi database, tabel, dan instalasi I24 tanpa menjalankan migrasi/repair otomatis.';
        }

        $result['findings'] = $this->findings;
        $result['finding_count'] = count($this->findings);
        $encoded = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->line($encoded === false
            ? '{"contract":"ERP-PD-FLOW-V2-I01","status":"JSON_ERROR","database_writes":0}'
            : $encoded);
        $status = (string) $result['status'];
        return $status === 'SAFE_STOP' || $status === 'BLOCKED_SCHEMA'
            || ($this->option('strict') && $status !== 'READY_FOR_HTTP_VERIFICATION') ? 2 : 0;
    }

    /** @return array<string,mixed> */
    private function schemaAudit(): array
    {
        $missing = [];
        $present = [];
        foreach (self::TABLE_COLUMNS as $table => $columns) {
            if (!Schema::hasTable($table)) {
                $this->tableReady[$table] = false;
                $missing[$table] = ['TABLE_MISSING'];
                continue;
            }
            $actual = Schema::getColumnListing($table);
            $gap = array_values(array_diff($columns, $actual));
            $this->tableReady[$table] = !$gap;
            if ($gap) $missing[$table] = $gap;
            else $present[] = $table;
        }
        if ($missing) $this->flag('SCHEMA_OR_MIGRATION_GAPS', 'WARNING', 'Ada tabel/kolom yang perlu diverifikasi; detail di schema.missing.');
        return [
            'checked_tables' => count(self::TABLE_COLUMNS),
            'ready_tables' => $present,
            'missing' => $missing,
            'live_schema_inspected' => true,
        ];
    }

    private function ready(string $table): bool
    {
        return (bool) ($this->tableReady[$table] ?? false);
    }

    /** @return array<string,mixed> */
    private function codeAudit(): array
    {
        $backend = [
            'i14' => app_path('Services/ErpV11/I14FundExpensePostingService.php'),
            'i24' => app_path('Services/ErpPdFixV1/I24PostingAuditService.php'),
            'i25' => app_path('Services/ErpPdFixV1/I25PoCommitmentReadService.php'),
            'i26' => app_path('Services/ErpPdFixV1/I26AdvanceHandoffService.php'),
            'i27' => app_path('Services/ErpPdFixV1/I27VarianceEvidenceService.php'),
            'release' => app_path('Services/PurchasingV2/FundRequestV2ReleaseService.php'),
        ];
        $root = dirname(base_path());
        $frontends = [
            $root . '/frontend - Backoffice/src/modules/purchasing-v2/components/ErpPdFixV1I29FinanceTransferQueue.vue',
            $root . '/frontend-backoffice/src/modules/purchasing-v2/components/ErpPdFixV1I29FinanceTransferQueue.vue',
        ];
        $files = [];
        foreach ($backend as $name => $path) {
            $files[$name] = [
                'exists' => is_file($path),
                'sha256' => is_file($path) ? hash_file('sha256', $path) : null,
            ];
            if (!is_file($path)) $this->flag('CODE_PREREQUISITE_MISSING', 'WARNING', 'Komponen ' . $name . ' tidak ditemukan pada baseline yang aktif.');
        }
        $i14 = is_file($backend['i14']) ? (string) file_get_contents($backend['i14']) : '';
        $i25 = is_file($backend['i25']) ? (string) file_get_contents($backend['i25']) : '';
        $release = is_file($backend['release']) ? (string) file_get_contents($backend['release']) : '';
        return [
            'backend_files' => $files,
            'finance_transfer_ui_i29_present' => count(array_filter($frontends, 'is_file')) > 0,
            'po_commitment_currently_non_gl' => str_contains($i25, 'READ_ONLY_NON_GL') && str_contains($i14, "'non_ledger'=>true"),
            'advance_currently_uses_advance_asset' => str_contains($i14, "'ADVANCE'=>[") && str_contains($i14, 'ADVANCE_ASSET'),
            'release_has_no_direct_gl_post' => str_contains($release, 'No GL, AP settlement'),
            'documented_target' => 'I06 needs an approved accounting policy; this I01 does not alter ledgers.',
        ];
    }

    /** @return array<string,mixed> */
    private function routeAudit(): array
    {
        $expected = [
            'release_queue' => 'purchasing-v2/i09/finance/release/queue',
            'release_proof' => 'purchasing-v2/i09/finance/release/requests/{requestId}/proof',
            'i25_commitments' => 'finance/erp-pd-i25/purchasing-commitments',
            'i26_advance' => 'finance/erp-pd-i26/requests/{id}/advance-draft',
            'finance_purchasing' => 'finance/purchasing-posting/options',
            'finance_general_posting' => 'finance/general-posting',
        ];
        $found = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = trim((string) $route->uri(), '/');
            foreach ($expected as $key => $needle) {
                if ($uri === 'api/v1/' . $needle || $uri === $needle || str_ends_with($uri, '/' . $needle)) {
                    $found[$key][] = [
                        'uri' => $uri,
                        'methods' => $route->methods(),
                        'middleware' => $route->gatherMiddleware(),
                    ];
                }
            }
        }
        $result = [];
        foreach ($expected as $key => $_) {
            $result[$key] = $found[$key] ?? [];
            if (!$result[$key]) $this->flag('ROUTE_UNRESOLVED', 'WARNING', 'Route ' . $key . ' tidak ditemukan; periksa route:list pada instalasi aktif.');
        }
        return $result;
    }

    /** @return array<string,mixed> */
    private function matrixCatalog(): array
    {
        $data = ['status' => 'SCHEMA_MISSING', 'menus' => [], 'permissions' => [], 'missing_web_permissions' => []];
        if ($this->ready('access_menus')) {
            $data['menus'] = DB::table('access_menus')->whereIn('path', self::MENU_PATHS)
                ->get(['id', 'code', 'path', 'permission_view', 'is_active'])->map(static fn ($menu): array => [
                    'code' => (string) $menu->code,
                    'path' => (string) $menu->path,
                    'view_permission' => (string) $menu->permission_view,
                    'active' => (bool) $menu->is_active,
                ])->all();
        }
        if ($this->ready('permissions')) {
            $names = DB::table('permissions')->where('guard_name', 'web')
                ->whereIn('name', self::PERMISSIONS)->pluck('name')->all();
            $data['permissions'] = $names;
            $data['missing_web_permissions'] = array_values(array_diff(self::PERMISSIONS, $names));
        }
        if ($this->ready('access_menus') && $this->ready('permissions')) {
            $data['status'] = $data['missing_web_permissions'] ? 'REVIEW_REQUIRED' : 'CATALOG_PRESENT';
            if ($data['missing_web_permissions']) $this->flag('MATRIX_PERMISSION_CATALOG_GAP', 'WARNING', 'Sebagian izin finance/purchasing tidak tersedia pada guard web.');
        }
        $data['note'] = 'Ini hanya catalog. Permission efektif perlu actor + task serta HTTP Sanctum negative test.';
        return $data;
    }

    /** @return array<string,mixed> */
    private function actorAudit(string $selector): array
    {
        foreach (['users', 'user_access_assignments', 'access_roles', 'access_levels', 'access_role_menu_permissions', 'access_menus'] as $table) {
            if (!$this->ready($table)) return ['status' => 'SCHEMA_MISSING', 'table' => $table];
        }
        $u = DB::table('users')->where(static fn ($q) => $q->where('username', $selector)
            ->orWhere('id', $selector))->first(['id', 'username', 'is_active', 'outlet_id']);
        if (!$u) {
            $this->flag('ACTOR_NOT_FOUND', 'WARNING', 'Username/ULID actor tidak ditemukan.');
            return ['status' => 'ACTOR_NOT_FOUND'];
        }
        $assignment = DB::table('user_access_assignments as a')
            ->join('access_roles as r', 'r.id', '=', 'a.access_role_id')
            ->leftJoin('access_levels as l', 'l.id', '=', 'a.access_level_id')
            ->where('a.user_id', $u->id)
            ->first(['a.access_role_id', 'a.access_level_id', 'r.code as role_code', 'l.code as level_code']);
        if (!$assignment) {
            $this->flag('ACTOR_MATRIX_ASSIGNMENT_MISSING', 'WARNING', 'Akun belum memiliki Access Role/Level di User Management.');
            return ['status' => 'MATRIX_ASSIGNMENT_MISSING', 'username' => (string) $u->username];
        }
        $menuRows = DB::table('access_menus')->whereIn('path', self::MENU_PATHS)
            ->get(['id', 'code', 'path', 'permission_view']);
        $grants = [];
        foreach ($menuRows as $menu) {
            $q = DB::table('access_role_menu_permissions')
                ->where('menu_id', $menu->id)->where('access_role_id', $assignment->access_role_id)
                ->where(static function ($query) use ($assignment): void {
                    $query->whereNull('access_level_id');
                    if ($assignment->access_level_id) $query->orWhere('access_level_id', $assignment->access_level_id);
                });
            $pivot = $q->orderByRaw('CASE WHEN access_level_id IS NULL THEN 1 ELSE 0 END')
                ->first(['can_view', 'can_create', 'can_edit', 'access_level_id']);
            $grants[] = [
                'menu' => (string) $menu->code,
                'path' => (string) $menu->path,
                'matrix_view' => (bool) ($pivot->can_view ?? false),
                'matrix_create' => (bool) ($pivot->can_create ?? false),
                'matrix_edit' => (bool) ($pivot->can_edit ?? false),
                'matched_level' => $pivot?->access_level_id ? 'EXACT' : ($pivot ? 'ROLE_BASE' : 'NONE'),
            ];
        }
        $spatie = $this->spatieReadOnly((string) $u->id);
        return [
            'status' => 'CLI_SNAPSHOT_ONLY',
            'username' => (string) $u->username,
            'is_active' => (bool) $u->is_active,
            'has_outlet_assignment' => $u->outlet_id !== null,
            'access_role' => (string) $assignment->role_code,
            'access_level' => (string) ($assignment->level_code ?? ''),
            'menu_grants' => $grants,
            'spatie_web_grant_snapshot' => $spatie,
            'note' => 'Tidak menyimpulkan akses dokumen: PT scope, assignment, snapshot, dan task release harus diuji lewat HTTP.',
        ];
    }

    /** Direct pivot SELECT only: never invoke Gate/can(), permission cache or login sync. */
    private function spatieReadOnly(string $userId): array
    {
        foreach (['permissions', 'model_has_permissions', 'model_has_roles', 'role_has_permissions'] as $table) {
            if (!$this->ready($table)) return ['status' => 'SCHEMA_MISSING', 'table' => $table];
        }
        $ids = DB::table('permissions')->where('guard_name', 'web')->whereIn('name', self::PERMISSIONS)
            ->pluck('id', 'name')->all();
        $roleIds = DB::table('model_has_roles')->where('model_id', $userId)
            ->where('model_type', 'App\\Models\\User')->limit(50)->pluck('role_id')->all();
        $direct = DB::table('model_has_permissions')->where('model_id', $userId)
            ->where('model_type', 'App\\Models\\User')->whereIn('permission_id', array_values($ids))
            ->pluck('permission_id')->map(static fn ($v): string => (string) $v)->all();
        $role = $roleIds ? DB::table('role_has_permissions')->whereIn('role_id', $roleIds)
            ->whereIn('permission_id', array_values($ids))->pluck('permission_id')
            ->map(static fn ($v): string => (string) $v)->all() : [];
        $grants = [];
        foreach (self::PERMISSIONS as $permission) {
            $key = isset($ids[$permission]) ? (string) $ids[$permission] : null;
            $grants[$permission] = $key === null ? null
                : (in_array($key, $direct, true) || in_array($key, $role, true));
        }
        return ['status' => 'PIVOT_SNAPSHOT_ONLY', 'role_pivot_count' => count($roleIds), 'web_grants' => $grants];
    }

    /** @return array<string,mixed> */
    private function sampleAudit(string $company, string $reference, int $limit): array
    {
        $query = DB::table('pur_v2_requests')->where('company_code', $company)
            ->whereIn('mode', ['PENGAJUAN', 'REIMBURSE']);
        if ($reference !== '') {
            $query->where(static fn ($q) => $q->where('id', $reference)->orWhere('request_number', $reference));
        } else {
            $query->whereIn('status', ['PO_ISSUED', 'FUNDS_RELEASED', 'REALIZATION_SUBMITTED',
                'FINAL_REVIEW', 'FINAL_APPROVAL', 'GR_COMPLETED', 'SETTLED', 'PAID']);
        }
        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit($limit + 1)
            ->get(self::TABLE_COLUMNS['pur_v2_requests']);
        $items = [];
        foreach ($rows->take($limit) as $request) $items[] = $this->inspectRequest($request);
        return [
            'sampled' => count($items),
            'has_more' => $rows->count() > $limit,
            'items' => $items,
            'note' => 'Antrean HTTP dapat berbeda karena PT/outlet/task, dan filter akses pada server.',
        ];
    }

    /** @return array<string,mixed> */
    private function inspectRequest(object $request): array
    {
        $id = (string) $request->id;
        $company = (string) $request->company_code;
        $po = $this->one('pur_v2_purchase_orders', $id);
        $dis = $this->one('pur_v2_disbursements', $id);
        $ap = $this->one('pur_v2_ap_liabilities', $id);
        $real = $this->one('pur_v2_realizations', $id);
        $tasks = $this->ready('pur_v2_approval_tasks')
            ? DB::table('pur_v2_approval_tasks')->where('request_id', $id)->orderByDesc('created_at')
                ->limit(20)->get(['step_code', 'status', 'assigned_role', 'assigned_access_level'])
                ->map(static fn ($t): array => (array) $t)->all()
            : [];
        $events = $this->ready('finance_v11_i14_events')
            ? DB::table('finance_v11_i14_events')->where('request_id', $id)->orderBy('stage')->limit(15)
                ->get(['stage', 'status', 'general_posting_id', 'company_code'])->all()
            : [];
        $stages = [];
        $postingIds = [];
        foreach ($events as $event) {
            $stages[(string) $event->stage] = [
                'status' => (string) $event->status,
                'gp_linked' => $event->general_posting_id !== null,
            ];
            if ($event->general_posting_id) $postingIds[] = (string) $event->general_posting_id;
            if ((string) $event->company_code !== $company) {
                $this->flag('I14_EVENT_CROSS_PT', 'BLOCKER', 'I14 event memiliki company_code berbeda dari request.');
            }
        }
        $posting = [];
        if ($this->ready('finance_general_postings') && $postingIds) {
            $gps = DB::table('finance_general_postings')->whereIn('id', array_unique($postingIds))
                ->limit(20)->get(['id', 'source_key', 'status', 'company_code', 'amount']);
            foreach ($gps as $gp) {
                $journal = $this->journalFor((string) $gp->id);
                $posting[] = [
                    'stage' => $this->stageFor($events, (string) $gp->id),
                    'general_posting_id' => (string) $gp->id,
                    'general_posting_status' => (string) $gp->status,
                    'source_key_sha256' => hash('sha256', (string) $gp->source_key),
                    'amount' => (string) $gp->amount,
                    'journal' => $journal,
                ];
                if ((string) $gp->company_code !== $company) $this->flag('GP_CROSS_PT', 'BLOCKER', 'General Posting terhubung ke PT berbeda.');
                if ((string) $gp->status === 'POSTED' && $journal === null) {
                    $this->flag('GP_POSTED_WITHOUT_JOURNAL_LINK', 'BLOCKER', 'GP POSTED tetapi journal linkage tidak ditemukan.');
                }
            }
        }
        $release = null;
        if ($dis) {
            $path = (string) ($dis->proof_storage_path ?? '');
            $exists = $path !== '' && Storage::disk('local')->exists($path);
            $hashMatches = null;
            if ($exists && $this->option('hash-proof')) {
                $absolute = Storage::disk('local')->path($path);
                $hashMatches = is_file($absolute) && hash_equals((string) ($dis->proof_sha256 ?? ''),
                    (string) hash_file('sha256', $absolute));
            }
            if (!$exists || !$dis->proof_sha256 || !$dis->release_event_id) {
                $this->flag('TRANSFER_EVIDENCE_INCOMPLETE', 'BLOCKER', 'Bukti transfer release tidak ada atau metadata tidak lengkap.');
            }
            if ($hashMatches === false) $this->flag('TRANSFER_HASH_MISMATCH', 'BLOCKER', 'Hash bukti transfer berbeda dari database.');
            $release = [
                'status' => (string) $dis->status,
                'amount' => (string) $dis->amount,
                'company_matches' => (string) $dis->company_code === $company,
                'po_link_matches' => $po && (string) $dis->purchase_order_id === (string) $po->id,
                'proof_exists_local' => $exists,
                'proof_sha256_matches' => $hashMatches,
                'has_bank_reference' => trim((string) $dis->bank_transfer_reference) !== '',
                'has_release_event' => $dis->release_event_id !== null,
                'bank_reference_collision' => $this->bankCollision($company, (string) $dis->bank_transfer_reference),
            ];
            if (!$release['company_matches'] || !$release['po_link_matches']) {
                $this->flag('TRANSFER_LINEAGE_MISMATCH', 'BLOCKER', 'PT atau PO transfer berbeda dari request.');
            }
        }
        if ($request->mode === 'PENGAJUAN' && $request->status === 'FUNDS_RELEASED') {
            if (!$dis || (string) $dis->status !== 'RELEASED') {
                $this->flag('FUNDS_RELEASED_WITHOUT_RELEASE_EVIDENCE', 'BLOCKER', 'Status FUNDS_RELEASED tidak didukung disbursement RELEASED.');
            }
            if (!isset($stages['ADVANCE'])) {
                $this->flag('FUNDS_RELEASED_ADVANCE_NOT_STAGED', 'WARNING', 'Belum ada I14 ADVANCE; belum tentu ada GP draft.');
            }
        }
        if ($po && !isset($stages['PO_COMMITMENT'])) {
            $this->flag('PO_COMMITMENT_VIRTUAL_ONLY', 'INFO', 'I25 membaca PO ISSUED/RELEASED secara virtual; event I14 PO_COMMITMENT belum dicatat.');
        }
        $mapping = $this->mappingFor($company, $request->outlet_id);
        if ($mapping === false) $this->flag('OUTLET_COMPANY_MAPPING_MISSING', 'WARNING', 'PT/outlet bukan mapping Finance aktif: antrean I25/I26 mungkin kosong.');
        return [
            'request_id' => $id,
            'request_number' => (string) $request->request_number,
            'mode' => (string) $request->mode,
            'status' => (string) $request->status,
            'category' => (string) $request->category_code,
            'source_chamber' => (string) $request->source_chamber,
            'company_code' => $company,
            'outlet_assigned' => $request->outlet_id !== null,
            'outlet_company_mapping_active' => $mapping,
            'po' => $po ? [
                'number' => (string) $po->order_number,
                'status' => (string) $po->status,
                'amount' => (string) $po->estimated_total,
            ] : null,
            'provisional_ap' => $ap ? [
                'status' => (string) $ap->status,
                'gl_posting_status' => (string) $ap->gl_posting_status,
                'amount' => (string) $ap->provisional_amount,
            ] : null,
            'release' => $release,
            'realization' => $real ? [
                'classification' => (string) $real->classification,
                'actual_total' => (string) $real->actual_total,
                'difference' => (string) $real->difference_amount,
            ] : null,
            'approval_tasks_recent' => $tasks,
            'i14_events' => $stages,
            'general_postings' => $posting,
            'queue_hints' => [
                'i09_release_queue_requires' => 'PO_ISSUED + reviewer PROCESS + task/scope',
                'i25_po_commitment_requires' => 'ISSUED/RELEASED PO + active PT/outlet + Finance VIEW; NON_GL',
                'i26_advance_requires' => 'FUNDS_RELEASED + valid disbursement/bank proof + Finance POST/CREATE',
            ],
        ];
    }

    private function one(string $table, string $requestId): ?object
    {
        if (!$this->ready($table)) return null;
        return DB::table($table)->where('request_id', $requestId)->first();
    }

    /** @param array<int,object> $events */
    private function stageFor(array $events, string $postingId): ?string
    {
        foreach ($events as $event) {
            if ((string) ($event->general_posting_id ?? '') === $postingId) return (string) $event->stage;
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    private function journalFor(string $postingId): ?array
    {
        if (!$this->ready('finance_general_posting_journals') || !$this->ready('finance_journal_entries')) return null;
        $link = DB::table('finance_general_posting_journals')->where('general_posting_id', $postingId)
            ->orderByDesc('posting_version')->first(['journal_entry_id', 'reversal_journal_id']);
        if (!$link) return null;
        $entry = DB::table('finance_journal_entries')->where('id', $link->journal_entry_id)
            ->first(['status', 'company_code', 'total_debit', 'total_credit']);
        if (!$entry) return null;
        return [
            'status' => (string) $entry->status,
            'total_debit' => (string) $entry->total_debit,
            'total_credit' => (string) $entry->total_credit,
            'balanced' => $this->moneyEqual((string) $entry->total_debit, (string) $entry->total_credit),
            'reversed' => $link->reversal_journal_id !== null,
        ];
    }

    private function moneyEqual(string $a, string $b): bool
    {
        $normal = static function (string $value): ?string {
            if (!preg_match('/^-?\d+(?:\.\d{1,2})?$/D', $value)) return null;
            $negative = str_starts_with($value, '-');
            $parts = explode('.', ltrim($value, '-'), 2);
            $whole = ltrim($parts[0], '0') ?: '0';
            $fraction = str_pad($parts[1] ?? '', 2, '0');
            $zero = $whole === '0' && $fraction === '00';
            return ($negative && !$zero ? '-' : '') . $whole . '.' . $fraction;
        };
        $left = $normal($a);
        return $left !== null && $left === $normal($b);
    }

    private function bankCollision(string $company, string $reference): ?array
    {
        if ($reference === '') return null;
        $out = [];
        if ($this->ready('finance_treasury_transactions')) {
            $out['treasury_records'] = DB::table('finance_treasury_transactions')
                ->where('company_code', $company)->where('reference_number', $reference)->limit(3)->count();
        }
        if ($this->ready('finance_general_postings')) {
            $out['general_posting_records'] = DB::table('finance_general_postings')
                ->where('company_code', $company)->where('reference_no', $reference)->limit(3)->count();
        }
        return $out;
    }

    private function mappingFor(string $company, ?string $outlet): ?bool
    {
        if (!$outlet || !$this->ready('finance_outlet_company_mappings')) return null;
        $today = now('Asia/Jakarta')->toDateString();
        return DB::table('finance_outlet_company_mappings')
            ->where('company_code', $company)->where('outlet_id', $outlet)->where('is_active', true)
            ->where(static fn ($q) => $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', $today))
            ->where(static fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
            ->exists();
    }

    /** @return array<string,mixed> */
    private function i24Audit(string $company, ?string $requestId, int $limit): array
    {
        if (!class_exists(I24PostingAuditService::class)) {
            return ['status' => 'MISSING_I24', 'note' => 'Install baseline I24 dahulu; tidak ada fallback write.'];
        }
        try {
            $audit = app(I24PostingAuditService::class)->run($company, $requestId, $limit);
            return [
                'status' => $audit['status'] ?? 'UNKNOWN',
                'scanned' => $audit['scope']['scanned'] ?? 0,
                'schema_missing' => $audit['schema']['missing_required'] ?? [],
                'finding_counts' => $audit['finding_counts'] ?? [],
                'findings' => array_slice($audit['findings'] ?? [], 0, 35),
                'truncated_findings' => count($audit['findings'] ?? []) > 35,
                'note' => 'I24 adalah audit lineage independen. Sebagian temuan lama terkait I27 dapat memerlukan review kontrak versi terbaru.',
            ];
        } catch (Throwable $error) {
            return ['status' => 'ERROR', 'error_type' => get_class($error),
                'note' => 'Jalankan erp-pd:i24-posting-audit secara terpisah, jangan lakukan perbaikan otomatis.'];
        }
    }

    private function flag(string $code, string $severity, string $detail): void
    {
        // Bounded, non-sensitive, useful for reading the operator's JSON.
        if (count($this->findings) >= 100) return;
        $this->findings[] = ['code' => $code, 'severity' => $severity, 'detail' => $detail];
    }
}
