<?php

declare(strict_types=1);

namespace App\Services\ErpPdFixV1;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * ERP-PD-FIX-V1-I24: bounded, READ-ONLY PRv2 -> I14 -> GP -> GL evidence audit.
 * No Eloquent save, DB transactions, migrations, posting or permissions grant.
 * This CLI operator audit is NOT an HTTP authorization endpoint.
 */
final class I24PostingAuditService
{
    private const COMPANY = ['BKJB', 'MDMF', 'APB'];
    private const STAGES = ['PO_COMMITMENT', 'ADVANCE', 'REALIZATION', 'REIMBURSE_AP', 'REIMBURSE_PAY'];
    private const MAPPING_ROLES = ['ADVANCE_ASSET', 'BANK_CASH', 'REALIZED_EXPENSE', 'REALIZED_ASSET', 'VAT_INPUT', 'REIMBURSE_PAYABLE'];

    /** Required read columns. No full bank account number, PII or binary evidence is read. */
    private const REQUIRED = [
        'pur_v2_requests' => ['id', 'request_number', 'mode', 'status', 'company_code', 'outlet_id', 'category_code', 'created_at'],
        'pur_v2_purchase_orders' => ['id', 'request_id', 'company_code', 'status', 'estimated_total', 'issued_at'],
        'pur_v2_ap_liabilities' => ['request_id', 'purchase_order_id', 'gl_posting_status'],
        'pur_v2_disbursements' => ['id', 'request_id', 'purchase_order_id', 'company_code', 'status', 'amount', 'funding_treasury_account_id', 'bank_transfer_reference', 'transferred_on', 'proof_sha256', 'proof_storage_path', 'release_event_id'],
        'pur_v2_realizations' => ['id', 'request_id', 'company_code', 'classification', 'actual_total', 'released_amount', 'difference_amount'],
        'pur_v2_final_reviews' => ['id', 'request_id', 'status', 'snapshot_sha256'],
        'pur_v2_goods_receipts' => ['id', 'request_id', 'company_code', 'status', 'actual_total', 'snapshot_sha256'],
        'pur_v2_tax_reviews' => ['request_id', 'status', 'ppn_amount', 'pph_amount'],
        'pur_v2_finance_settlements' => ['id', 'request_id', 'company_code', 'status', 'actual_amount'],
        'pur_v2_settlement_legs' => ['settlement_id', 'general_posting_id', 'journal_entry_id', 'amount', 'leg_code'],
        'pur_v2_shortfalls' => ['request_id', 'round_no', 'company_code', 'shortfall_amount', 'status'],
        'pur_v2_surplus_returns' => ['request_id', 'round_no', 'company_code', 'surplus_amount', 'status'],
        'pur_v2_reimbursements' => ['request_id', 'total_paid', 'approved_at', 'finance_reviewer_user_id', 'finance_approver_user_id'],
        'pur_v2_reimbursement_payouts' => ['id', 'request_id', 'company_code', 'amount', 'treasury_account_id', 'bank_reference', 'proof_sha256', 'proof_path', 'release_event_id', 'gl_status'],
        'finance_v11_i14_events' => ['id', 'request_id', 'stage', 'company_code', 'status', 'general_posting_id', 'source_fingerprint', 'source_snapshot', 'posted_journal_id', 'reversal_journal_id', 'amount', 'bank_reference'],
        'finance_v11_i14_account_maps' => ['company_code', 'outlet_id', 'role', 'treasury_account_id', 'v11_coa_id', 'is_active'],
        'finance_v11_i10_coa_gl_bridges' => ['id', 'company_code', 'v11_coa_id', 'legacy_coa_id', 'is_active'],
        'finance_v11_company_coas' => ['id', 'company_code', 'code', 'is_active', 'is_postable', 'is_header'],
        'finance_chart_of_accounts' => ['id', 'code', 'account_type', 'is_active', 'is_postable'],
        'finance_treasury_accounts' => ['id', 'company_code', 'finance_coa_id', 'account_type', 'is_active'],
        'finance_general_postings' => ['id', 'company_code', 'source_code', 'source_key', 'reference_no', 'status', 'amount'],
        'finance_general_posting_journals' => ['general_posting_id', 'journal_entry_id', 'reversal_journal_id'],
        'finance_journal_entries' => ['id', 'company_code', 'status', 'total_debit', 'total_credit', 'reversal_journal_id'],
        'finance_journal_entry_lines' => ['journal_entry_id', 'debit', 'credit'],
    ];

    private const OPTIONAL = [
        'access_menus' => ['code', 'permission_view', 'is_active'],
        'permissions' => ['name', 'guard_name'],
    ];

