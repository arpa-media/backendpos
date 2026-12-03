<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpPdFixV1\ErpPdFlowV2I12Hf02PrepostingReconciliationService;
use App\Services\PurchasingV2\FundRequestV2I12BankGateService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB, Schema};
use InvalidArgumentException;
use Throwable;

/**
 * HF03: read-only remediation design. Neither BankGate nor recon.cli writes.
 * Distinguishes I12 Policy B roles from I14 accounting roles. Always NO_GO.
 */
final class ErpRaV1I11Hf03TreasuryPolicyBDesignCommand extends Command
{
    protected $signature = 'erp-ra:i11-hf03-policy-b-design
        {--company= : BKJB or MDMF}
        {--request= : Existing PRv2 PENGAJUAN ULID}
        {--strict : Return exit 2 while NO_GO}
        {--json : Stable JSON operator output}';

    protected $description = 'READ_ONLY: Treasury remediation, Policy B mapping and single-writer GL design gate.';

    private const TABLES = [
        'pur_v2_requests' => ['id', 'company_code', 'outlet_id', 'mode', 'status', 'category_code'],
        'pur_v2_purchase_orders' => ['id', 'request_id', 'company_code', 'status'],
        'pur_v2_disbursements' => ['id', 'request_id', 'company_code', 'purchase_order_id',
            'status', 'funding_treasury_account_id'],
        'finance_treasury_accounts' => ['id', 'company_code', 'account_type', 'is_active',
            'bank_name', 'account_number', 'finance_coa_id'],
        'finance_pd_v2_policy_b_maps' => ['id', 'company_code', 'outlet_id', 'category_code',
            'treasury_account_id', 'role', 'v11_coa_id', 'is_active', 'revision'],
        'finance_v11_company_coas' => ['id', 'company_code', 'code', 'is_active',
            'is_header', 'is_postable'],
        'finance_v11_i10_coa_gl_bridges' => ['id', 'company_code', 'v11_coa_id',
            'legacy_coa_id', 'is_active'],
        'finance_chart_of_accounts' => ['id', 'code', 'account_type', 'is_active', 'is_postable'],
        'pur_v2_i12_completions' => ['id', 'request_id', 'company_code', 'status'],
        'pur_v2_goods_receipts' => ['request_id'],
        'pur_v2_finance_settlements' => ['request_id'],
    ];

