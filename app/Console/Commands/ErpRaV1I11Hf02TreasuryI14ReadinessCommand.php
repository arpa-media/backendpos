<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpPdFixV1\I24PostingAuditService;
use App\Services\ErpPdFixV1\I26AdvanceHandoffService;
use App\Services\PurchasingV2\FundRequestV2I12BankGateService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB, Schema};
use InvalidArgumentException;
use Throwable;

/**
 * ERP-RA I11-HF02: read-only, company-scoped I14 mapping and Treasury readiness.
 * Mapping readiness is NOT authority to release funds, stage GP or post GL.
 * Previous I11/HF01 commands and all financial records are untouched.
 */
final class ErpRaV1I11Hf02TreasuryI14ReadinessCommand extends Command
{
    protected $signature = 'erp-ra:i11-hf02-readiness
        {--company= : BKJB atau MDMF}
        {--request= : ULID PRv2 PENGAJUAN}
        {--strict : Exit 2 selama policy masih NO_GO}
        {--json : JSON machine-readable}';

    protected $description = 'READ_ONLY: cek master Treasury, I14 role mappings, I12 policy hold dan risiko dual GP/GL per PRv2.';

    private const REQUIRED_TABLES = [
        'pur_v2_requests', 'pur_v2_purchase_orders', 'pur_v2_disbursements',
        'finance_treasury_accounts', 'finance_chart_of_accounts',
        'finance_v11_company_coas', 'finance_v11_i10_coa_gl_bridges',
        'finance_v11_i14_account_maps', 'finance_v11_i14_events',
        'finance_general_postings', 'pur_v2_i12_completions',
        'pur_v2_i12_posting_intents', 'pur_v2_goods_receipts',
        'pur_v2_finance_settlements', 'pur_v2_tax_reviews',
    ];

