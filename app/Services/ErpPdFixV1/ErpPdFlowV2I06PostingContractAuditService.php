<?php

declare(strict_types=1);

namespace App\Services\ErpPdFixV1;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * I06 is strictly read-only. It does not approve accounting policy or activate
 * migrations, staging, posting, reversals, or global permissions.
 */
final class ErpPdFlowV2I06PostingContractAuditService
{
    public const CONTRACT = 'ERP-PD-FLOW-V2-I06';
    public const POLICY_VERSION = 'PROPOSED_PO_ACCRUAL_V1';
    private const I14_BASELINE_SHA256 = 'b286ee706946489932d1d35eabc96685d4d4c147a4d9441087687150e044af26';

    private const REQUIRED = [
        'pur_v2_requests' => ['id', 'request_number', 'mode', 'status', 'company_code', 'outlet_id', 'category_code', 'currency'],
        'pur_v2_purchase_orders' => ['id', 'request_id', 'company_code', 'status', 'estimated_total', 'currency', 'issued_at'],
        'pur_v2_ap_liabilities' => ['id', 'request_id', 'purchase_order_id', 'company_code', 'provisional_amount', 'gl_posting_status'],
        'pur_v2_disbursements' => ['id', 'request_id', 'purchase_order_id', 'company_code', 'status', 'amount', 'funding_treasury_account_id', 'bank_transfer_reference', 'proof_sha256', 'release_event_id', 'proof_storage_path', 'proof_mime_type', 'proof_size_bytes'],
        'pur_v2_finance_reviews' => ['id', 'decision', 'funding_treasury_account_id'],
        'pur_v2_request_events' => ['id', 'request_id', 'action_code'],
        'pur_v2_realizations' => ['id', 'request_id', 'actual_total', 'classification'],
        'pur_v2_tax_reviews' => ['request_id', 'status', 'ppn_amount', 'pph_amount'],
        'pur_v2_goods_receipts' => ['id', 'request_id', 'status', 'actual_total', 'company_code'],
        'pur_v2_finance_settlements' => ['id', 'request_id', 'company_code', 'status'],
        'pur_v2_settlement_legs' => ['id', 'settlement_id', 'general_posting_id'],
        'finance_v11_i14_events' => ['id', 'request_id', 'stage', 'status', 'company_code', 'general_posting_id', 'amount', 'bank_reference'],
        'finance_v11_i14_account_maps' => ['company_code', 'outlet_id', 'role', 'treasury_account_id', 'v11_coa_id', 'is_active'],
        'finance_v11_company_coas' => ['id', 'company_code', 'code', 'is_active', 'is_postable', 'is_header'],
        'finance_v11_i10_coa_gl_bridges' => ['v11_coa_id', 'legacy_coa_id', 'company_code', 'is_active'],
        'finance_chart_of_accounts' => ['id', 'code', 'account_type', 'is_active', 'is_postable'],
        'finance_treasury_accounts' => ['id', 'company_code', 'finance_coa_id', 'account_type', 'is_active'],
        'finance_treasury_transactions' => ['company_code', 'reference_number', 'transaction_type', 'status'],
        'finance_general_postings' => ['id', 'source_key', 'company_code', 'reference_no', 'status'],
    ];

    private static function find(array &$findings, string $code, string $severity, string $explanation, string $next): void
    {
        $findings[] = ['code' => $code, 'severity' => $severity, 'explanation' => $explanation, 'next_step' => $next];
    }

    private function schema(): array
    {
        $missing = [];
        foreach (self::REQUIRED as $table => $columns) {
            if (!Schema::hasTable($table)) {
                $missing[$table] = ['TABLE_MISSING'];
                continue;
            }
            foreach ($columns as $column) {
                if (!Schema::hasColumn($table, $column)) $missing[$table][] = $column;
            }
        }
        return ['required_checked' => count(self::REQUIRED), 'missing_required' => $missing,
            'live_schema_verified' => $missing === []];
    }

    private static function baseline(): array
    {
        return [
            'PO_COMMITMENT' => 'I14 NON_LEDGER; PO issued does not produce a GL debit/credit.',
            'ADVANCE' => 'At bank release, Dr ADVANCE_ASSET / Cr BANK_CASH (I14 stage DRAFT only).',
            'REALIZATION' => 'After final GR, Dr REALIZED_EXPENSE/ASSET + VAT_INPUT / Cr ADVANCE_ASSET.',
        ];
    }