    public function handle(
        FundRequestV2I12BankGateService $bankGate,
        ErpPdFlowV2I12Hf02PrepostingReconciliationService $reconciliation,
    ): int {
        $company = strtoupper(trim((string) $this->option('company')));
        $id = strtoupper(trim((string) $this->option('request')));
        $report = $this->base($company, $id);
        try {
            if (!in_array($company, ['BKJB', 'MDMF'], true)
                || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $id) !== 1) {
                throw new InvalidArgumentException('INVALID_PT_OR_ULID');
            }
            $report = $this->inspect($company, $id, $bankGate, $reconciliation);
        } catch (Throwable $error) {
            // Do not serialize exception messages: SQL, paths, PII or source refs may leak.
            $report['status'] = 'SAFE_STOP';
            $report['error_type'] = class_basename($error);
            $report['next_step'] = 'Periksa scope PT/ULID, schema dan service preposting I12-HF02 di staging.';
        }
        $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES));
        return $report['status'] === 'SAFE_STOP' || (bool) $this->option('strict') ? 2 : 0;
    }

    private function base(string $company, string $id): array
    {
        return [
            'contract' => 'ERP-RA-V1-I11-HF03', 'mode' => 'OPERATOR_CLI_READ_ONLY',
            'company_code' => $company, 'request_id' => $id,
            'database_writes' => 0, 'auto_remediate_treasury' => false,
            'auto_map_coa' => false, 'auto_post_gl' => false,
            'new_permissions' => 0, 'runtime_http_verified' => false,
            'policy_b_approved' => false, 'uat_passed' => false, 'gate' => 'NO_GO',
        ];
    }

    private static function schema(): array
    {
        $missing = [];
        foreach (self::TABLES as $table => $columns) {
            if (!Schema::hasTable($table)) {
                $missing[] = $table;
                continue;
            }
            foreach ($columns as $column) {
                if (!Schema::hasColumn($table, $column)) $missing[] = $table.'.'.$column;
            }
        }
        return $missing;
    }

    private static function uniqueRow(string $table, string $id, string $company): ?object
    {
        $rows = DB::table($table)->where('request_id', $id)->limit(2)->get();
        if ($rows->count() > 1) throw new InvalidArgumentException('DUPLICATE_SOURCE_ROWS');
        $row = $rows->first();
        if ($row && (string) $row->company_code !== $company) {
            throw new InvalidArgumentException('CROSS_PT_SOURCE_ROW');
        }
        return $row;
    }

    private function inspect(
        string $company, string $id,
        FundRequestV2I12BankGateService $bankGate,
        ErpPdFlowV2I12Hf02PrepostingReconciliationService $reconciliation,
    ): array {
        $report = $this->base($company, $id);
        $missing = self::schema();
        if ($missing !== []) return $report + [
            'status' => 'BLOCKED_SCHEMA', 'missing_schema' => $missing,
            'next_step' => 'Lengkapi migrasi resmi existing sesuai urutan, tanpa backfill melalui HF03.',
        ];

        $request = DB::table('pur_v2_requests')->where('id', $id)
            ->where('company_code', $company)->where('mode', 'PENGAJUAN')
            ->first(['id', 'company_code', 'outlet_id', 'status', 'category_code']);
        if (!$request) return $report + [
            'status' => 'NO_REQUEST_IN_SCOPE',
            'next_step' => 'Pastikan request PENGAJUAN dan PT cocok; data PT lain tidak ditampilkan.',
        ];

        $po = self::uniqueRow('pur_v2_purchase_orders', $id, $company);
        $dis = self::uniqueRow('pur_v2_disbursements', $id, $company);
        if (!$po || !$dis || (string) $dis->purchase_order_id !== (string) $po->id) {
            throw new InvalidArgumentException('PO_DISBURSEMENT_CHAIN_INVALID');
        }
        $bankId = trim((string) ($dis->funding_treasury_account_id ?? ''));
        $bank = $bankId === '' ? null : DB::table('finance_treasury_accounts')
            ->where('id', $bankId)->where('company_code', $company)
            ->first(['account_type', 'is_active', 'bank_name', 'account_number', 'finance_coa_id']);
        $identity = [
            'record_in_pt' => $bank !== null,
            'bank_type' => $bank !== null && (string) $bank->account_type === 'BANK',
            'active' => $bank !== null && (bool) $bank->is_active,
            'bank_name_present' => $bank !== null && trim((string) $bank->bank_name) !== '',
            'account_number_present' => $bank !== null && trim((string) $bank->account_number) !== '',
            'legacy_coa_link_present' => $bank !== null && trim((string) $bank->finance_coa_id) !== '',
        ];
        $gate = $bankGate->inspect($company, $bankId);
        $outlet = trim((string) ($request->outlet_id ?? ''));
        $scope = $outlet === '' ? null : $outlet;
        $roles = [
            'AP_PO' => ['category' => '', 'treasury' => ''],
            'PO_COST_OR_ASSET' => ['category' => (string) $request->category_code, 'treasury' => ''],
            'BANK_CASH' => ['category' => '', 'treasury' => $bankId],
        ];
        $policyMaps = [];
        foreach ($roles as $role => $descriptor) {
            $policyMaps[$role] = $this->policyMap($company, $scope, $role,
                $descriptor['category'], $descriptor['treasury'], $bank);
        }
        $completion = DB::table('pur_v2_i12_completions')->where('request_id', $id)
            ->where('company_code', $company)->limit(2)->get(['id', 'status']);
        if ($completion->count() > 1) throw new InvalidArgumentException('DUPLICATE_I12_COMPLETION');
        $canonicalGr = DB::table('pur_v2_goods_receipts')->where('request_id', $id)->exists();
        $legacySettlement = DB::table('pur_v2_finance_settlements')->where('request_id', $id)->exists();
        $completionModel = 'NO_COMPLETION';
        if ($completion->isNotEmpty() && !$canonicalGr && !$legacySettlement) {
            $completionModel = 'I12_ACCEPTANCE_ONLY';
        } elseif ($completion->isNotEmpty() && ($canonicalGr || $legacySettlement)) {
            $completionModel = 'DUAL_COMPLETION_CONFLICT';
        } elseif ($canonicalGr || $legacySettlement) {
            $completionModel = 'CANONICAL_GR_SETTLEMENT';
        }

        // I12-HF02 CLI audit checks GP/GL lineage and duplicate-candidate references.
        // No HTTP identity is simulated and no permission/grant is implied.
        $preposting = $reconciliation->cli($company, $id);
        $issues = (array) ($preposting['blocking_codes'] ?? []);
        $gpCandidates = (array) ($preposting['gp_candidates'] ?? []);
        $source = app_path('Services/PurchasingV2/ErpPdFlowV2I12SettlementService.php');
        $policyText = is_file($source) ? (string) file_get_contents($source) : '';
        $hardHold = str_contains($policyText, "'approved'=>false")
            && str_contains($policyText, 'POLICY_B_TARGET_PENDING');

        $missingIdentity = array_keys(array_filter($identity,
            static fn (bool $value): bool => !$value));
        $mappingBlockers = [];
        foreach ($policyMaps as $role => $row) {
            if ($row['status'] !== 'VALIDATED_SAME_CODE_BRIDGE') $mappingBlockers[] = $role;
        }
        $report['status'] = 'BLOCKED_MASTER_AND_POLICY';
        $report['request_status'] = (string) $request->status;
        $report['scope'] = ['type' => $scope === null ? 'PT' : 'OUTLET',
            'company_code' => $company, 'category_code' => (string) $request->category_code];
        $report['po_and_disbursement'] = ['po_status' => (string) $po->status,
            'transfer_status' => (string) $dis->status, 'same_pt_and_po' => true];
        $report['treasury'] = [
            'source_id' => $bankId !== '' ? $bankId : null,
            'identity_flags_only' => $identity,
            'missing_fields' => $missingIdentity,
            'canonical_bank_gate' => $gate['ready'] ? 'PASS' : 'BLOCKED',
            'gate_reason' => $gate['ready'] ? null : ($gate['reason'] ?? 'BANK_NOT_READY'),
            'remediation' => 'Finance authorized operator: verifikasi bukti rekening asli, lengkapi master Treasury dan canonical BANK crosswalk lewat UI berizin; re-run I12 BankGate.',
        ];
        $report['mapping_layers'] = [
            'policy_b_table' => 'finance_pd_v2_policy_b_maps',
            'policy_b_roles' => $policyMaps,
            'policy_b_roles_blocked' => $mappingBlockers,
            'i14_table_separate' => 'finance_v11_i14_account_maps',
            'i14_roles_not_substitutes' => ['ADVANCE_ASSET', 'BANK_CASH', 'REALIZED_EXPENSE'],
            'cross_code_review_is_signoff' => false,
        ];
        $report['single_writer'] = [
            'completion_model' => $completionModel,
            'i12_completion_status' => $completion->first()?->status,
            'i12_posting_intents' => $preposting['i12_intents'] ?? [],
            'existing_gp_candidate_count' => count($gpCandidates),
            'i14_event_count' => count((array) ($preposting['i14_events'] ?? [])),
            'reconciliation_blocking_codes' => array_slice($issues, 0, 60),
            'reconciliation_truncated' => count($issues) > 60,
            'source_approved_false_hold_present' => $hardHold,
            'legacy_i14_requires_canonical_gr' => true,
            'i26_existing_advance_requires_funds_released' => true,
        ];
        $report['proposed_policy_b_bridge'] = [
            'state' => 'DESIGN_ONLY_NEEDS_ACCOUNTING_SIGNOFF',
            'target' => 'PROPOSED_PO_ACCRUAL_V1',
            'recognition' => 'PO_COST_OR_ASSET debit / AP_PO credit only after verified recognition evidence and cutoff; PO issuance alone is insufficient.',
            'payment' => 'AP_PO debit / BANK_CASH credit only after reconciling released bank proof; never also post I14 ADVANCE for same money.',
            'gr_and_tax' => 'I12 acceptance is not canonical legacy GR; require explicit tax, discount, variance, AP reconciliation and single-writer policy.',
            'required_approvals' => ['FINANCE_CONTROLLER_PER_PT', 'ACCOUNTING_CUTOFF_AND_TAX',
                'TECHNICAL_OWNER_IDEMPOTENCY', 'INDEPENDENT_GP_GL_PARITY'],
            'stage_allowed' => false, 'post_allowed' => false,
        ];
        $report['blockers_and_holds'] = array_values(array_unique(array_merge(
            $missingIdentity === [] ? [] : ['TREASURY_SOURCE_IDENTITY'],
            $gate['ready'] ? [] : ['CANONICAL_BANK_GATE'],
            $mappingBlockers === [] ? [] : ['POLICY_B_ROLE_MAPPINGS'],
            $completionModel === 'I12_ACCEPTANCE_ONLY' ? [] : ['COMPLETION_MODEL_CONFLICT'],
            $gpCandidates === [] ? [] : ['GP_GL_DUPLICATION_REVIEW'],
            ['POLICY_B_SIGNOFF', 'I12_TO_I14_SINGLE_WRITER_BRIDGE', 'HTTP_NEGATIVE_UAT'],
        )));
        $report['next_step'] = 'Ikuti DESIGN_POLICY_B.md, perbaiki master lewat proses berizin terpisah; jangan mengubah status PR, membuat GR sintetis atau stage/post GP/GL.';
        return $report;
    }

    private function policyMap(
        string $company, ?string $outlet, string $role, string $category,
        string $treasuryId, ?object $bank,
    ): array {
        $query = DB::table('finance_pd_v2_policy_b_maps')->where('company_code', $company)
            ->where('role', $role)->where('category_code', $category)
            ->where('treasury_account_id', $treasuryId)->where('is_active', true);
        $rows = collect();
        $scope = 'PT';
        if ($outlet !== null) {
            $rows = (clone $query)->where('outlet_id', $outlet)->limit(3)->get();
            if ($rows->isNotEmpty()) $scope = 'OUTLET';
        }
        if ($rows->isEmpty()) $rows = (clone $query)->whereNull('outlet_id')->limit(3)->get();
        $result = ['role' => $role, 'scope' => $rows->isEmpty() ? null : $scope,
            'category_code' => $category, 'status' => 'MISSING', 'v11_coa_code' => null];
        if ($rows->count() > 1) {
            $result['status'] = 'DUPLICATE_ACTIVE_MAPPING';
            return $result;
        }
        $map = $rows->first();
        if (!$map) return $result;
        $v11 = DB::table('finance_v11_company_coas')->where('id', $map->v11_coa_id)
            ->where('company_code', $company)->first(['id', 'code', 'is_active', 'is_header', 'is_postable']);
        $result['revision'] = (int) $map->revision;
        if (!$v11 || !(bool) $v11->is_active || (bool) $v11->is_header || !(bool) $v11->is_postable) {
            $result['status'] = 'V11_COA_NOT_POSTABLE_OR_WRONG_PT';
            return $result;
        }
        $bridgeRows = DB::table('finance_v11_i10_coa_gl_bridges')
            ->where('company_code', $company)->where('v11_coa_id', $v11->id)
            ->where('is_active', true)->limit(3)->get(['legacy_coa_id']);
        if ($bridgeRows->count() !== 1) {
            $result['status'] = $bridgeRows->isEmpty() ? 'NO_ACTIVE_GL_BRIDGE' : 'AMBIGUOUS_GL_BRIDGE';
            return $result;
        }
        $legacy = DB::table('finance_chart_of_accounts')
            ->where('id', $bridgeRows->first()->legacy_coa_id)
            ->first(['id', 'code', 'account_type', 'is_active', 'is_postable']);
        if (!$legacy || !(bool) $legacy->is_active || !(bool) $legacy->is_postable) {
            $result['status'] = 'LEGACY_GL_COA_NOT_POSTABLE';
            return $result;
        }
        if ((string) $v11->code !== (string) $legacy->code) {
            $result['status'] = 'CROSS_CODE_BRIDGE_POLICY_REVIEW_REQUIRED';
            return $result;
        }
        $allowed = ['AP_PO' => ['LIABILITY'], 'PO_COST_OR_ASSET' => ['ASSET', 'EXPENSE', 'OTHER_EXPENSE'],
            'BANK_CASH' => ['ASSET']];
        if (!in_array((string) $legacy->account_type, $allowed[$role], true)) {
            $result['status'] = 'ACCOUNT_PURPOSE_MISMATCH';
            return $result;
        }
        if ($role === 'BANK_CASH' && (!$bank || $treasuryId === ''
            || (string) $bank->finance_coa_id !== (string) $legacy->id)) {
            $result['status'] = 'BANK_TREASURY_LEGACY_COA_MISMATCH';
            return $result;
        }
        $result['status'] = 'VALIDATED_SAME_CODE_BRIDGE';
        $result['v11_coa_code'] = (string) $v11->code;
        return $result;
    }
}