    public function handle(
        FundRequestV2I12BankGateService $bankGate,
        I24PostingAuditService $i24,
        I26AdvanceHandoffService $i26,
    ): int {
        $report = $this->base('', '');
        $report['status'] = 'SAFE_STOP';
        try {
            $company = strtoupper(trim((string) $this->option('company')));
            $id = strtoupper(trim((string) $this->option('request')));
            if (!in_array($company, ['BKJB', 'MDMF'], true)
                || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $id)) {
                throw new InvalidArgumentException('Perlu scope BKJB/MDMF dan request ULID yang valid.');
            }
            $report = $this->inspectRequest($company, $id, $bankGate, $i24, $i26);
        } catch (Throwable $error) {
            // Never expose SQL, bank numbers, private paths or user identities.
            $report['error_type'] = class_basename($error);
            $report['next_step'] = 'Periksa schema, service I12/I14 dan opsi ULID/PT, jangan menjalankan posting.';
        }
        $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES));
        return $report['status'] === 'SAFE_STOP'
            || ($this->option('strict') && $report['gate'] !== 'GO') ? 2 : 0;
    }

    private function base(string $company, string $id): array
    {
        return [
            'contract' => 'ERP-RA-V1-I11-HF02', 'mode' => 'READ_ONLY',
            'company_code' => $company, 'request_id' => $id,
            'database_writes' => 0, 'modified' => 0, 'new_permissions' => 0,
            'auto_map' => false, 'auto_post_gl' => false,
            'runtime_http_verified' => false, 'uat_passed' => false, 'gate' => 'NO_GO',
        ];
    }

    private function inspectRequest(
        string $company, string $id,
        FundRequestV2I12BankGateService $bankGate,
        I24PostingAuditService $i24,
        I26AdvanceHandoffService $i26,
    ): array {
        $result = $this->base($company, $id);
        $missing = array_values(array_filter(self::REQUIRED_TABLES,
            static fn (string $table): bool => !Schema::hasTable($table)));
        if ($missing !== []) return $result + ['status' => 'BLOCKED_SCHEMA',
            'missing_tables' => $missing,
            'next_step' => 'Cek migrasi existing; command ini tidak melakukan migrasi.'];

        $request = DB::table('pur_v2_requests')->where('id', $id)
            ->where('company_code', $company)->where('mode', 'PENGAJUAN')
            ->first(['id', 'company_code', 'outlet_id', 'status', 'category_code']);
        if (!$request) return $result + ['status' => 'NO_REQUEST_IN_SCOPE',
            'next_step' => 'Periksa ID, mode PENGAJUAN dan PT; cross-PT tidak diekspos.'];

        $outlet = trim((string) ($request->outlet_id ?? ''));
        $po = DB::table('pur_v2_purchase_orders')->where('request_id', $id)
            ->first(['id', 'company_code', 'status']);
        $disb = DB::table('pur_v2_disbursements')->where('request_id', $id)
            ->first(['id', 'company_code', 'purchase_order_id', 'status',
                'funding_treasury_account_id', 'bank_transfer_reference']);
        $bankId = $disb ? (string) $disb->funding_treasury_account_id : '';
        $source = $bankId !== '' ? DB::table('finance_treasury_accounts')
            ->where('id', $bankId)->where('company_code', $company)
            ->first(['id', 'company_code', 'account_type', 'is_active', 'bank_name',
                'account_number', 'finance_coa_id']) : null;

        $checks = [];
        $add = static function (string $code, string $status, string $detail) use (&$checks): void {
            $checks[] = ['code' => $code, 'status' => $status, 'note' => $detail];
        };
        $released = $po && $disb && (string) $po->status === 'RELEASED'
            && (string) $disb->status === 'RELEASED'
            && (string) $po->company_code === $company
            && (string) $disb->company_code === $company
            && (string) $disb->purchase_order_id === (string) $po->id;
        $add('PO_RELEASED_PT_CHAIN', $released ? 'PASS' : 'BLOCKED',
            'PO/disbursement harus RELEASED, berada dalam PT yang sama dan memakai PO id yang sama.');

        $identity = [
            'record_in_pt' => $source !== null,
            'bank_type' => $source && (string) $source->account_type === 'BANK',
            'active' => $source && (bool) $source->is_active,
            'bank_name_present' => $source && trim((string) $source->bank_name) !== '',
            'account_number_present' => $source && trim((string) $source->account_number) !== '',
            'legacy_coa_id_present' => $source && trim((string) $source->finance_coa_id) !== '',
        ];
        // Flags only; bank_name and account_number are NEVER returned or logged.
        $identityOk = !in_array(false, $identity, true);
        $add('TREASURY_MASTER_IDENTITY', $identityOk ? 'PASS' : 'BLOCKED',
            'Rekening sumber harus BANK aktif, PT benar, nama bank, nomor rekening dan legacy CoA terisi.');
        $bankState = $bankGate->inspect($company, $bankId);
        $add('I12_BANK_GATE', $bankState['ready'] ? 'PASS' : 'BLOCKED',
            'Approved canonical BANK crosswalk dan 1:1 Treasury diperlukan.');

        $bankLegacyId = $source ? (string) $source->finance_coa_id : '';
        $roles = ['ADVANCE_ASSET', 'BANK_CASH'];
        $tax = DB::table('pur_v2_tax_reviews')->where('request_id', $id)
            ->first(['status', 'ppn_amount']);
        $roles[] = (string) $request->category_code === 'ASSET' ? 'REALIZED_ASSET' : 'REALIZED_EXPENSE';
        if ($tax && $this->nonzero((string) $tax->ppn_amount)) $roles[] = 'VAT_INPUT';
        $mapping = [];
        foreach (array_unique($roles) as $role) {
            $mapping[$role] = $this->roleMap($company, $outlet, $role, $bankId, $bankLegacyId);
            $add('I14_MAP_'.$role, $mapping[$role]['status'] === 'READY' ? 'PASS' : 'BLOCKED',
                $mapping[$role]['status'] === 'READY'
                    ? 'CoA V11 postable, bridge GL aktif/kode sama; BANK_CASH cocok dengan Treasury.'
                    : 'Review Finance Posting V11 mapping '.$role.': '.$mapping[$role]['status']);
        }

        $duplicateStatus = 'NOT_CHECKED';
        if ($disb && (string) $disb->status === 'RELEASED') {
            try {
                $i26->assertNoTreasuryDuplicate($disb);
                $duplicateStatus = 'NO_TREASURY_REFERENCE_DUPLICATE';
            } catch (Throwable $ignored) {
                $duplicateStatus = 'BLOCKED_TREASURY_REFERENCE_OR_SCHEMA';
            }
        }
        $add('TREASURY_REFERENCE_DUPLICATE',
            $duplicateStatus === 'NO_TREASURY_REFERENCE_DUPLICATE' ? 'PASS' : 'REVIEW_REQUIRED',
            'Tidak boleh ada Bank Out lain untuk referensi yang sama; audit tanpa mencetak referensi.');

        $completion = DB::table('pur_v2_i12_completions')->where('request_id', $id)
            ->first(['id', 'company_code', 'status', 'locked_snapshot_sha256']);
        $gr = DB::table('pur_v2_goods_receipts')->where('request_id', $id)->exists();
        $settlement = DB::table('pur_v2_finance_settlements')->where('request_id', $id)->exists();
        // ERP_RA_I11_HF02_HF01_PHP_TERNARY_FIX: explicit branches, PHP 8+ safe.
        $completionModel = 'NO_COMPLETION';
        if ($completion && !$gr && !$settlement) {
            $completionModel = 'I12_ACCEPTANCE_ONLY';
        } elseif ($completion && ($gr || $settlement)) {
            $completionModel = 'DUAL_COMPLETION_CONFLICT';
        } elseif ($gr || $settlement) {
            $completionModel = 'CANONICAL_GR_SETTLEMENT';
        }
        $add('COMPLETION_MODEL_SINGLE_WRITER',
            $completionModel === 'I12_ACCEPTANCE_ONLY' ? 'PASS' : 'BLOCKED',
            'PR ini harus hanya memiliki completion I12; kombinasi GR legacy perlu audit konflik, bukan backfill.');
        $intentRows = DB::table('pur_v2_i12_posting_intents')->where('request_id', $id)
            ->orderBy('leg_code')->limit(11)
            ->get(['completion_id', 'company_code', 'leg_code', 'status',
                'general_posting_id', 'snapshot_sha256']);
        $intentOk = $completion && (string) $completion->company_code === $company
            && (string) $completion->status === 'COMPLETED'
            && (string) $request->status === 'GR_COMPLETED'
            && $intentRows->count() > 0 && $intentRows->count() <= 10;
        $intents = [];
        foreach ($intentRows as $row) {
            $intents[] = ['leg' => (string) $row->leg_code, 'status' => (string) $row->status,
                'gp_linked' => $row->general_posting_id !== null];
            if (!$completion || (string) $row->completion_id !== (string) $completion->id
                || (string) $row->company_code !== $company
                || !hash_equals((string) $completion->locked_snapshot_sha256,
                    (string) $row->snapshot_sha256)) $intentOk = false;
        }
        $add('I12_COMPLETION_AND_INTENTS', $intentOk ? 'PASS' : 'BLOCKED',
            'I12 completion dan intents harus satu PT/snapshot; posting GL tetap memerlukan policy terpisah.');

        $i14Events = DB::table('finance_v11_i14_events')
            ->where('request_id', $id)->limit(21)
            ->get(['stage', 'status', 'company_code', 'general_posting_id']);
        $add('I14_EVENTS_COMPANY_SCOPE', $i14Events->every(static fn ($row): bool =>
            (string) $row->company_code === $company) ? 'PASS' : 'BLOCKED',
            'Event I14 pada request ini tidak boleh tercatat di PT lain.');
        $gpRows = DB::table('finance_general_postings')
            ->where('company_code', $company)
            ->where(static function ($query) use ($id): void {
                $query->where('source_key', 'like', 'PURV2:I14:'.$id.':%')
                    ->orWhere('source_key', 'like', 'ERP-PD-V2:I12:'.$id.':%');
            })->limit(21)->get(['source_key', 'status']);
        $overLimit = $i14Events->count() > 20 || $gpRows->count() > 20;
        $hasExistingGp = $i14Events->isNotEmpty() || $gpRows->isNotEmpty()
            || $intentRows->contains(static fn ($row): bool => $row->general_posting_id !== null);
        $add('I12_I14_GP_NON_DUPLICATION', $overLimit ? 'BLOCKED' : ($hasExistingGp ? 'REVIEW_REQUIRED' : 'PASS'),
            'Jika GP/GL I14 atau I12 sudah ada, audit lineage/duplikasi sebelum membuat draft baru.');
        $add('I26_ADVANCE_STATUS_GATE', (string) $request->status === 'FUNDS_RELEASED'
            ? 'PENDING_PREVIEW' : 'BLOCKED_BY_LIFECYCLE',
            'I26 existing hanya membuka ADVANCE saat request FUNDS_RELEASED; GR_COMPLETED tidak boleh dilewati dengan bypass.');
        $add('I14_REALIZATION_CANONICAL_GR', $gr && $settlement
            ? 'PENDING_LEDGER_REVIEW' : 'BLOCKED_BY_LIFECYCLE',
            'I14 REALIZATION canonical memerlukan goods_receipt/settlement; completion I12 saja bukan GR legacy.');

        // I12 still returns approved=false, Policy B TARGET_PENDING. No automatic source mutation.
        $policySource = app_path('Services/PurchasingV2/ErpPdFlowV2I12SettlementService.php');
        $policyText = is_file($policySource) ? (string) file_get_contents($policySource) : '';
        $policyMarker = str_contains($policyText, "'accounting_model'=>'POLICY_B_TARGET_PENDING'")
            && str_contains($policyText, "'approved'=>false");
        $add('I12_POLICY_SOURCE_CONTRACT', $policyMarker ? 'PASS' : 'REVIEW_REQUIRED',
            'Source I12 Policy B berubah/tidak dikenali; tetap NO_GO dan lakukan review kode.');
        $add('I12_POLICY_B_SIGNOFF', 'POLICY_HOLD',
            'Policy B masih target, bukan authorization posting; sign-off, GL parity dan guard tidak boleh dipintas.');

        $policyBMaps = ['table_present' => Schema::hasTable('finance_pd_v2_policy_b_maps')];
        if ($policyBMaps['table_present']) {
            $rows = DB::table('finance_pd_v2_policy_b_maps')->where('company_code', $company)
                ->where('is_active', true)->limit(51)->get(['role']);
            $policyBMaps['active_map_count_at_most_50'] = min(50, $rows->count());
            $policyBMaps['truncated'] = $rows->count() > 50;
            $policyBMaps['note'] = 'Keberadaan policy B map bukan sign-off accounting policy.';
        }

        $i24Result = $i24->run($company, $id, 1);
        $i24Mapping = [];
        foreach (($i24Result['records'] ?? []) as $record) {
            if ((string) ($record['request_id'] ?? '') === $id) {
                $i24Mapping = (array) ($record['mapping'] ?? []);
                break;
            }
        }
        $i24Findings = [];
        foreach (($i24Result['findings'] ?? []) as $finding) {
            if (($finding['request_id'] ?? null) !== null
                && (string) $finding['request_id'] !== $id) continue;
            $i24Findings[] = ['code' => (string) ($finding['code'] ?? 'UNKNOWN'),
                'severity' => (string) ($finding['severity'] ?? 'UNKNOWN')];
        }
        $i24Status = (string) ($i24Result['status'] ?? 'REVIEW_REQUIRED');
        $add('I24_ACCOUNTING_AUDIT', $i24Status === 'NO_DRIFT_IN_SAMPLED_ROWS' ? 'PASS' : 'REVIEW_REQUIRED',
            'I24 warnings dan blockers tetap ada; jangan samakan mapping master READY dengan ledger READY.');

        $mappingReady = collect($mapping)->every(static fn (array $row): bool => $row['status'] === 'READY');
        $masterReady = $released && $identityOk && (bool) $bankState['ready'] && $mappingReady
            && $duplicateStatus === 'NO_TREASURY_REFERENCE_DUPLICATE';
        return $result + [
            'status' => $masterReady ? 'MASTER_READY_POLICY_HOLD' : 'BLOCKED_MASTER_AND_POLICY',
            'request_status' => (string) $request->status,
            'scope' => ['type' => $outlet !== '' ? 'OUTLET' : 'PT',
                'company_code' => $company, 'category_code' => (string) $request->category_code],
            'treasury_source_id' => $bankId !== '' ? $bankId : null,
            'treasury_identity_flags' => $identity,
            'bank_gate' => ['status' => $bankState['ready'] ? 'READY' : 'BLOCKED',
                'reason' => $bankState['ready'] ? null : (string) $bankState['reason']],
            'i14_role_mappings' => $mapping,
            'i14_mapping_scope' => 'finance_v11_i14_account_maps (separate from Treasury canonical crosswalk)',
            'treasury_reference_duplicate' => $duplicateStatus,
            'completion_model' => $completionModel,
            'i12_intents' => $intents,
            'policy_b' => ['state' => 'POLICY_HOLD',
                'source_hard_hold_marker_present' => $policyMarker, 'optional_maps' => $policyBMaps],
            'i14_existing_stages' => $i14Events->map(static fn ($row): array =>
                ['stage' => (string) $row->stage, 'status' => (string) $row->status,
                    'gp_linked' => $row->general_posting_id !== null])->all(),
            'gp_source_records_count' => $gpRows->count(),
            'gp_source_scan_truncated' => $gpRows->count() > 20,
            'i24_status' => $i24Status, 'i24_mapping' => $i24Mapping,
            'i24_findings' => $i24Findings,
            'checks' => $checks,
            'blockers_and_holds' => array_values(array_map(static fn (array $row): string => $row['code'],
                array_filter($checks, static fn (array $row): bool => $row['status'] !== 'PASS'))),
            'next_step' => 'Finance lengkapi identitas rekening asli dan mapping CoA berizin, audit crosswalk GP/GL dan sign-off Policy B; jangan stage/post GL dari command ini.',
        ];
    }

    /** Active I14 mapping rules mirror I14 mapping() with conservative duplicate detection. */
    private function roleMap(string $company, string $outlet, string $role,
        string $bankId, string $bankLegacyId): array
    {
        $treasuryId = $role === 'BANK_CASH' ? $bankId : '';
        $base = ['role' => $role, 'status' => 'MISSING_I14_ROLE_MAPPING',
            'scope' => null, 'v11_coa_code' => null];
        if ($role === 'BANK_CASH' && $bankId === '') {
            return array_replace($base, ['status' => 'TREASURY_SOURCE_ID_MISSING']);
        }
        $rows = DB::table('finance_v11_i14_account_maps')
            ->where('company_code', $company)->where('role', $role)
            ->where('treasury_account_id', $treasuryId)->where('is_active', true)
            ->where(static function ($query) use ($outlet): void {
                $query->whereNull('outlet_id');
                if ($outlet !== '') $query->orWhere('outlet_id', $outlet);
            })->limit(51)->get(['outlet_id', 'v11_coa_id']);
        if ($rows->count() > 50) return array_replace($base, ['status' => 'MAPPING_SCAN_LIMIT']);
        $specific = $outlet === '' ? collect() : $rows->filter(static fn ($row): bool =>
            (string) $row->outlet_id === $outlet);
        $selected = $specific->isNotEmpty() ? $specific : $rows->filter(static fn ($row): bool =>
            $row->outlet_id === null);
        if ($selected->count() > 1) return array_replace($base, ['status' => 'AMBIGUOUS_ACTIVE_MAPPING']);
        $map = $selected->first();
        if (!$map) return $base;
        $scope = $specific->isNotEmpty() ? 'OUTLET' : 'PT';

        $coa = DB::table('finance_v11_company_coas')
            ->where('id', (string) $map->v11_coa_id)->where('company_code', $company)
            ->first(['id', 'code', 'account_type', 'is_active', 'is_postable', 'is_header']);
        $details = ['scope' => $scope, 'v11_coa_code' => $coa?->code];
        if (!$coa || !$coa->is_active || !$coa->is_postable || $coa->is_header) {
            return array_replace($base, $details, ['status' => 'I14_V11_COA_INACTIVE_OR_WRONG_PT']);
        }
        $bridges = DB::table('finance_v11_i10_coa_gl_bridges')
            ->where('company_code', $company)->where('v11_coa_id', (string) $coa->id)
            ->where('is_active', true)->limit(3)->get(['legacy_coa_id']);
        if ($bridges->count() !== 1) {
            return array_replace($base, $details, ['status' => 'I14_BRIDGE_NOT_UNIQUE_OR_MISSING']);
        }
        $legacy = DB::table('finance_chart_of_accounts')
            ->where('id', (string) $bridges->first()->legacy_coa_id)
            ->first(['id', 'code', 'account_type', 'is_active', 'is_postable']);
        if (!$legacy || !$legacy->is_active || !$legacy->is_postable
            || (string) $legacy->code !== (string) $coa->code) {
            return array_replace($base, $details, ['status' => 'I14_LEGACY_BRIDGE_INVALID_OR_CROSS_CODE']);
        }
        $expectedTypes = in_array($role, ['ADVANCE_ASSET', 'BANK_CASH', 'REALIZED_ASSET', 'VAT_INPUT'], true)
            ? ['ASSET'] : ['EXPENSE', 'OTHER_EXPENSE'];
        if (!in_array((string) $legacy->account_type, $expectedTypes, true)
            || !in_array((string) $coa->account_type, $expectedTypes, true)) {
            return array_replace($base, $details, ['status' => 'I14_COA_ACCOUNT_TYPE_MISMATCH']);
        }
        if ($role === 'BANK_CASH' && (string) $legacy->id !== $bankLegacyId) {
            return array_replace($base, $details, ['status' => 'I14_TREASURY_LEGACY_COA_MISMATCH']);
        }
        return array_replace($base, $details, ['status' => 'READY']);
    }

    private function nonzero(string $amount): bool
    {
        if (!preg_match('/^\d{1,16}(?:\.\d{1,2})?$/D', $amount)) return true;
        return (float) $amount > 0;
    }
}