    private static function gate(): array
    {
        return [
            'accounting_policy' => 'UNAPPROVED', 'requested_policy_version' => self::POLICY_VERSION,
            'po_accrual_migration' => 'SAFE_STOP_POLICY_NOT_APPROVED',
            'gp_draft_creation' => 'DISABLED_IN_I06', 'gl_post' => 'DISABLED_IN_I06',
            'mapping_requirements_new' => ['AP_PO', 'PO_COST_OR_ASSET_PER_CATEGORY', 'BANK_CASH_PER_TREASURY'],
            'migration_approval_required' => ['Finance Controller', 'Accounting', 'PT policy owner'],
            'automatic_policy_approval' => false,
        ];
    }

    private static function documentSourceKey(string $requestId, string $stage): string
    {
        return 'PURV2:V2:' . self::POLICY_VERSION . ':' . $requestId . ':' . $stage;
    }

    private function checkMap(string $company, ?string $outlet, string $role, string $treasury): array
    {
        // I14 mappings are only for the current policy, never AP_PO/PO accrual authorization.
        $query = DB::table('finance_v11_i14_account_maps')
            ->where('company_code', $company)->where('role', $role)
            ->where('treasury_account_id', $treasury)->where('is_active', true);
        $query->where(function ($q) use ($outlet): void {
            $q->whereNull('outlet_id');
            if ($outlet !== null) $q->orWhere('outlet_id', $outlet);
        });
        $rows = $query->limit(4)->get(['outlet_id', 'v11_coa_id']);
        $exact = $rows->filter(static fn ($row): bool => $outlet !== null && (string) $row->outlet_id === $outlet);
        $candidate = $exact->count() ? $exact : $rows->filter(static fn ($row): bool => $row->outlet_id === null);
        if ($rows->count() === 4 || $candidate->count() > 1) return ['status' => 'AMBIGUOUS_MAPPING'];
        $map = $candidate->first();
        if (!$map) return ['status' => 'MISSING_I14_ROLE_MAPPING'];

        $valid = DB::table('finance_v11_i10_coa_gl_bridges as b')
            ->join('finance_v11_company_coas as v', 'v.id', '=', 'b.v11_coa_id')
            ->join('finance_chart_of_accounts as l', 'l.id', '=', 'b.legacy_coa_id')
            ->where('b.v11_coa_id', (string) $map->v11_coa_id)
            ->where('b.company_code', $company)->where('v.company_code', $company)
            ->where('b.is_active', true)->where('v.is_active', true)
            ->where('v.is_postable', true)->where('v.is_header', false)
            ->where('l.is_active', true)->where('l.is_postable', true)
            ->get(['v.code as v11_code', 'l.code as legacy_code', 'l.account_type', 'l.id as legacy_coa_id']);
        if ($valid->count() !== 1 || (string) $valid[0]->v11_code !== (string) $valid[0]->legacy_code)
            return ['status' => 'COA_BRIDGE_INVALID'];
        $coa = $valid[0];
        $allow = match ($role) {
            'ADVANCE_ASSET', 'BANK_CASH', 'REALIZED_ASSET', 'VAT_INPUT' => ['ASSET'],
            'REALIZED_EXPENSE' => ['EXPENSE', 'OTHER_EXPENSE'],
            default => [],
        };
        if (!in_array((string) $coa->account_type, $allow, true)) return ['status' => 'COA_TYPE_MISMATCH'];
        if ($role === 'BANK_CASH') {
            $validBank = DB::table('finance_treasury_accounts')->where('id', $treasury)
                ->where('company_code', $company)->where('account_type', 'BANK')
                ->where('finance_coa_id', (string) $coa->legacy_coa_id)->where('is_active', true)->exists();
            if (!$validBank) return ['status' => 'TREASURY_COA_CROSSWALK_MISMATCH'];
        }
        // Deliberately omit full CoA IDs/codes and bank data in CLI output.
        return ['status' => 'VALID_I14_BASELINE_ONLY'];
    }

