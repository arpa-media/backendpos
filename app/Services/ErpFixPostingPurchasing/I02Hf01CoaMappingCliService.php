<?php

declare(strict_types=1);

namespace App\Services\ErpFixPostingPurchasing;

use App\Models\User;
use App\Services\ErpRaV1\I12I13FinanceAuthority;
use App\Services\ErpRaV1\I12I13R02UniversalTemplateService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

/**
 * I02-HF01: guarded CLI adapter to the SAME audited R02 writer as /finance/mapping-coa.
 * No bridge creation, no treasury mutation, no GL/general-posting writes.
 */
final class I02Hf01CoaMappingCliService
{
    public const CONTRACT = 'ERP-FIX-POSTING-PURCHASING-I02-HF01';

    private const REQUIRED = [
        'finance_v11_company_coas', 'finance_v11_i10_coa_gl_bridges',
        'finance_chart_of_accounts', 'finance_pd_v2_policy_b_maps',
        'finance_companies', 'finance_general_postings', 'finance_treasury_accounts',
        'finance_outlet_company_mappings', 'outlets', 'payment_methods',
        'outlet_payment_method',
    ];

    private const CATEGORIES = ['ALL', 'PURCHASE', 'ASSET', 'SERVICE',
        'TRANSPORT_ACCOMMODATION', 'RESEARCH_TRAINING'];

    private const ROLES = [
        'PURCHASE_ORDER' => ['AP_PO', 'PO_PREPAYMENT', 'PO_COST_OR_ASSET'],
        'REIMBURSE' => ['RB_AP', 'RB_EXPENSE'],
    ];

    public function __construct(
        private readonly I12I13R02UniversalTemplateService $templates,
        private readonly I12I13FinanceAuthority $authority,
    ) {}

    /** Two suggested defaults per PT, deliberately excluding mixed expense/asset categories. */
    public function coreReview(): array
    {
        $lines = [];
        foreach (['BKJB', 'MDMF'] as $company) {
            $lines[] = "{$company}|PURCHASE_ORDER|ALL|PO_PREPAYMENT|1060202";
            $lines[] = "{$company}|REIMBURSE|ALL|RB_AP|2010201";
        }
        return $lines;
    }

    public function preview(array $lines, bool $assetAcknowledged = false): array
    {
        $mappings = $this->parse($lines);
        $this->checkSchema();
        return $this->inspect($mappings, $assetAcknowledged);
    }

    public function apply(array $lines, string $expectedPlanId, string $nisj,
        bool $assetAcknowledged = false): array
    {
        $mappings = $this->parse($lines);
        $this->checkSchema();
        if (!preg_match('/^[a-f0-9]{64}$/', $expectedPlanId)) {
            throw new InvalidArgumentException('Gunakan --plan-id hasil --preview (64 digit hex).');
        }
        if (trim($nisj) === '') {
            throw new InvalidArgumentException('--actor-nisj wajib diisi (user aktif berizin Spatie + Access Matrix).');
        }
        $actors = User::query()->where('nisj', trim($nisj))->limit(2)->get();
        if ($actors->count() !== 1) {
            throw new RuntimeException('User dengan NISJ tersebut harus tepat satu.');
        }
        $actor = $actors->first();
        $request = Request::create('/finance/mapping-coa', 'POST');
        $request->setUserResolver(static fn (): User => $actor);
        $this->authority->actor($request, true);

        return DB::transaction(function () use ($mappings, $expectedPlanId,
            $request, $assetAcknowledged): array {
            // R02 writer also locks these rows. Lock in fixed order to serialize UI/CLI writes.
            $companies = array_values(array_unique(array_column($mappings, 'company')));
            sort($companies, SORT_STRING);
            foreach ($companies as $company) {
                $locked = DB::table('finance_companies')->where('code', $company)
                    ->lockForUpdate()->first(['is_active']);
                if (!$locked || !(bool) $locked->is_active) {
                    throw new RuntimeException('PT belum aktif: '.$company);
                }
            }
            $checked = $this->inspect($mappings, $assetAcknowledged, true);
            if ($checked['status'] !== 'READY' || $checked['plan_id'] !== $expectedPlanId) {
                throw new RuntimeException('SAFE_STOP: plan berubah atau belum siap. Jalankan --preview ulang.');
            }
            $saved = 0;
            $unchanged = 0;
            $updated = [];
            foreach ($checked['mappings'] as $row) {
                $result = $this->templates->save($request, [
                    'company_code' => $row['company'],
                    'process_code' => $row['process'],
                    'category_code' => $row['category'],
                    'role' => $row['role'],
                    'company_coa_id' => $row['v11_coa_id'],
                    'treasury_account_id' => '',
                    'outlet_id' => '',
                    'payment_method_id' => '',
                    'expected_revision' => $row['current_revision'],
                ]);
                if (($result['status'] ?? '') === 'SAVED') $saved++;
                else $unchanged++;
                $updated[] = ['company' => $row['company'], 'process' => $row['process'],
                    'category' => $row['category'], 'role' => $row['role'],
                    'coa_code' => $row['coa_code'], 'result' => $result['status'] ?? 'UNKNOWN',
                    'revision' => $result['revision'] ?? null];
            }
            return [
                'contract' => self::CONTRACT, 'mode' => 'APPLY',
                'status' => 'APPLIED_MAPPING_ONLY_NEEDS_I02_AUDIT',
                'plan_id' => $expectedPlanId,
                'company_counts' => $checked['company_counts'],
                'mapping_rows_saved' => $saved, 'mapping_rows_unchanged' => $unchanged,
                'mapping_audit_rows_created' => $saved,
                'gp_drafts_created' => 0, 'gl_posted' => 0,
                'legacy_deleted' => 0, 'master_deleted' => 0,
                'mappings' => $updated,
                'next_step' => 'Jalankan erp:fix-purchasing-i02-coa-audit; role biaya, bridge, dan BANK perlu dinyatakan READY sebelum draft dipost.',
            ];
        }, 3);
    }