    /** @return array<string,mixed> */
    public function run(string $company, ?string $requestId, int $limit): array
    {
        $company = strtoupper(trim($company));
        if (!in_array($company, self::COMPANY, true)) throw new \InvalidArgumentException('Gunakan company BKJB, MDMF atau APB.');
        if ($limit < 1 || $limit > 200) throw new \InvalidArgumentException('limit wajib 1–200.');
        if ($requestId !== null && !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', strtoupper($requestId))) {
            throw new \InvalidArgumentException('request harus ULID 26 karakter.');
        }

        $issues = [];
        $schema = $this->schema();
        $code = $this->sourceContract();
        $this->finding($issues, 'I14_PO_STATUS_GATE_CONFLICT', $code['po_gate_conflicts_after_release'] ? 'BLOCKER' : 'INFO',
            null, $code['po_gate_conflicts_after_release'] ? 'I14 mensyaratkan ISSUED, tetapi release service mengubah PO menjadi RELEASED.'
                : 'Kontrak source I14/release tidak menunjukkan konflik ISSUED/RELEASED.', 'I25/I26: perbaiki gate yang sempit dengan preflight dan regresi.');
        $this->finding($issues, 'LEGACY_PURCHASING_OUTBOX_NOT_PRV2', 'INFO', null,
            'FinancePurchasingPostingService::outbox membaca pur_finance_posting_outbox invoice legacy; PRv2 I14 menggunakan registri events tersendiri.',
            'I25: tampilkan PRv2 commitment di Finance tanpa menduplikasi ledger legacy.');
        $this->finding($issues, 'PO_IS_NON_LEDGER_COMMITMENT', 'INFO', null,
            'I14 PO_COMMITMENT adalah registri non-ledger; tidak menghasilkan debit/kredit.',
            'I25: tampilkan komitmen di Finance; jangan buat jurnal PO artifisial.');
        if ($schema['missing_required'] !== []) {
            foreach ($schema['missing_required'] as $name => $missing) {
                $this->finding($issues, 'SCHEMA_GAP', 'BLOCKER', null, $name . ': ' . implode(', ', $missing),
                    'Cocokkan migration yang benar pada database live sebelum perubahan posting.');
            }
            return $this->out($company, $requestId, $limit, [], $issues, $schema, $code, 0, false, 'BLOCKED_SCHEMA');
        }

        try {
            $query = DB::table('pur_v2_requests')->where('company_code', $company)
                ->whereIn('mode', ['PENGAJUAN', 'REIMBURSE']);
            if ($requestId !== null) $query->where('id', strtoupper($requestId));
            $raw = $query->orderByDesc('created_at')->orderByDesc('id')
                ->limit($limit + 1)->get(self::REQUIRED['pur_v2_requests']);
            $truncated = $raw->count() > $limit;
            $requests = $raw->take($limit)->all();
            if (!$requests) {
                return $this->out($company, $requestId, $limit, [], $issues, $schema, $code, 0, false, 'NO_ROWS_IN_SCOPE');
            }
            $ids = array_map(static fn (object $r): string => (string) $r->id, $requests);
            $numbers = array_map(static fn (object $r): string => (string) $r->request_number, $requests);
            $by = [];
            foreach (['pur_v2_purchase_orders','pur_v2_ap_liabilities','pur_v2_disbursements','pur_v2_realizations',
                'pur_v2_final_reviews','pur_v2_goods_receipts','pur_v2_tax_reviews','pur_v2_finance_settlements',
                'pur_v2_shortfalls','pur_v2_surplus_returns','pur_v2_reimbursements','pur_v2_reimbursement_payouts',
                'finance_v11_i14_events'] as $table) {
                $by[$table] = $this->group($this->fetch($table, 'request_id', $ids, $limit * 10), 'request_id');
            }
            $settlements = $by['pur_v2_finance_settlements'];
            $settlementIds = [];
            foreach ($settlements as $group) foreach ($group as $r) $settlementIds[] = (string) $r->id;
            $legs = $this->group($this->fetch('pur_v2_settlement_legs', 'settlement_id', $settlementIds, $limit * 16), 'settlement_id');

            $events = $by['finance_v11_i14_events'];
            $gpIds = [];
            foreach ($events as $group) foreach ($group as $event) if ($event->general_posting_id) $gpIds[] = (string) $event->general_posting_id;
            foreach ($legs as $group) foreach ($group as $leg) $gpIds[] = (string) $leg->general_posting_id;
            $gpIds = array_values(array_unique($gpIds));
            $generalRows = $this->fetch('finance_general_postings', 'id', $gpIds, $limit * 20);
            // Reference-based observation catches unrelated Bank Out / legacy GP in the same scope.
            $references = [];
            foreach ($by['pur_v2_disbursements'] as $group) foreach ($group as $row) $references[] = (string) $row->bank_transfer_reference;
            foreach ($by['pur_v2_reimbursement_payouts'] as $group) foreach ($group as $row) $references[] = (string) $row->bank_reference;
            $references = array_values(array_unique(array_filter($references)));
            $otherGp = $this->fetch('finance_general_postings', 'reference_no', array_merge($references, $numbers), $limit * 20, $company);
            $legacyGpQuery = DB::table('finance_general_postings')
                ->where('company_code', $company)->whereIn('status', ['DRAFT', 'POSTED'])
                ->where(static function ($q) use ($ids): void {
                    foreach ($ids as $request) $q->orWhere('source_key', 'like', 'PURV2:I14:' . $request . ':%');
                });
            $legacyGp = $legacyGpQuery->limit($limit * 10 + 1)->get(self::REQUIRED['finance_general_postings'])->all();
            if (count($legacyGp) > $limit * 10) {
                $this->finding($issues, 'LEGACY_GP_SCAN_TRUNCATED', 'BLOCKER', null,
                    'Pencarian GP legacy terpotong. Jalankan audit per request sebelum menyimpulkan tidak duplikat.');
            }
            $allGp = [];
            foreach (array_merge($generalRows, $otherGp) as $row) $allGp[(string) $row->id] = $row;
            $gp = $allGp;
            $journalsByGp = $this->group($this->fetch('finance_general_posting_journals', 'general_posting_id',
                array_keys($allGp), $limit * 40), 'general_posting_id');
            $journalIds = [];
            foreach ($journalsByGp as $group) foreach ($group as $j) $journalIds[] = (string) $j->journal_entry_id;
            $journalRows = $this->fetch('finance_journal_entries', 'id', array_values(array_unique($journalIds)), $limit * 40);
            $journalIndex = []; foreach ($journalRows as $j) $journalIndex[(string) $j->id] = $j;
            $journalLines = $this->group($this->fetch('finance_journal_entry_lines', 'journal_entry_id',
                array_keys($journalIndex), $limit * 100), 'journal_entry_id');

            $outlets = array_values(array_unique(array_filter(array_map(static fn ($r) => (string) ($r->outlet_id ?? ''), $requests))));
            $maps = DB::table('finance_v11_i14_account_maps')->where('company_code', $company)
                ->where('is_active', true)->where(static function ($q) use ($outlets): void {
                    $q->whereNull('outlet_id');
                    if ($outlets) $q->orWhereIn('outlet_id', $outlets);
                })->limit(1501)->get(self::REQUIRED['finance_v11_i14_account_maps'])->all();
            if (count($maps) > 1500) throw new \RuntimeException('READ_LIMIT_TRUNCATED: finance_v11_i14_account_maps');
            $mappedV11 = array_values(array_unique(array_map(static fn ($r) => (string) $r->v11_coa_id, $maps)));
            $bridges = $this->fetch('finance_v11_i10_coa_gl_bridges', 'v11_coa_id', $mappedV11, 1500, $company);
            $coaIds = array_values(array_unique($mappedV11));
            $v11 = $this->fetch('finance_v11_company_coas', 'id', $coaIds, 1500, $company);
            $v11Index = []; foreach ($v11 as $row) $v11Index[(string) $row->id] = $row;
            $legacyIds = array_values(array_unique(array_map(static fn ($row): string => (string) $row->legacy_coa_id, $bridges)));
            $legacy = $this->fetch('finance_chart_of_accounts', 'id', $legacyIds, 1500);
            $legacyIndex = []; foreach ($legacy as $row) $legacyIndex[(string) $row->id] = $row;
            $bridgeIndex = [];
            foreach ($bridges as $bridge) {
                if (!((bool) $bridge->is_active)) continue;
                $bridgeIndex[(string) $bridge->v11_coa_id][] = $bridge;
            }
            $treasuryIds = [];
            foreach ($by['pur_v2_disbursements'] as $group) foreach ($group as $row) $treasuryIds[] = (string) $row->funding_treasury_account_id;
            foreach ($by['pur_v2_reimbursement_payouts'] as $group) foreach ($group as $row) $treasuryIds[] = (string) $row->treasury_account_id;
            $treasuries = $this->fetch('finance_treasury_accounts', 'id', array_values(array_unique($treasuryIds)), 500, $company);
            $treasuryIndex = []; foreach ($treasuries as $row) $treasuryIndex[(string) $row->id] = $row;
            $bankRefDuplicates = [];
            if ($references) {
                $cross = DB::table('finance_v11_i14_events')->where('company_code', $company)
                    ->whereIn('status', ['DRAFT', 'POSTED'])->whereIn('bank_reference', $references)
                    ->limit($limit * 10 + 1)->get(['request_id', 'bank_reference']);
                if ($cross->count() > $limit * 10) throw new \RuntimeException('READ_LIMIT_TRUNCATED: bank_references');
                foreach ($cross as $event) $bankRefDuplicates[(string) $event->bank_reference][(string) $event->request_id] = true;
            }

            $rows = [];
            foreach ($requests as $r) {
                $get = static fn (string $key): ?object => ($by[$key][(string) $r->id][0] ?? null);
                $po = $get('pur_v2_purchase_orders');
                $dis = $get('pur_v2_disbursements');
                $real = $get('pur_v2_realizations');
                $gr = $get('pur_v2_goods_receipts');
                $final = $get('pur_v2_final_reviews');
                $tax = $get('pur_v2_tax_reviews');
                $st = $get('pur_v2_finance_settlements');
                $ap = $get('pur_v2_ap_liabilities');
                $claim = $get('pur_v2_reimbursements');
                $payout = $get('pur_v2_reimbursement_payouts');
                $ev = $events[(string) $r->id] ?? [];
                $byStage = [];
                foreach ($ev as $e) $byStage[(string) $e->stage][] = $e;
                $requestIssues = [];
                $flag = function (string $code, string $severity, string $note, string $next = '') use (&$requestIssues, &$issues, $r): void {
                    $this->finding($requestIssues, $code, $severity, (string) $r->id, $note, $next);
                    $this->finding($issues, $code, $severity, (string) $r->id, $note, $next);
                };
                foreach ([$po, $dis, $real, $gr, $st, $payout] as $linked) {
                    if ($linked && isset($linked->company_code) && (string) $linked->company_code !== $company) {
                        $flag('CROSS_PT_DOCUMENT', 'CRITICAL', 'Dokumen turunan memiliki company_code berbeda dari PRv2.');
                    }
                }
                if ($po && $dis && (string) $dis->purchase_order_id !== (string) $po->id) {
                    $flag('PO_DISBURSEMENT_LINK_MISMATCH', 'CRITICAL', 'Transfer tidak mereferensikan PO yang sama.');
                }
                if ($po && $ap && (string) $ap->purchase_order_id !== (string) $po->id) {
                    $flag('PO_AP_LINK_MISMATCH', 'CRITICAL', 'Provisional AP tidak mereferensikan PO yang sama.');
                }
                if ($r->mode === 'PENGAJUAN') {
                    if ($po && !isset($byStage['PO_COMMITMENT'])) {
                        $flag('COMMITMENT_NOT_REGISTERED', 'WARNING', 'PO sudah terbit tetapi belum ada event PO_COMMITMENT (non-GL).');
                    }
                    if ($po && $dis && (string) $po->status === 'RELEASED' && $code['po_gate_conflicts_after_release']) {
                        $flag('I14_RELEASED_PO_STAGE_BLOCKED', 'BLOCKER', 'I14 source() saat ini menolak RELEASED untuk ADVANCE/REALIZATION.');
                    }
                    if ($dis && $dis->status === 'RELEASED') {
                        if (!$dis->proof_sha256 || !$dis->proof_storage_path || !$dis->release_event_id || !$dis->bank_transfer_reference) {
                            $flag('TRANSFER_PROOF_INCOMPLETE', 'BLOCKER', 'Bukti transfer/nomor bank/release event belum lengkap.');
                        }
                        if (!isset($byStage['ADVANCE'])) $flag('ADVANCE_NOT_STAGED', 'WARNING', 'Transfer sudah dirilis tetapi draft ADVANCE belum terbentuk.');
                    }
                    if ($gr && (string) $gr->status === 'COMPLETED') {
                        if (!isset($byStage['REALIZATION'])) $flag('REALIZATION_NOT_STAGED', 'WARNING', 'GR selesai tetapi draft REALIZATION belum terbentuk.');
                        $advance = $byStage['ADVANCE'][0] ?? null;
                        if (!$advance || (string) $advance->status !== 'POSTED') {
                            $flag('ADVANCE_NOT_POSTED_BEFORE_REALIZATION', 'BLOCKER', 'I14 mewajibkan ADVANCE POSTED sebelum REALIZATION.');
                        }
                        if (!$final || $final->status !== 'APPROVED' || !$tax || $tax->status !== 'APPROVED') {
                            $flag('FINAL_TAX_APPROVAL_INCOMPLETE', 'BLOCKER', 'GR final tidak didukung final approval/tax APPROVED.');
                        }
                        if ($real && $real->classification === 'SESUAI' && $dis &&
                            $this->cents($real->actual_total) !== $this->cents($dis->amount)) {
                            $flag('REALIZATION_ADVANCE_AMOUNT_MISMATCH', 'CRITICAL', 'Klasifikasi SESUAI tetapi nominal realisasi berbeda dari dana release.');
                        }
                        if ($final && (string) $final->snapshot_sha256 !== (string) $gr->snapshot_sha256) {
                            $flag('FINAL_GR_SNAPSHOT_MISMATCH', 'CRITICAL', 'Snapshot Final Approval tidak sama dengan GR.');
                        }
                    }
                    if ($real && in_array((string) $real->classification, ['KURANG', 'LEBIH'], true)) {
                        $flag('DIFFERENCE_GL_STAGE_UNSUPPORTED', 'BLOCKER',
                            'I14 hanya mengakui REALIZATION SESUAI, selisih '.$real->classification.' belum ada stage GL.',
                            'I27: desain stage saldo uang muka/transfer tambahan dengan bukti dan idempoten.');
                        if ($real->classification === 'KURANG' && empty($by['pur_v2_surplus_returns'][(string) $r->id])) {
                            $flag('SURPLUS_REFUND_EVIDENCE_MISSING', 'WARNING', 'Nilai realisasi lebih kecil; belum ada bukti pengembalian surplus.');
                        }
                        if ($real->classification === 'LEBIH' && empty($by['pur_v2_shortfalls'][(string) $r->id])) {
                            $flag('SHORTFALL_EVIDENCE_MISSING', 'WARNING', 'Nilai realisasi lebih besar; belum ada bukti pencairan kekurangan.');
                        }
                    }
                } else {
                    if ($claim && $claim->approved_at && !isset($byStage['REIMBURSE_AP'])) {
                        $flag('REIMBURSE_AP_NOT_STAGED', 'WARNING', 'Reimburse approved tetapi accrual hutang belum staged.');
                    }
                    if ($payout && $payout->release_event_id && !isset($byStage['REIMBURSE_PAY'])) {
                        $flag('REIMBURSE_PAY_NOT_STAGED', 'WARNING', 'Payout Reimburse sudah ada tetapi draft pelunasan belum staged.');
                    }
                    if ($payout && (!$payout->proof_sha256 || !$payout->proof_path)) {
                        $flag('REIMBURSE_PROOF_INCOMPLETE', 'BLOCKER', 'Bukti bayar Reimburse tidak lengkap.');
                    }
                }
                if ($st && !empty($legs[(string) $st->id])) {
                    $flag('LEGACY_SETTLEMENT_GL_EXISTS', 'BLOCKER', 'PRv2 memiliki settlement legs GL legacy; I14 tidak boleh mem-post event yang sama.');
                    if ($ev) $flag('MIXED_LEGACY_AND_I14_EVENTS', 'CRITICAL', 'Settlement GL legacy dan event I14 coexist pada request yang sama.');
                }
                if ($ap && !in_array((string) $ap->gl_posting_status, ['NOT_POSTED', 'NO_AP_GL'], true)) {
                    $flag('LEGACY_AP_GL_EXISTS', 'BLOCKER', 'Provisional AP telah mempunyai GL legacy.');
                }
                if ($payout && (string) $payout->gl_status !== 'NOT_POSTED') {
                    $flag('LEGACY_REIMBURSE_GL_EXISTS', 'BLOCKER', 'Payout Reimburse sudah diposting oleh jalur legacy.');
                }
                foreach ($legacyGp as $lgp) {
                    if (!str_starts_with((string) $lgp->source_key, 'PURV2:I14:' . $r->id . ':')) continue;
                    $flag('LEGACY_I14_GENERAL_POSTING_EXISTS', 'BLOCKER', 'GP aktif dari jalur PURV2:I14 legacy sudah ada.');
                    if ($ev) $flag('MIXED_LEGACY_GP_AND_I14_EVENTS', 'CRITICAL', 'GP legacy dan event ERP11 I14 coexist.');
                }
                $expected = $r->mode === 'PENGAJUAN'
                    ? ['PO_COMMITMENT', 'ADVANCE', 'REALIZATION'] : ['REIMBURSE_AP', 'REIMBURSE_PAY'];
                foreach ($byStage as $stage => $group) {
                    if (!in_array($stage, self::STAGES, true)) $flag('UNKNOWN_I14_STAGE', 'BLOCKER', 'Tahap I14 tidak dikenal: '.$stage);
                    if (count($group) > 1) $flag('DUPLICATE_I14_STAGE', 'CRITICAL', 'Lebih dari satu event I14 untuk tahap '.$stage);
                    foreach ($group as $e) {
                        if ((string) $e->company_code !== $company) $flag('I14_EVENT_CROSS_PT', 'CRITICAL', 'I14 event berbeda PT.');
                        $sourceSnapshot = json_decode((string) $e->source_snapshot, true);
                        if (!is_array($sourceSnapshot)) {
                            $flag('I14_SOURCE_SNAPSHOT_INVALID', 'CRITICAL', 'Snapshot sumber event '.$stage.' tidak valid.');
                        } else {
                            ksort($sourceSnapshot);
                            $fingerprint = hash('sha256', json_encode($sourceSnapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
                            if (!hash_equals((string) $e->source_fingerprint, $fingerprint)) {
                                $flag('I14_SNAPSHOT_FINGERPRINT_MISMATCH', 'CRITICAL', 'Fingerprint event '.$stage.' tidak cocok dengan snapshot persist.');
                            }
                        }
                        $economicAmount = match ($stage) {
                            'PO_COMMITMENT' => $po?->estimated_total,
                            'ADVANCE' => $dis?->amount,
                            'REALIZATION' => $real?->actual_total,
                            'REIMBURSE_AP' => $claim?->total_paid,
                            'REIMBURSE_PAY' => $payout?->amount,
                            default => null,
                        };
                        if ($economicAmount !== null && $this->cents($economicAmount) !== $this->cents($e->amount)) {
                            $flag('I14_EVENT_AMOUNT_DRIFT', 'CRITICAL', 'Nominal event '.$stage.' tidak sesuai bukti PRv2 sekarang.');
                        }
                        if ($stage === 'ADVANCE' && $dis && (string) $e->bank_reference !== (string) $dis->bank_transfer_reference) {
                            $flag('I14_BANK_EVIDENCE_DRIFT', 'CRITICAL', 'Referensi bank ADVANCE berbeda dari bukti release.');
                        }
                        if ($stage === 'REIMBURSE_PAY' && $payout && (string) $e->bank_reference !== (string) $payout->bank_reference) {
                            $flag('I14_BANK_EVIDENCE_DRIFT', 'CRITICAL', 'Referensi bank Reimburse berbeda dari bukti payout.');
                        }
                        $general = $e->general_posting_id ? ($gp[(string) $e->general_posting_id] ?? null) : null;
                        if ($e->stage === 'PO_COMMITMENT') {
                            if ($e->general_posting_id || $e->status !== 'COMMITMENT') {
                                $flag('INVALID_PO_COMMITMENT_LEDGER', 'CRITICAL', 'PO_COMMITMENT tidak boleh terkait GP/jurnal GL.');
                            }
                            continue;
                        }
                        if (in_array((string) $e->status, ['DRAFT', 'POSTED'], true) && (!$e->general_posting_id || !$general)) {
                            $flag('I14_ORPHAN_GENERAL_POSTING', 'CRITICAL', 'Event '.$stage.' tidak memiliki GP terhubung.');
                        }
                        if ($general && ((string) $general->company_code !== $company ||
                            !str_starts_with((string) $general->source_key, 'ERP11:'))) {
                            $flag('I14_GP_LINEAGE_INVALID', 'CRITICAL', 'General Posting event '.$stage.' bukan sumber ERP11/PT yang sama.');
                        }
                        if ($general && (string) $general->status !== (string) $e->status) {
                            $flag('I14_GP_STATUS_DIVERGED', 'CRITICAL', 'Status event '.$stage.' tidak selaras dengan General Posting.');
                        }
                        if ($general && (string) $e->status === 'POSTED') {
                            $links = $journalsByGp[(string) $general->id] ?? [];
                            $matched = false;
                            foreach ($links as $link) {
                                if ((string) $link->journal_entry_id !== (string) $e->posted_journal_id || $link->reversal_journal_id) continue;
                                $matched = true;
                                $journal = $journalIndex[(string) $link->journal_entry_id] ?? null;
                                if (!$journal || (string) $journal->company_code !== $company || (string) $journal->status !== 'POSTED') {
                                    $flag('GL_JOURNAL_NOT_POSTED', 'CRITICAL', 'I14 POSTED tanpa journal aktif untuk '.$stage);
                                    continue;
                                }
                                $debit = 0; $credit = 0;
                                foreach ($journalLines[(string) $journal->id] ?? [] as $ln) {
                                    $debit += $this->cents($ln->debit);
                                    $credit += $this->cents($ln->credit);
                                }
                                if ($debit <= 0 || $debit !== $credit || $debit !== $this->cents($e->amount)
                                    || $debit !== $this->cents($journal->total_debit)
                                    || $credit !== $this->cents($journal->total_credit)) {
                                    $flag('UNBALANCED_OR_MISMATCHED_GL', 'CRITICAL', 'Journal '.$stage.' tidak balance/sesuai bukti I14.');
                                }
                            }
                            if (!$matched) $flag('I14_POSTED_JOURNAL_LINK_MISSING', 'CRITICAL', 'Event '.$stage.' POSTED tanpa link GP journal konsisten.');
                        }
                    }
                }
                $funding = $dis?->funding_treasury_account_id ?? $payout?->treasury_account_id ?? null;
                if ($funding) {
                    $treasury = $treasuryIndex[(string) $funding] ?? null;
                    if (!$treasury || $treasury->company_code !== $company || $treasury->account_type !== 'BANK' || !$treasury->is_active) {
                        $flag('TREASURY_BANK_PT_INVALID', 'BLOCKER', 'Rekening transfer tidak valid/aktif untuk PT ini.');
                    }
                }
                $requiredRoles = [];
                if ($r->mode === 'PENGAJUAN') {
                    if ($dis) $requiredRoles = ['ADVANCE_ASSET', 'BANK_CASH'];
                    if ($gr && $real && $real->classification === 'SESUAI') {
                        $requiredRoles[] = $r->category_code === 'ASSET' ? 'REALIZED_ASSET' : 'REALIZED_EXPENSE';
                        if ($tax && $this->cents($tax->ppn_amount) > 0) $requiredRoles[] = 'VAT_INPUT';
                    }
                } else {
                    if ($claim && $claim->approved_at) $requiredRoles = [$r->category_code === 'ASSET' ? 'REALIZED_ASSET' : 'REALIZED_EXPENSE', 'REIMBURSE_PAYABLE'];
                    if ($payout) array_push($requiredRoles, 'REIMBURSE_PAYABLE', 'BANK_CASH');
                }
                $mappingState = [];
                foreach (array_unique($requiredRoles) as $role) {
                    $valid = $this->checkMap($maps, $bridgeIndex, $v11Index, $legacyIndex,
                        $treasuryIndex, $company, (string) ($r->outlet_id ?? ''), $role,
                        $role === 'BANK_CASH' ? (string) ($funding ?? '') : '');
                    $mappingState[$role] = $valid;
                    if ($valid !== 'OK') $flag($valid, 'BLOCKER', 'Mapping '.$role.' untuk scope PT/Outlet belum siap: '.$valid);
                }
                $sourceRefs = array_filter([$dis?->bank_transfer_reference ?? '', $payout?->bank_reference ?? '']);
                foreach ($otherGp as $general) {
                    if (!in_array((string) $general->reference_no, $sourceRefs, true)
                        || !in_array((string) $general->status, ['DRAFT', 'POSTED'], true)) continue;
                    if (!in_array((string) $general->id, array_map(static fn ($e): string => (string) $e->general_posting_id, $ev), true)) {
                        $flag('POSSIBLE_BANK_REFERENCE_DOUBLE_POST', 'BLOCKER', 'Terdapat GP lain pada PT dengan referensi transfer yang sama.');
                        break;
                    }
                }
                foreach ($sourceRefs as $sourceRef) {
                    if (count($bankRefDuplicates[(string) $sourceRef] ?? []) > 1) {
                        $flag('I14_BANK_REFERENCE_REUSED', 'CRITICAL', 'Referensi bank sama dipakai lebih dari satu request I14 dalam PT ini.');
                        break;
                    }
                }
                $rows[] = [
                    'request_id' => (string) $r->id, 'request_number' => (string) $r->request_number,
                    'company_code' => $company, 'mode' => (string) $r->mode,
                    'category_code' => (string) $r->category_code, 'request_status' => (string) $r->status,
                    'outlet_scoped' => (bool) $r->outlet_id,
                    'po' => $po ? ['status' => (string) $po->status, 'amount' => (string) $po->estimated_total] : null,
                    'transfer' => $dis ? ['status' => (string) $dis->status, 'amount' => (string) $dis->amount,
                        'has_proof' => (bool) ($dis->proof_sha256 && $dis->proof_storage_path)] : null,
                    'realization' => $real ? ['classification' => (string) $real->classification,
                        'amount' => (string) $real->actual_total, 'gr_status' => (string) ($gr->status ?? '')] : null,
                    'difference_rounds' => ['shortfall' => count($by['pur_v2_shortfalls'][(string) $r->id] ?? []),
                        'surplus_return' => count($by['pur_v2_surplus_returns'][(string) $r->id] ?? [])],
                    'settlement' => $st ? ['status' => (string) $st->status,
                        'legacy_gl_legs' => count($legs[(string) $st->id] ?? [])] : null,
                    'reimburse' => $claim ? ['approved' => (bool) $claim->approved_at, 'payout_proof' => (bool) ($payout?->proof_sha256)] : null,
                    'i14_stages' => array_map(static fn (string $stage): array => [
                        'stage' => $stage, 'status' => (string) ($byStage[$stage][0]->status ?? 'NOT_STAGED'),
                        'gp_linked' => (bool) ($byStage[$stage][0]->general_posting_id ?? null),
                    ], $expected),
                    'mapping' => $mappingState,
                    'findings' => $requestIssues,
                ];
            }
            $status = $this->resultStatus($issues, count($rows), $truncated);
            return $this->out($company, $requestId, $limit, $rows, $issues, $schema, $code,
                count($rows), $truncated, $status);
        } catch (Throwable $error) {
            // Never return SQL, account PII or connection credentials in the CLI JSON.
            $truncated = str_starts_with($error->getMessage(), 'READ_LIMIT_TRUNCATED:');
            $this->finding($issues, $truncated ? 'DEPENDENCY_READ_LIMIT_REACHED' : 'RUNTIME_QUERY_REVIEW',
                'BLOCKER', null, $truncated ? 'Data terkait melewati batas read-only I24; jalankan audit per request.'
                    : 'Read-only audit could not complete ('.get_class($error).'). Inspect schema/version and logs locally.');
            return $this->out($company, $requestId, $limit, [], $issues, $schema, $code, 0, false, 'REVIEW_REQUIRED');
        }
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        $missing = []; $optional = [];
        foreach (self::REQUIRED as $table => $columns) {
            if (!Schema::hasTable($table)) { $missing[$table] = ['TABLE_MISSING']; continue; }
            $have = Schema::getColumnListing($table);
            $diff = array_values(array_diff($columns, $have));
            if ($diff) $missing[$table] = $diff;
        }
        foreach (self::OPTIONAL as $table => $columns) {
            if (!Schema::hasTable($table)) { $optional[$table] = ['TABLE_MISSING']; continue; }
            $diff = array_values(array_diff($columns, Schema::getColumnListing($table)));
            if ($diff) $optional[$table] = $diff;
        }
        return ['required_checked' => count(self::REQUIRED), 'missing_required' => $missing,
            'optional_gaps' => $optional, 'live_schema_verified' => true];
    }

    private function sourceContract(): array
    {
        $i14 = app_path('Services/ErpV11/I14FundExpensePostingService.php');
        $release = app_path('Services/PurchasingV2/FundRequestV2ReleaseService.php');
        $legacy = app_path('Services/Finance/FinancePurchasingPostingService.php');
        $i14Code = is_file($i14) ? (string) file_get_contents($i14) : '';
        $releaseCode = is_file($release) ? (string) file_get_contents($release) : '';
        $legacyCode = is_file($legacy) ? (string) file_get_contents($legacy) : '';
        $strictIssued = str_contains($i14Code, "\$po->status!=='ISSUED'");
        return [
            'i14_sha256' => $i14Code ? hash('sha256', $i14Code) : null,
            'release_sha256' => $releaseCode ? hash('sha256', $releaseCode) : null,
            'legacy_purchasing_sha256' => $legacyCode ? hash('sha256', $legacyCode) : null,
            'po_gate_conflicts_after_release' => $strictIssued && str_contains($releaseCode, "'status'=>'RELEASED'"),
            'legacy_outbox_reads_invoices' => str_contains($legacyCode, 'pur_finance_posting_outbox as x')
                && str_contains($legacyCode, 'pur_invoices as i'),
        ];
    }

    /** @return list<object> */
    private function fetch(string $table, string $field, array $ids, int $cap, ?string $company = null): array
    {
        if (!$ids) return [];
        $query = DB::table($table)->whereIn($field, array_values(array_unique($ids)));
        if ($company !== null && in_array('company_code', self::REQUIRED[$table] ?? [], true)) {
            $query->where('company_code', $company);
        }
        $bounded = min(5000, max(1, $cap));
        $rows = $query->limit($bounded + 1)->get(self::REQUIRED[$table]);
        if ($rows->count() > $bounded) throw new \RuntimeException('READ_LIMIT_TRUNCATED: ' . $table);
        return $rows->all();
    }

    /** @return array<string,list<object>> */
    private function group(array $rows, string $key): array
    {
        $out = [];
        foreach ($rows as $row) $out[(string) $row->{$key}][] = $row;
        return $out;
    }

    private function checkMap(array $maps, array $bridges, array $v11, array $legacy, array $treasury,
        string $company, string $outlet, string $role, string $bank): string
    {
        if (!in_array($role, self::MAPPING_ROLES, true)) return 'UNKNOWN_MAPPING_ROLE';
        if ($role === 'BANK_CASH' && $bank === '') return 'BANK_TREASURY_ID_MISSING';
        $matched = [];
        foreach ($maps as $m) {
            if ($m->role !== $role || (string) $m->treasury_account_id !== ($role === 'BANK_CASH' ? $bank : '')) continue;
            if ((string) ($m->outlet_id ?? '') !== '' && (string) $m->outlet_id !== $outlet) continue;
            $matched[] = $m;
        }
        if (!$matched) return 'MISSING_I14_ROLE_MAPPING';
        usort($matched, static fn ($a, $b): int => (int) (bool) $b->outlet_id <=> (int) (bool) $a->outlet_id);
        $chosen = $matched[0];
        $coa = $v11[(string) $chosen->v11_coa_id] ?? null;
        if (!$coa || (string) $coa->company_code !== $company || !$coa->is_active || !$coa->is_postable || $coa->is_header) {
            return 'I14_V11_COA_INVALID';
        }
        foreach ($bridges[(string) $coa->id] ?? [] as $bridge) {
            $old = $legacy[(string) $bridge->legacy_coa_id] ?? null;
            if (!$old || !$old->is_active || !$old->is_postable || $old->code !== $coa->code) continue;
            if ($role === 'BANK_CASH') {
                $account = $treasury[$bank] ?? null;
                if (!$account || (string) $account->finance_coa_id !== (string) $old->id) continue;
            }
            return 'OK';
        }
        return 'I14_COA_GL_CROSSWALK_INVALID';
    }

    private function cents(mixed $value): int
    {
        $raw = trim((string) $value);
        if (!preg_match('/^-?\d{1,16}(?:\.\d{1,2})?$/D', $raw)) return -1;
        $neg = str_starts_with($raw, '-');
        if ($neg) $raw = substr($raw, 1);
        [$whole, $fraction] = array_pad(explode('.', $raw, 2), 2, '');
        $c = ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
        return $neg ? -$c : $c;
    }

    private function finding(array &$out, string $code, string $severity, ?string $id, string $note, string $next = ''): void
    {
        $out[] = ['code' => $code, 'severity' => $severity, 'request_id' => $id,
            'explanation' => $note, 'next_step' => $next !== '' ? $next : null];
    }

    private function matrixCatalog(): array
    {
        $expected = ['finance.purchasing_posting.view', 'finance.purchasing_posting.create',
            'finance.purchasing_posting.post', 'finance.general_posting.view', 'finance.general_posting.post'];
        if (!Schema::hasTable('permissions') || !Schema::hasTable('access_menus')) {
            return ['status' => 'CATALOG_NOT_AVAILABLE', 'web_permissions_missing' => $expected, 'menus' => []];
        }
        if (array_diff(self::OPTIONAL['permissions'], Schema::getColumnListing('permissions'))
            || array_diff(self::OPTIONAL['access_menus'], Schema::getColumnListing('access_menus'))) {
            return ['status' => 'CATALOG_SCHEMA_REVIEW', 'web_permissions_missing' => [], 'menus' => []];
        }
        $actual = DB::table('permissions')->where('guard_name', 'web')
            ->whereIn('name', $expected)->pluck('name')->all();
        $menus = DB::table('access_menus')->whereIn('code', ['finance-purchasing-posting', 'finance-general-posting'])
            ->get(['code', 'permission_view', 'is_active'])->map(static fn ($m): array => [
                'code' => (string) $m->code, 'permission_view' => (string) $m->permission_view,
                'is_active' => (bool) $m->is_active,
            ])->all();
        $missing = array_values(array_diff($expected, $actual));
        return ['status' => !$missing && count($menus) === 2 ? 'CATALOG_PRESENT' : 'CATALOG_REVIEW_REQUIRED',
            'web_permissions_missing' => $missing, 'menus' => $menus,
            'note' => 'Katalog saja; grant user/role tetap dikelola melalui Access Matrix User Management.'];
    }

    private function resultStatus(array $issues, int $count, bool $truncated): string
    {
        if ($count === 0) return 'NO_ROWS_IN_SCOPE';
        if ($truncated) return 'REVIEW_REQUIRED';
        foreach ($issues as $issue) if (in_array($issue['severity'], ['BLOCKER', 'CRITICAL', 'WARNING'], true)) return 'REVIEW_REQUIRED';
        return 'NO_DRIFT_IN_SAMPLED_ROWS';
    }

    private function out(string $company, ?string $id, int $limit, array $rows, array $issues,
        array $schema, array $code, int $scanned, bool $truncated, string $status): array
    {
        $counts = [];
        foreach ($issues as $issue) $counts[$issue['code']] = ($counts[$issue['code']] ?? 0) + 1;
        ksort($counts);
        return [
            'contract' => 'ERP-PD-FIX-V1-I24', 'mode' => 'READ_ONLY', 'status' => $status,
            'scope' => ['company_code' => $company, 'request_id' => $id, 'max_requests' => $limit,
                'scanned' => $scanned, 'truncated' => $truncated, 'is_database_wide' => false],
            'schema' => $schema, 'code_contract' => $code, 'finding_counts' => $counts,
            'matrix_catalog' => $this->matrixCatalog(),
            'findings' => $issues, 'records' => $rows,
            'next_iteration' => 'I25 requires approved I24 runtime review; never post GL from this CLI.',
            'runtime_http_verified' => false, 'database_writes' => 0,
        ];
    }
}