    /** One PRv2 only; no broad, automated data scans. */
    public function audit(string $company, string $requestId): array
    {
        $company = strtoupper(trim($company));
        $requestId = strtoupper(trim($requestId));
        if (!in_array($company, ['BKJB', 'MDMF', 'APB'], true)
            || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $requestId)) {
            throw new InvalidArgumentException('Wajib --company=BKJB/MDMF/APB dan --request=ULID-26.');
        }
        $findings = [];
        $output = [
            'contract' => self::CONTRACT, 'mode' => 'READ_ONLY', 'status' => 'REVIEW_REQUIRED',
            'database_writes' => 0, 'runtime_http_verified' => false,
            'scope' => ['company_code' => $company, 'request_id' => $requestId, 'scanned' => 0,
                'is_database_wide' => false],
            'schema' => $this->schema(), 'policy_gate' => self::gate(),
            'current_i14_contract' => self::baseline(),
            'source_contract' => ['i14_expected_sha256' => self::I14_BASELINE_SHA256,
                'i14_current_sha256' => is_file(app_path('Services/ErpV11/I14FundExpensePostingService.php'))
                    ? hash_file('sha256', app_path('Services/ErpV11/I14FundExpensePostingService.php')) : null],
        ];
        $output['source_contract']['i14_baseline_matches'] = $output['source_contract']['i14_current_sha256'] === self::I14_BASELINE_SHA256;
        if (!$output['source_contract']['i14_baseline_matches']) {
            self::find($findings, 'I14_SOURCE_DRIFT', 'BLOCKER',
                'Source I14 berbeda dari baseline runtime I24; kontrak posting harus direview ulang.',
                'Bandingkan hash dengan audit I24 dan review diff source sebelum I07.');
        }
        if ($output['schema']['missing_required'] !== []) {
            $output['status'] = 'BLOCKED_SCHEMA';
            foreach ($output['schema']['missing_required'] as $table => $columns) {
                self::find($findings, 'SCHEMA_GAP', 'BLOCKER', $table . ': ' . implode(', ', $columns),
                    'Periksa migration database live, jangan melakukan posting.');
            }
            return $output + ['findings' => $findings, 'next_step' => 'SAFE STOP: schema tidak lengkap.'];
        }

        $r = DB::table('pur_v2_requests')->where('id', $requestId)
            ->where('company_code', $company)->first();
        if (!$r) {
            $output['status'] = 'NO_ROWS_IN_SCOPE';
            return $output + ['findings' => $findings, 'next_step' => 'Cocokkan ULID dan PT request.'];
        }
        $output['scope']['scanned'] = 1;
        if ($r->mode !== 'PENGAJUAN' || $r->currency !== 'IDR') {
            self::find($findings, 'UNSUPPORTED_MODE_OR_CURRENCY', 'BLOCKER',
                'I06 hanya mensimulasikan Pengajuan Dana (bukan Reimburse), currency IDR.',
                'Reimburse tetap menggunakan alur I14 terpisah.');
            return $output + ['status' => 'REVIEW_REQUIRED', 'findings' => $findings];
        }
        $po = DB::table('pur_v2_purchase_orders')->where('request_id', $requestId)->first();
        $ap = DB::table('pur_v2_ap_liabilities')->where('request_id', $requestId)->first();
        $dis = DB::table('pur_v2_disbursements')->where('request_id', $requestId)->first();
        $real = DB::table('pur_v2_realizations')->where('request_id', $requestId)->first();
        $tax = DB::table('pur_v2_tax_reviews')->where('request_id', $requestId)->first();
        $gr = DB::table('pur_v2_goods_receipts')->where('request_id', $requestId)->first();
        $settlement = DB::table('pur_v2_finance_settlements')->where('request_id', $requestId)->first();
        $events = DB::table('finance_v11_i14_events')->where('request_id', $requestId)
            ->limit(21)->get(['id', 'stage', 'status', 'company_code', 'general_posting_id', 'amount', 'bank_reference']);
        if ($events->count() > 20) self::find($findings, 'I14_EVENT_READ_LIMIT', 'BLOCKER', 'Event I14 terlalu banyak untuk audit satu dokumen.', 'Audit manual riwayat GP dan GL.');

        $output['source'] = [
            'request_number' => (string) $r->request_number,
            'category_code' => (string) $r->category_code, 'request_status' => (string) $r->status,
            'outlet_scoped' => $r->outlet_id !== null,
            'po' => $po ? ['status' => (string) $po->status, 'amount' => (string) $po->estimated_total] : null,
            'provisional_ap' => $ap ? ['gl_posting_status' => (string) $ap->gl_posting_status, 'amount' => (string) $ap->provisional_amount] : null,
            'transfer' => $dis ? ['status' => (string) $dis->status, 'amount' => (string) $dis->amount,
                'has_proof_metadata' => (bool) ($dis->proof_sha256 && $dis->proof_storage_path),
                'bank_reference_sha256_prefix' => substr(hash('sha256', (string) $dis->bank_transfer_reference), 0, 12)] : null,
            'realization' => $real ? ['classification' => (string) $real->classification,
                'actual_total' => (string) $real->actual_total] : null,
        ];