    private function checkSchema(): void
    {
        foreach (self::REQUIRED as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException('Migrasi Finance belum lengkap: '.$table);
            }
        }
        if (!Schema::hasColumn('finance_pd_v2_policy_b_maps', 'payment_method_id')
            || !Schema::hasTable('erp_ra_i12_i13_r03_scope_audits')) {
            throw new RuntimeException('Migrasi template R02/R03 belum lengkap.');
        }
    }

    private function parse(array $raw): array
    {
        if ($raw === [] || count($raw) > 40) {
            throw new InvalidArgumentException('Berikan 1–40 --map="PT|PROCESS|CATEGORY|ROLE|COA_CODE", atau --preset=CORE_REVIEW.');
        }
        $out = [];
        $seen = [];
        foreach ($raw as $line) {
            $parts = array_map(static fn ($v): string => strtoupper(trim($v)), explode('|', (string) $line));
            if (count($parts) !== 5) {
                throw new InvalidArgumentException('Format --map wajib: BKJB|PURCHASE_ORDER|ALL|PO_PREPAYMENT|1060202.');
            }
            [$company, $process, $category, $role, $code] = $parts;
            if (!in_array($company, ['BKJB', 'MDMF'], true)
                || !isset(self::ROLES[$process]) || !in_array($role, self::ROLES[$process], true)
                || !in_array($category, self::CATEGORIES, true) || !preg_match('/^[0-9A-Z.\-]{3,32}$/', $code)) {
                throw new InvalidArgumentException('PT / process / category / role / COA_CODE tidak diizinkan: '.$line);
            }
            $key = $company.'|'.$process.'|'.$category.'|'.$role;
            if (isset($seen[$key])) {
                throw new InvalidArgumentException('Mapping berulang dalam plan: '.$key);
            }
            $seen[$key] = true;
            $out[] = compact('company', 'process', 'category', 'role', 'code');
        }
        usort($out, static fn ($a, $b): int => strcmp(
            implode('|', array_values($a)), implode('|', array_values($b))));
        return $out;
    }

    private function inspect(array $maps, bool $assetAcknowledged, bool $lock = false): array
    {
        $results = [];
        $blockers = [];
        $warnings = [
            'CLI hanya mengubah template PT pada /finance/mapping-coa; tidak membuat bridge atau jurnal.',
            'Kategori biaya/aset campuran wajib direview per transaksi; nilai debit=kredit saja tidak cukup.',
            'Rekening BANK_CASH/RB_BANK harus memakai Treasury I18C, bukan default bank global.',
        ];
        $counts = [];
        $companies = array_values(array_unique(array_column($maps, 'company')));
        sort($companies, SORT_STRING);
        foreach ($companies as $company) {
            $counts[$company] = [
                'total' => DB::table('finance_v11_company_coas')->where('company_code', $company)->count(),
                'active_postable' => DB::table('finance_v11_company_coas')->where('company_code', $company)
                    ->where('is_active', true)->where('is_postable', true)->where('is_header', false)->count(),
            ];
            $expected = $company === 'BKJB' ? [523, 410] : [475, 362];
            if ($counts[$company]['total'] !== $expected[0]
                || $counts[$company]['active_postable'] !== $expected[1]) {
                $warnings[] = "Jumlah akun {$company} berbeda dari audit operator; periksa import CoA terbaru.";
            }
        }
        $policyBActive = [];
        foreach ($companies as $company) {
            $policyBActive[$company] = DB::table('finance_general_postings')
                ->where('company_code', $company)
                ->where('source_key', 'like', 'PURV2:POLICY_B_V1:%')
                ->whereIn('status', ['DRAFT', 'POSTED'])->exists();
        }
        foreach ($maps as $map) {
            $company = $map['company'];
            $process = $map['process'];
            $role = $map['role'];
            $category = $map['category'];
            $code = $map['code'];
            $issues = [];
            $v11Query = DB::table('finance_v11_company_coas')->where('company_code', $company)
                ->where('code', $code);
            $v11 = ($lock ? $v11Query->lockForUpdate() : $v11Query)->first();
            if (!$v11 || !$v11->is_active || !$v11->is_postable || $v11->is_header) {
                $issues[] = 'COA_NOT_ACTIVE_POSTABLE';
            }
            $semantic = $v11 ? $this->semanticIssues($role, $category, $v11, $assetAcknowledged) : [];
            array_push($issues, ...$semantic);
            $bridged = null;
            if ($v11) {
                $bridgeQuery = DB::table('finance_v11_i10_coa_gl_bridges as b')
                    ->join('finance_chart_of_accounts as l', 'l.id', '=', 'b.legacy_coa_id')
                    ->where('b.company_code', $company)->where('b.v11_coa_id', $v11->id);
                $bridges = ($lock ? $bridgeQuery->lockForUpdate() : $bridgeQuery)
                    ->get(['b.id', 'b.is_active', 'l.id as legacy_id', 'l.code', 'l.name',
                        'l.account_type', 'l.normal_balance', 'l.is_active as legacy_active',
                        'l.is_postable as legacy_postable', 'l.is_header as legacy_header']);
                if ($bridges->count() !== 1) $issues[] = 'GL_BRIDGE_NOT_UNIQUE_OR_MISSING';
                else {
                    $b = $bridges->first();
                    if (!(bool) $b->is_active || !(bool) $b->legacy_active
                        || !(bool) $b->legacy_postable || (bool) $b->legacy_header
                        || $b->code !== $code
                        || strtoupper((string) $b->account_type) !== strtoupper((string) $v11->account_type)
                        || strtoupper((string) $b->normal_balance) !== strtoupper((string) $v11->normal_balance)) {
                        $issues[] = 'GL_BRIDGE_INACTIVE_OR_MISMATCH';
                    } elseif ($this->semanticIssues($role, $category, (object) [
                        'code' => $b->code, 'name' => $b->name,
                        'account_type' => $b->account_type,
                        'normal_balance' => $b->normal_balance,
                    ], $assetAcknowledged) !== []) {
                        $issues[] = 'GL_LEGACY_SEMANTIC_MISMATCH';
                    } else {
                        $bridged = (string) $b->legacy_id;
                        if (mb_strtolower(trim((string) $b->name)) !== mb_strtolower(trim((string) $v11->name))) {
                            $warnings[] = "Nama legacy COA {$company}/{$code} berbeda; review substansi sebelum apply.";
                        }
                    }
                }
            }
            $stored = $category === 'ALL' ? '' : $category;
            $mappingKey = hash('sha256', implode('|', [$company, 'PT', $role, $stored, '']));
            $oldQuery = DB::table('finance_pd_v2_policy_b_maps')
                ->where('mapping_key', $mappingKey)->limit(2);
            $old = ($lock ? $oldQuery->lockForUpdate() : $oldQuery)->get();
            if ($old->count() > 1) $issues[] = 'DUPLICATE_MAPPING_KEY';
            $existing = $old->first();
            if ($existing && ((string) $existing->company_code !== $company
                || (string) $existing->role !== $role
                || (string) $existing->category_code !== $stored
                || (string) ($existing->outlet_id ?? '') !== ''
                || (string) ($existing->treasury_account_id ?? '') !== ''
                || (string) ($existing->payment_method_id ?? '') !== '')) {
                $issues[] = 'EXISTING_KEY_SCOPE_CONFLICT';
            }
            $current = $existing ? (string) $existing->v11_coa_id : null;
            $isChanged = !$existing || !(bool) $existing->is_active
                || $current !== (string) ($v11->id ?? '');
            if ($process === 'PURCHASE_ORDER' && $isChanged && $policyBActive[$company]) {
                $issues[] = 'POLICY_B_DRAFT_OR_POSTED_EXISTS';
            }
            $row = [
                'company' => $company, 'process' => $process, 'category' => $category,
                'role' => $role, 'coa_code' => $code, 'coa_name' => $v11->name ?? null,
                'account_type' => $v11->account_type ?? null,
                'v11_coa_id' => $v11->id ?? null,
                'legacy_coa_id' => $bridged,
                'workbook_sha256' => $v11->workbook_sha256 ?? null,
                'current_revision' => $existing ? (int) $existing->revision : 0,
                'current_coa_id' => $current,
                'current_active' => $existing ? (bool) $existing->is_active : false,
                'decision' => $isChanged ? 'CHANGE' : 'UNCHANGED',
                'status' => $issues === [] ? 'READY' : 'BLOCKED',
                'issues' => array_values(array_unique($issues)),
            ];
            foreach ($row['issues'] as $issue) $blockers[] = $company.'|'.$process.'|'.$category.'|'.$role.':'.$issue;
            $results[] = $row;
        }
        $snapshot = json_encode([
            'contract' => self::CONTRACT, 'mappings' => $results,
            'counts' => $counts, 'policy_b_active' => $policyBActive,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return [
            'contract' => self::CONTRACT, 'mode' => 'READ_ONLY',
            'status' => $blockers === [] ? 'READY' : 'NEEDS_REVIEW',
            'database_writes' => 0, 'plan_id' => hash('sha256', $snapshot),
            'company_counts' => $counts, 'mapping_count' => count($results),
            'mappings' => $results, 'blockers' => $blockers, 'warnings' => $warnings,
            'gp_drafts_created' => 0, 'gl_posted' => 0,
        ];
    }

    private function semanticIssues(string $role, string $category, object $coa, bool $assetAck): array
    {
        $code = strtoupper((string) $coa->code);
        $name = mb_strtolower((string) $coa->name);
        $type = strtoupper((string) $coa->account_type);
        $balance = strtoupper((string) $coa->normal_balance);
        $issues = [];
        if (in_array($role, ['AP_PO', 'RB_AP'], true)) {
            if ($type !== 'LIABILITY' || $balance !== 'CREDIT'
                || !str_starts_with($code, '201')
                || (!str_contains($name, 'hutang') && !str_contains($name, 'utang'))) {
                $issues[] = 'LIABILITY_SEMANTIC_MISMATCH';
            }
        } elseif ($role === 'PO_PREPAYMENT') {
            if ($type !== 'ASSET' || $balance !== 'DEBIT'
                || !in_array($code, ['1060101', '1060102', '1060202'], true)
                || !str_contains($name, 'uang muka')) {
                $issues[] = 'ADVANCE_MUST_BE_UANG_MUKA_NOT_BANK';
            }
        } else {
            if ($category === 'ALL' || $category === 'TRANSPORT_ACCOMMODATION') {
                $issues[] = 'MIXED_COST_REQUIRES_MORE_SPECIFIC_CATEGORY_OR_JOURNAL_REVIEW';
            }
            if ($balance !== 'DEBIT' || !in_array($type,
                ['ASSET', 'EXPENSE', 'OTHER_EXPENSE', 'COGS'], true)
                || preg_match('/(bank|bca|bri|bni|mandiri|kas |uang muka|piutang|hutang|utang)/iu', $name)) {
                $issues[] = 'COST_SEMANTIC_MISMATCH';
            }
            if ($type === 'ASSET') {
                $inventory = str_starts_with($code, '105') && $category === 'PURCHASE';
                $fixed = str_starts_with($code, '111') && $category === 'ASSET';
                if ((!$inventory && !$fixed) || !$assetAck) {
                    $issues[] = 'ASSET_COST_REQUIRES_MATCHED_CATEGORY_AND_ACK';
                }
            }
        }
        return $issues;
    }
}
