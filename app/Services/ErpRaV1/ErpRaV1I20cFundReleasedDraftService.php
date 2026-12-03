<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Services\ErpPdFixV1\I26AdvanceHandoffService;
use App\Services\PurchasingV2\FundRequestV2I12BankGateService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * I20-C: one verified bank release => one GP DRAFT (prepayment OR AP payment).
 * No settlement backfill, no legacy Treasury write, and never automatic GL POST.
 */
final class ErpRaV1I20cFundReleasedDraftService
{
    private const LINKS = 'erp_ra_i20c_transfer_gp_links';
    private const PT = ['BKJB', 'MDMF'];
    private const LATER_STAGES = [
        'FUNDS_RELEASED', 'REALIZATION_SUBMITTED', 'REALIZATION_CORRECTION_REQUIRED',
        'SHORTFALL_APPROVAL', 'SHORTFALL_RELEASED', 'SURPLUS_RETURN_PENDING',
        'SURPLUS_RETURN_VERIFICATION', 'TAX_DOCUMENTS_REQUIRED',
        'FINAL_REVIEW', 'FINAL_APPROVAL', 'GR_COMPLETED',
    ];

    public function __construct(
        private readonly I26AdvanceHandoffService $proof,
        private readonly FundRequestV2I12BankGateService $bankGate,
        private readonly I12I13R02UniversalTemplateService $templates,
        private readonly ErpRaV1I20NativeDraftAdapter $general,
    ) {}

    private static function ready(): void
    {
        foreach ([self::LINKS, 'erp_ra_i20b_po_accrual_links',
            'pur_v2_requests', 'pur_v2_purchase_orders', 'pur_v2_disbursements',
            'pur_v2_request_events', 'pur_v2_ap_liabilities',
            'finance_treasury_accounts', 'finance_v11_company_coas',
            'finance_general_postings',
            'finance_general_posting_journals', 'finance_journal_entries',
            'finance_v11_i14_events', 'finance_treasury_transactions'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new InvalidArgumentException('I20-C schema belum lengkap: '.$table);
            }
        }
    }