        if (!$po || (string) $po->company_code !== $company || (string) $po->currency !== 'IDR'
            || !in_array((string) $po->status, ['ISSUED', 'RELEASED'], true)) {
            self::find($findings, 'PO_NOT_READY', 'BLOCKER', 'PO valid dalam PT ini belum terbit.',
                'Periksa status dan lineage PO sebelum semua simulasi.');
        }
        if (!$ap || !$po || (string) $ap->company_code !== $company
            || (string) $ap->purchase_order_id !== (string) $po->id) {
            self::find($findings, 'AP_PROVISIONAL_MISSING', 'BLOCKER', 'Provisional AP PO tidak cocok.',
                'Periksa I09 issuance dan AP sidecar.');
        } elseif (!in_array((string) $ap->gl_posting_status, ['NOT_POSTED', 'NO_AP_GL'], true)) {
            self::find($findings, 'LEGACY_AP_GL_ALREADY_POSTED', 'BLOCKER', 'AP sidecar menunjukkan posting GL legacy.',
                'Reconcile/reversal jurnal lama terlebih dahulu.');
        } elseif (ErpPdFlowV2I06JournalSimulator::cents((string) $ap->provisional_amount)
            !== ErpPdFlowV2I06JournalSimulator::cents((string) $po->estimated_total)) {
            self::find($findings, 'PO_AP_AMOUNT_MISMATCH', 'BLOCKER', 'Nominal provisional AP tidak cocok dengan PO.',
                'Audit I09 PO issuance/rekonsiliasi AP.');
        }

        $releaseReady = $dis && (string) $dis->status === 'RELEASED';
        if ((string) $r->status === 'FUNDS_RELEASED' && (!$releaseReady || !$po || (string) $po->status !== 'RELEASED')) {
            self::find($findings, 'RELEASE_LINEAGE_MISMATCH', 'BLOCKER', 'Status fund released tidak selaras dengan PO/disbursement.',
                'Periksa I09/I26 transfer, jangan simulasikan posting sebagai posted.');
        }
        if ($releaseReady) {
            if ((string) $dis->company_code !== $company || !$po
                || (string) $dis->purchase_order_id !== (string) $po->id) {
                self::find($findings, 'RELEASE_COMPANY_PO_MISMATCH', 'BLOCKER', 'Transfer tidak cocok dengan PT/PO.',
                    'Periksa provenance disbursement.');
            } else {
                try {
                    app(I26AdvanceHandoffService::class)->assertProofIntegrity($dis, $requestId);
                    app(I26AdvanceHandoffService::class)->assertNoTreasuryDuplicate($dis);
                    $output['source']['transfer']['proof_integrity'] = 'I26_VALIDATED';
                } catch (InvalidArgumentException $error) {
                    $output['source']['transfer']['proof_integrity'] = 'BLOCKED';
                    self::find($findings, 'BANK_PROOF_OR_TREASURY_GUARD', 'BLOCKER',
                        'I26 menolak bukti transfer atau mendeteksi transaksi Treasury ganda.',
                        'Jalankan audit I26/I24; verifikasi file dan referensi bank privat.');
                }
            }
        }

        if ($settlement && DB::table('pur_v2_settlement_legs')
            ->where('settlement_id', (string) $settlement->id)->exists()) {
            self::find($findings, 'LEGACY_SETTLEMENT_LEDGER_EXISTS', 'BLOCKER',
                'Settlement PRv2 legacy sudah memiliki kaki jurnal.',
                'Reconcile GP/GL dan reversal sesuai prosedur sebelum migrasi.');
        }
        $eventSummary = [];
        $hasCommitment = false;
        $hasAdvance = false;
        foreach ($events as $event) {
            $eventSummary[] = ['stage' => (string) $event->stage,
                'status' => (string) $event->status, 'gp_linked' => $event->general_posting_id !== null];
            if ((string) $event->stage === 'PO_COMMITMENT') $hasCommitment = true;
            if ((string) $event->stage === 'ADVANCE') $hasAdvance = true;
            if ((string) $event->company_code !== $company) {
                self::find($findings, 'I14_CROSS_COMPANY_EVENT', 'BLOCKER', 'Event I14 tercatat pada PT berbeda.',
                    'Reconcile cross-company evidence terlebih dahulu.');
            }
            if ((string) $event->stage !== 'PO_COMMITMENT'
                && in_array((string) $event->status, ['DRAFT', 'POSTED'], true)) {
                self::find($findings, 'I14_ECONOMIC_STAGE_EXISTS', 'BLOCKER',
                    'I14 economic stage sudah DRAFT/POSTED; beralih policy berisiko double booking.',
                    'Cek GP/GL historis, versi policy dan reversal.');
            }
        }
        $output['source']['i14_events'] = $eventSummary;
        if ($po && !$hasCommitment) self::find($findings, 'COMMITMENT_NOT_REGISTERED', 'WARNING',
            'PO terbit tetapi event I14 PO_COMMITMENT belum teregistrasi (non-GL).',
            'Lihat I25 commitment queue; jangan membuat jurnal PO artifisial.');
        if ($releaseReady && !$hasAdvance) self::find($findings, 'ADVANCE_NOT_STAGED', 'WARNING',
            'Bank sudah release tetapi event I14 ADVANCE belum staged.',
            'Audit I26/I27, mapping dan proof sebelum staging existing I14.');

        $legacyGp = DB::table('finance_general_postings')->where('company_code', $company)
            ->whereIn('status', ['DRAFT', 'POSTED'])
            ->where(function ($q) use ($requestId): void {
                $q->where('source_key', 'like', 'PURV2:I14:' . $requestId . ':%')
                    ->orWhere('source_key', 'like', '%PRV2-I14:' . $requestId . ':%')
                    ->orWhere('source_key', 'like', 'PURV2:V2:%:' . $requestId . ':%');
            })->limit(11)->get(['id', 'status', 'source_key']);
        if ($legacyGp->count() > 0) self::find($findings, 'GP_SOURCE_ALREADY_EXISTS', 'BLOCKER',
            'Ada General Posting DRAFT/POSTED yang berkaitan dengan request; dilarang membuat GP paralel.',
            'Reconcile source key, I14 event/GP dan jurnal sebelum perubahan policy.');
        if ($legacyGp->count() > 10) self::find($findings, 'GP_LIMIT_EXCEEDED', 'BLOCKER',
            'Pencarian GP terkait melebihi batas.', 'Audit per source_key tanpa auto-post.');
        if ($releaseReady && trim((string) $dis->bank_transfer_reference) !== '') {
            $same = DB::table('finance_general_postings')->where('company_code', $company)
                ->where('reference_no', (string) $dis->bank_transfer_reference)
                ->whereIn('status', ['DRAFT', 'POSTED'])->limit(3)->get(['id', 'source_key']);
            if ($same->isNotEmpty()) self::find($findings, 'BANK_REFERENCE_ALREADY_IN_GP', 'BLOCKER',
                'Referensi bank sudah digunakan GP, termasuk bila berasal dari I14 sendiri.',
                'Lakukan rekonsiliasi; jangan membentuk bank payment kedua.');
            if ($same->count() >= 3) self::find($findings, 'BANK_GP_LIMIT_EXCEEDED', 'BLOCKER',
                'Referensi bank terkait banyak GP.', 'Audit seluruh source key secara manual.');
        }