    private static function amount(mixed $input): string
    {
        $value = trim((string) $input);
        if (preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $value) !== 1) {
            throw new InvalidArgumentException('Nominal transfer tidak valid.');
        }
        [$integer, $dec] = array_pad(explode('.', $value, 2), 2, '');
        $normalized = (ltrim($integer, '0') ?: '0').'.'.str_pad($dec, 2, '0');
        if ($normalized === '0.00') throw new InvalidArgumentException('Nominal tidak boleh nol.');
        return $normalized;
    }

    /** Never throw into the successful Purchasing transfer request. */
    public function afterRelease(string $company, string $id, ?string $actorId): array
    {
        try {
            $result = $this->stage($company, $id, $actorId, false);
            if ($result['status'] === 'PENDING_FINANCE_REVIEW') {
                Log::warning('ERP_RA_V1_I20C_TRANSFER_GP_PENDING', [
                    'company_code' => $company, 'request_id' => $id,
                    'blocker_count' => count($result['blockers'] ?? []),
                ]);
            }
            return $result;
        } catch (Throwable $error) {
            Log::warning('ERP_RA_V1_I20C_TRANSFER_GP_RETRY_REQUIRED', [
                'company_code' => $company, 'request_id' => $id,
                'exception_type' => class_basename($error),
            ]);
            return ['contract' => 'ERP-RA-V1-I20C', 'status' => 'PENDING_FINANCE_REVIEW',
                'gp_drafts_created' => 0, 'auto_post_gl' => false, 'gl_posted' => false];
        }
    }

    /** A posted I20-B accrual AND one live posted GL journal prove AP exists in GL. */
    private static function postedAccrual(string $company, string $id, ?string $outlet): bool
    {
        $link = DB::table('erp_ra_i20b_po_accrual_links')->where('request_id', $id)
            ->where('company_code', $company)->first(['general_posting_id']);
        if (!$link) return false;
        $gp = DB::table('finance_general_postings')->where('id', $link->general_posting_id)
            ->where('company_code', $company)->where('status', 'POSTED')->first();
        if (!$gp || (string) ($gp->outlet_id ?? '') !== (string) ($outlet ?? '')) return false;
        $live = DB::table('finance_general_posting_journals as l')
            ->join('finance_journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->where('l.general_posting_id', $gp->id)
            ->where('l.posting_version', $gp->posting_version)
            ->whereNull('l.reversal_journal_id')
            ->where('j.company_code', $company)->where('j.status', 'POSTED')
            ->get(['j.id', 'j.total_debit', 'j.total_credit']);
        return $live->count() === 1
            && self::amount($live->first()->total_debit) === self::amount($live->first()->total_credit);
    }

    /** Read-only operator preflight. Historical documents never stage automatically. */
    public function preview(string $company, string $id, bool $historical = false): array
    {
        self::ready();
        if (!in_array($company, self::PT, true)
            || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $id) !== 1) {
            throw new InvalidArgumentException('PT / ULID Pengajuan Dana tidak valid.');
        }
        $request = DB::table('pur_v2_requests')->where('id', $id)
            ->where('company_code', $company)->first([
                'id', 'request_number', 'company_code', 'outlet_id',
                'category_code', 'mode', 'status',
            ]);
        if (!$request || (string) $request->mode !== 'PENGAJUAN') {
            throw new InvalidArgumentException('Pengajuan Dana tidak tersedia dalam PT ini.');
        }
        $blocks = [];
        if (!$historical && (string) $request->status !== 'FUNDS_RELEASED') {
            $blocks[] = 'Draft otomatis hanya untuk transfer yang baru RELEASED.';
        }
        if ($historical && !in_array((string) $request->status, self::LATER_STAGES, true)) {
            $blocks[] = 'Dokumen belum mempunyai lifecycle Fund Released yang sah.';
        }
        $orders = DB::table('pur_v2_purchase_orders')->where('request_id', $id)->limit(2)->get();
        $transfers = DB::table('pur_v2_disbursements')->where('request_id', $id)->limit(2)->get();
        $po = $orders->count() === 1 ? $orders->first() : null;
        $transfer = $transfers->count() === 1 ? $transfers->first() : null;
        if (!$po || !$transfer) $blocks[] = 'Harus ada tepat satu PO dan satu transfer untuk PR ini.';
        $link = DB::table(self::LINKS)->where('request_id', $id)->first();
        if ($link) {
            // Later lifecycle statuses do not cancel an already linked bank draft.
            $blocks = array_values(array_filter($blocks, static fn (string $m): bool =>
                $m !== 'Draft otomatis hanya untuk transfer yang baru RELEASED.'));
            $gp = DB::table('finance_general_postings')->where('id', $link->general_posting_id)
                ->first(['id','company_code','outlet_id','status']);
            if (!$gp || (string) $gp->company_code !== $company
                || (string) ($gp->outlet_id ?? '') !== (string) ($request->outlet_id ?? '')
                || (string) $link->disbursement_id !== (string) ($transfer?->id ?? '')
                || (string) $link->company_code !== $company) {
                $blocks[] = 'Link GP sumber transfer perlu rekonsiliasi.';
            }
            return [
                'contract' => 'ERP-RA-V1-I20C', 'company_code' => $company,
                'request_id' => $id, 'status' => $blocks ? 'REVIEW_REQUIRED' : 'ALREADY_STAGED',
                'leg_code' => (string) $link->leg_code, 'general_posting_id' => $gp?->id,
                'gp_status' => $gp?->status, 'ready' => false, 'blockers' => $blocks,
                'gp_drafts_created' => 0, 'database_writes' => 0, 'gl_posted' => false,
            ];
        }
        $amount = null;
        // ERP_RA_V1_I20F_HF01: canonical Treasury BANK is the authoritative bank CoA, never an unrelated template bank.
        $canonicalBank = null;
        $bankId = $transfer ? (string) $transfer->funding_treasury_account_id : '';
        if ($po && $transfer) {
            if ((string) $po->company_code !== $company
                || (string) $po->status !== 'RELEASED'
                || (string) $transfer->company_code !== $company
                || (string) $transfer->status !== 'RELEASED'
                || (string) $po->id !== (string) $transfer->purchase_order_id) {
                $blocks[] = 'PO/transfer RELEASED atau scope PT tidak konsisten.';
            }
            $event = DB::table('pur_v2_request_events')->where('id', $transfer->release_event_id)
                ->where('request_id', $id)->where('action_code', 'RECORD_RELEASE')->first(['id','actor_user_id']);
            if (!$event || (string) $event->actor_user_id !== (string) $transfer->released_by_user_id) {
                $blocks[] = 'Event transfer tidak sesuai aktor atau dokumen.';
            }
            try {
                $amount = self::amount($transfer->amount);
                if ($amount !== self::amount($po->estimated_total)) {
                    $blocks[] = 'Nilai PO dan transfer berbeda; butuh rekonsiliasi.';
                }
            } catch (Throwable $error) { $blocks[] = 'Nilai transfer/PO tidak valid.'; }
            try {
                $this->proof->assertProofIntegrity($transfer, $id);
                $this->proof->assertNoTreasuryDuplicate($transfer);
            } catch (Throwable $error) {
                // ERP_RA_V1_I20F_HF01: keep all I26 private proof/approval/duplicate checks intact.
                $message = $error->getMessage();
                $blocks[] = str_contains($message, 'Referensi bank sudah tercatat')
                    ? 'Referensi transfer bank duplikat di Treasury. Rekonsiliasi dahulu.'
                    : (str_contains($message, 'Bukti transfer hilang/berubah')
                        ? 'File bukti transfer atau SHA256 tidak cocok; periksa bukti privat.'
                        : (str_contains($message, 'PO, Finance Review')
                            ? 'Snapshot persetujuan atau pemilihan bank transfer tidak konsisten.'
                            : 'Bukti transfer, approval atau rekening perlu diverifikasi di Treasury.'));
            }
            // HF03-A: V11 BANK is selected by physical Treasury bank identity, without legacy GL bridge.
            try {
                $canonicalBank = app(\App\Services\ErpRaV1\I18CTreasuryBankService::class)
                    ->assertNativeV11Ready($company, $bankId,
                        'PURCHASE_ORDER', (string) $request->category_code, 'BANK_CASH');
            } catch (Throwable $error) {
                $blocks[] = 'Mapping COA V11 BANK_CASH khusus rekening Treasury belum READY.';
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', (string) $transfer->transferred_on) !== 1
                || (string) $transfer->transferred_on > now('Asia/Jakarta')->toDateString()) {
                $blocks[] = 'Tanggal transfer bank tidak valid.';
            }
        }
        foreach (['erp_ra_i11_hf05_gp_links', 'erp_ra_i11_hf06a_gp_links'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->where('request_id', $id)->exists()) {
                $blocks[] = 'GP Policy B/Prepayment existing harus direkonsiliasi sebelum draft I20-C.';
            }
        }
        if (DB::table('finance_v11_i14_events')->where('request_id', $id)
            ->whereIn('stage', ['ADVANCE','SHORTFALL_ADVANCE','SURPLUS_REFUND'])
            ->whereNotNull('general_posting_id')->exists()) {
            $blocks[] = 'Jurnal I14 Bank/Advance untuk transfer ini sudah terbentuk.';
        }
        $i20bId = DB::table('erp_ra_i20b_po_accrual_links')->where('request_id', $id)
            ->where('company_code', $company)->value('general_posting_id');
        if (DB::table('finance_general_postings')->where('company_code', $company)
            ->where('reference_no', $request->request_number)
            ->whereIn('status', ['DRAFT','POSTED'])
            ->when($i20bId, static fn ($q) => $q->where('id', '<>', $i20bId))->exists()) {
            $blocks[] = 'Sudah ada GP lain dengan referensi PR yang sama.';
        }
        $isPostedAp = self::postedAccrual($company, $id, $request->outlet_id);
        $leg = $isPostedAp ? 'AP_PAYMENT' : 'PREPAYMENT_TRANSFER';
        $bank = DB::table('finance_treasury_accounts')->where('id', $bankId)
            ->where('company_code', $company)->where('is_active', true)
            ->where('account_type', 'BANK')->first(['id','finance_coa_id']);
        if (!$bank) $blocks[] = 'Rekening Treasury BANK tidak ditemukan dalam PT.';
        $roles = [];
        $lines = [];
        if ($amount !== null && $bank) {
            try {
                $resolved = $this->templates->resolveForPostingSystem(
                    $company, 'PURCHASE_ORDER', (string) $request->category_code, $bankId);
                // HF03-A: BANK follows the READY Treasury identity and PT V11 CoA.
                // Only AP_PO / PO_PREPAYMENT uses the PURCHASE_ORDER template.
                $roles['BANK_CASH'] = $canonicalBank['v11_coa_id'] ?? null;
                if (!$roles['BANK_CASH']) $blocks[] = 'Rekening sumber belum memiliki CoA BANK perusahaan READY.';
                $debitRole = $isPostedAp ? 'AP_PO' : 'PO_PREPAYMENT';
                $roles[$debitRole] = $resolved['resolved_roles'][$debitRole]['company_coa_id'] ?? null;
                if (!$roles[$debitRole]) $blocks[] = 'Mapping CoA '.$debitRole.' belum dilengkapi di /finance/mapping-coa.';
                if ($roles['BANK_CASH'] && $roles[$debitRole]
                    && (string) $roles['BANK_CASH'] === (string) $roles[$debitRole]) {
                    $blocks[] = 'Akun BANK dan akun debit tidak boleh sama.';
                }
                if (!in_array(null, $roles, true) && count(array_unique($roles)) === 2) {
                    $lines = [
                        ['v11_coa_id' => $roles[$debitRole], 'debit' => $amount,
                            'credit' => '0.00', 'description' => $isPostedAp
                                ? 'Pelunasan utang PO' : 'Uang muka pembelian PO'],
                        ['v11_coa_id' => $roles['BANK_CASH'], 'debit' => '0.00',
                            'credit' => $amount, 'description' => 'Pembayaran BANK dari bukti transfer'],
                    ];
                    $this->general->prepare($company, $request->outlet_id ?: null, $lines);
                }
            } catch (Throwable $error) {
                $blocks[] = 'Mapping COA V11 PT atau rekening Treasury belum siap.';
                $lines = [];
            }
        }
        $fingerprint = hash('sha256', json_encode([
            $company, $id, $po?->id, $transfer?->id, $transfer?->release_event_id,
            $bankId, $transfer?->bank_transfer_reference, $transfer?->proof_sha256,
            $transfer?->amount, $transfer?->transferred_on, $leg, $roles,
        ], JSON_THROW_ON_ERROR));
        return [
            'contract' => 'ERP-RA-V1-I20C', 'company_code' => $company, 'request_id' => $id,
            'request_number' => (string) $request->request_number, 'po_id' => $po?->id,
            'disbursement_id' => $transfer?->id, 'release_event_id' => $transfer?->release_event_id,
            'bank_id' => $bankId, 'bank_reference' => $transfer?->bank_transfer_reference,
            'proof_sha256' => $transfer?->proof_sha256, 'business_date' => $transfer?->transferred_on,
            'outlet_id' => $request->outlet_id, 'source_status' => (string) $request->status,
            'leg_code' => $leg, 'amount' => $amount, 'fingerprint' => $fingerprint, 'lines' => $lines,
            'status' => !$blocks && count($lines) === 2 ? 'READY_TO_DRAFT' : 'BLOCKED',
            'ready' => !$blocks && count($lines) === 2,
            'blockers' => array_values(array_unique($blocks)),
            'posting_hold' => 'I20D_BANK_PROOF_CUTOFF_SETTLEMENT',
            'database_writes' => 0, 'gp_drafts_created' => 0, 'gl_posted' => false,
        ];
    }

    public function stage(string $company, string $id, ?string $actorId, bool $historical): array
    {
        return DB::transaction(function () use ($company, $id, $actorId, $historical): array {
            $lock = DB::table('pur_v2_requests')->where('id', $id)
                ->where('company_code', $company)->lockForUpdate()->first(['id']);
            if (!$lock) throw new InvalidArgumentException('PR tidak tersedia pada PT ini.');
            $preview = $this->preview($company, $id, $historical);
            if ($preview['status'] === 'ALREADY_STAGED') {
                return ['contract' => 'ERP-RA-V1-I20C', 'status' => 'SKIP_IDENTICAL',
                    'general_posting_id' => $preview['general_posting_id'],
                    'gp_drafts_created' => 0, 'gl_posted' => false];
            }
            if (!$preview['ready']) {
                return ['contract' => 'ERP-RA-V1-I20C', 'status' => 'PENDING_FINANCE_REVIEW',
                    'blockers' => $preview['blockers'], 'gp_drafts_created' => 0, 'gl_posted' => false];
            }
            $gp = $this->general->stage([
                'company_code' => $company, 'outlet_id' => $preview['outlet_id'],
                'source_module' => 'TRANSFER',
                'source_identity' => 'ERP_RA_I20C:'.$preview['leg_code'].':'.$preview['disbursement_id'],
                'business_date' => $preview['business_date'],
                'journal_date' => $preview['business_date'], 'marking' => 'UNMARKING',
                'reference_no' => $preview['request_number'],
                'description' => $preview['leg_code'].' PO '.$preview['po_id'].' (review bukti/cutoff)',
                'lines' => $preview['lines'],
            ], $actorId);
            if (($gp['status'] ?? '') !== 'DRAFT') {
                throw new InvalidArgumentException('General Posting transfer tidak menghasilkan DRAFT.');
            }
            DB::table(self::LINKS)->insert([
                'id' => (string) Str::ulid(), 'company_code' => $company,
                'request_id' => $id, 'purchase_order_id' => $preview['po_id'],
                'disbursement_id' => $preview['disbursement_id'],
                'release_event_id' => $preview['release_event_id'],
                'general_posting_id' => $gp['general_posting_id'],
                'treasury_account_id' => $preview['bank_id'],
                'bank_reference_sha256' => hash('sha256', strtoupper(trim((string) $preview['bank_reference']))),
                'proof_sha256' => $preview['proof_sha256'],
                'leg_code' => $preview['leg_code'],
                'source_fingerprint' => $preview['fingerprint'],
                'mapping_snapshot_sha256' => hash('sha256', json_encode($preview['lines'], JSON_THROW_ON_ERROR)),
                'trigger_origin' => $historical ? 'OPERATOR_CLI' : 'FUND_RELEASED_AFTER_COMMIT',
                'source_actor_user_id' => $actorId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return ['contract' => 'ERP-RA-V1-I20C', 'status' => 'DRAFT_CREATED',
                'request_id' => $id, 'company_code' => $company,
                'general_posting_id' => $gp['general_posting_id'],
                'leg_code' => $preview['leg_code'],
                'gp_drafts_created' => 1, 'gl_posted' => false, 'auto_post_gl' => false,
                'posting_hold' => 'I20D_BANK_PROOF_CUTOFF_SETTLEMENT'];
        }, 3);
    }
}