        $outlet = $r->outlet_id === null ? null : (string) $r->outlet_id;
        $treasury = $releaseReady ? (string) $dis->funding_treasury_account_id : '';
        $roles = ['ADVANCE_ASSET', $r->category_code === 'ASSET' ? 'REALIZED_ASSET' : 'REALIZED_EXPENSE'];
        if ($releaseReady) $roles[] = 'BANK_CASH';
        if ($tax && ErpPdFlowV2I06JournalSimulator::cents((string) $tax->ppn_amount, true) > 0) $roles[] = 'VAT_INPUT';
        $mapping = [];
        foreach (array_unique($roles) as $role) {
            $mapping[$role] = $this->checkMap($company, $outlet, $role, $role === 'BANK_CASH' ? $treasury : '');
            if ($mapping[$role]['status'] !== 'VALID_I14_BASELINE_ONLY') {
                self::find($findings, 'MISSING_OR_INVALID_I14_ROLE_MAPPING', 'BLOCKER',
                    'Mapping I14 ' . $role . ': ' . $mapping[$role]['status'],
                    'Lengkapi master mapping I14 melalui hak Finance yang berlaku; jangan membuat dummy CoA.');
            }
        }
        $mapping['AP_PO'] = ['status' => 'NOT_IN_I14_ROLE_CATALOG_NEW_POLICY_REQUIRED'];
        $mapping['PO_COST_OR_ASSET'] = ['status' => 'ACCOUNTING_CLASSIFICATION_NOT_APPROVED'];
        $output['mapping'] = $mapping;
        $output['control_gaps_before_new_ledger'] = [
            'posting_period_lock' => 'REQUIRES_NEW_POLICY_TEST',
            'reversal_and_audit_trail' => 'REQUIRES_NEW_POLICY_TEST',
            'gr_sa_tax_discount_variance' => 'DESIGN_PENDING',
            'policy_migration_of_existing_i14_events' => 'RECONCILIATION_REQUIRED',
        ];
        self::find($findings, 'NEW_PO_ACCRUAL_POLICY_UNAPPROVED', 'BLOCKER',
            'PO I14 non-ledger; skema Dr biaya/aset Cr AP saat PO terbit belum disahkan.',
            'Setujui kebijakan per PT/kategori dengan Finance Controller dan Accounting sebelum migration/GP.');
        self::find($findings, 'AP_PO_MAPPING_NOT_IMPLEMENTED', 'BLOCKER',
            'I14 tidak mengenal role AP_PO; provisional AP bukan bukti GL payable.',
            'Rancang mapping AP liability baru dengan COA crosswalk, period lock, reversal dan idempotency.');

        if ($po && (string) $po->company_code === $company) {
            $poCents = ErpPdFlowV2I06JournalSimulator::cents((string) $po->estimated_total);
            $releaseCents = $releaseReady ? ErpPdFlowV2I06JournalSimulator::cents((string) $dis->amount) : null;
            if ($releaseCents !== null && $releaseCents !== $poCents) {
                self::find($findings, 'PO_RELEASE_AMOUNT_MISMATCH', 'BLOCKER',
                    'PO dan release tidak sama; settlement/reconciliation belum ditentukan.',
                    'Audit I26 lineage dan kebijakan partial transfer.');
            }
            // Actual is not recognized as final until the exact I14/GR prerequisites pass.
            $actual = null;
            $vat = null;
            $canSimulateFinal = $real && $tax && $gr
                && (string) $r->status === 'GR_COMPLETED'
                && (string) $gr->company_code === $company
                && (string) $gr->status === 'COMPLETED'
                && (string) $tax->status === 'APPROVED'
                && (string) $real->actual_total === (string) $gr->actual_total;
            if ($canSimulateFinal && ErpPdFlowV2I06JournalSimulator::cents((string) $tax->pph_amount, true) > 0) {
                self::find($findings, 'WITHHOLDING_PPH_POLICY_REQUIRED', 'BLOCKER',
                    'PPH withholding memerlukan hutang pajak dan jurnal adjustment sendiri.',
                    'Rumus PPH harus disetujui Accounting sebelum simulasi GR atau GP baru.');
                $canSimulateFinal = false;
            }
            if ($canSimulateFinal) {
                $actual = ErpPdFlowV2I06JournalSimulator::cents((string) $real->actual_total);
                $vat = ErpPdFlowV2I06JournalSimulator::cents((string) $tax->ppn_amount, true);
            }
            $output['simulation'] = ErpPdFlowV2I06JournalSimulator::simulate($poCents, $releaseCents, $actual, $vat);
            $output['candidate_identity'] = [
                'policy_version' => self::POLICY_VERSION,
                'source_keys_proposed_only' => [
                    'PO_ISSUED_ACCRUAL' => self::documentSourceKey($requestId, 'PO_ISSUED_ACCRUAL'),
                    'FUNDS_RELEASED_AP_PAYMENT' => self::documentSourceKey($requestId, 'FUNDS_RELEASED_AP_PAYMENT'),
                ],
                'uniqueness_intent' => '(company_code,request_id,stage,policy_version)',
                'source_fingerprint_proposed_only' => hash('sha256', implode('|', [self::POLICY_VERSION,
                    $company, $requestId, (string) $po->id, (string) $po->estimated_total,
                    (string) ($dis->id ?? ''), (string) ($dis->amount ?? ''), (string) ($dis->proof_sha256 ?? '')])),
            ];
        }
        $output['findings'] = $findings;
        $output['finding_counts'] = array_count_values(array_column($findings, 'code'));
        $output['next_step'] = 'Keputusan policy PO vs advance + audit I24/I27 + mapping CoA + reconciliation GP/GL wajib sebelum I07 atau migrasi jurnal.';
        return $output;
    }
}
