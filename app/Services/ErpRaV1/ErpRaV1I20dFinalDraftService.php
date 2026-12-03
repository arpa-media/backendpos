<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Domain\PurchasingV2\FundRequestV2FinalContract as Money;
use App\Services\PurchasingV2\FundRequestV2I12BankGateService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * I20-D: immutable acceptance/reimbursement source -> append-only, balanced GP DRAFT legs.
 * No source updates, no legacy ledger writer, no implicit GL POST or status reversal.
 */
final class ErpRaV1I20dFinalDraftService
{
    private const LINKS = 'erp_ra_i20d_gp_links';
    private const COMPANIES = ['BKJB', 'MDMF'];
    private const PURCHASE = 'PURCHASE';
    private const RB_ACCRUAL = 'REIMBURSE_ACCRUAL';
    private const RB_PAYMENT = 'REIMBURSE_PAYMENT';

    public function __construct(
        private readonly ErpRaV1I20NativeDraftAdapter $gp,
        private readonly I12I13R02UniversalTemplateService $maps,
        private readonly FundRequestV2I12BankGateService $bankGate,
    ) {}

    private static function cents(mixed $amount): int
    {
        $text = trim((string) $amount);
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $text)) {
            throw new InvalidArgumentException('Nominal sumber harus dua desimal, tanpa tanda negatif.');
        }
        [$whole, $decimal] = array_pad(explode('.', $text, 2), 2, '');
        return ((int) $whole) * 100 + (int) str_pad($decimal, 2, '0');
    }

    private static function money(int $cents): string
    {
        if ($cents < 0) throw new InvalidArgumentException('Saldo jurnal negatif.');
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function line(string $account, int $debit, int $credit, string $memo): array
    {
        if (($debit <= 0 && $credit <= 0) || ($debit > 0 && $credit > 0)) {
            throw new InvalidArgumentException('Baris GP harus tepat satu sisi.');
        }
        return ['v11_coa_id' => $account, 'debit' => self::money($debit),
            'credit' => self::money($credit), 'description' => $memo];
    }

    private static function required(): void
    {
        foreach ([self::LINKS, 'erp_ra_i20b_po_accrual_links', 'erp_ra_i20c_transfer_gp_links',
            'pur_v2_requests', 'pur_v2_i12_completions', 'pur_v2_i12_posting_intents',
            'pur_v2_i11_acceptance_drafts', 'pur_v2_purchase_orders', 'pur_v2_disbursements',
            'pur_v2_reimbursements', 'pur_v2_reimbursement_payouts', 'pur_v2_shortfalls',
            'pur_v2_surplus_returns', 'pur_v2_surplus_return_proofs',
            'finance_general_postings', 'finance_general_posting_journals',
            'finance_v11_i14_events', 'finance_v11_company_coas',
            'finance_treasury_accounts'] as $table) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException('I20-D table belum siap: '.$table);
        }
    }

    private static function doc(string $company, string $id, string $mode): object
    {
        self::required();
        if (!in_array($company, self::COMPANIES, true)
            || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $id) !== 1) {
            throw new InvalidArgumentException('PT atau ULID tidak valid.');
        }
        $doc = DB::table('pur_v2_requests')->where('id', $id)
            ->where('company_code', $company)->where('mode', $mode)->first();
        if (!$doc) throw new InvalidArgumentException('Dokumen bukan milik PT/mode ini.');
        return $doc;
    }

    private function role(string $company, string $process, string $category, string $role, string $bank = ''): string
    {
        $resolved = $this->maps->resolveForPostingSystem($company, $process, $category, $bank);
        $account = (string) ($resolved['resolved_roles'][$role]['company_coa_id'] ?? '');
        if ($account === '') throw new InvalidArgumentException('Mapping CoA '.$role.' belum tersedia.');
        return $account;
    }

    /** An ASSET account is not necessarily input VAT; fail closed against BANK/prepayment. */
    private static function assertInputVatAccount(string $company, string $account): void
    {
        $coa = DB::table('finance_v11_company_coas')->where('id', $account)
            ->where('company_code', $company)->where('is_active', true)
            ->where('is_postable', true)->where('is_header', false)
            ->first(['name', 'account_type', 'normal_balance']);
        $name = strtoupper((string) ($coa?->name ?? ''));
        if (!$coa || !in_array((string) $coa->account_type, ['ASSET', 'TAX'], true)
            || strtoupper((string) $coa->normal_balance) !== 'DEBIT'
            || preg_match('/PPN|PAJAK\s+MASUKAN|INPUT\s+VAT|VAT\s+INPUT/u', $name) !== 1
            || preg_match('/\b(?:BANK|BCA|BRI|BNI|MANDIRI|KAS|CASH|UANG\s+MUKA|PIUTANG)\b/u', $name) === 1) {
            throw new InvalidArgumentException('PUR_TAX_INPUT harus CoA V11 PPN Masukan yang aktif dan debit-normal, bukan BANK/uang muka.');
        }
    }

    private function bank(string $company, string $process, string $category, string $bankId, string $role): string
    {
        // ERP_RA_V1_I20F_HF01: one canonical BANK authority for prepayment, shortfall, surplus and reimburse.
        // HF03-A: Keep bank/PT/identity checks in I18-C; no legacy GL bridge dependency.
        if ($bankId === '') throw new InvalidArgumentException('Pilih rekening BANK yang benar pada Finance Treasury.');
        $source = app(\App\Services\ErpRaV1\I18CTreasuryBankService::class)
            ->assertNativeV11Ready($company, $bankId, $process, $category, $role);
        $account = (string) ($source['v11_coa_id'] ?? '');
        if ($account === '') throw new InvalidArgumentException('CoA BANK Perusahaan belum terhubung ke Treasury.');
        return $account;
    }

    private static function evidence(string $path, string $sha): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $sha) || str_contains($path, '..')
            || !str_starts_with($path, 'purchasing-v2/')) {
            throw new InvalidArgumentException('Path/SHA bukti bukan kontrak privat.');
        }
        $disk = Storage::disk('local');
        $absolute = $disk->path($path);
        if (!is_file($absolute) || is_link($absolute) || !$disk->exists($path)
            || !hash_equals($sha, (string) hash_file('sha256', $absolute))) {
            throw new InvalidArgumentException('Bukti privat hilang atau berubah; GP ditahan.');
        }
    }

    private static function competing(string $id): void
    {
        foreach (['erp_ra_i11_hf05_gp_links', 'erp_ra_i11_hf06a_gp_links'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->where('request_id', $id)->exists()) {
                throw new InvalidArgumentException('GP Policy B lama sudah ada; butuh rekonsiliasi.');
            }
        }
        if (DB::table('finance_v11_i14_events')->where('request_id', $id)
            ->whereNotNull('general_posting_id')->exists()) {
            throw new InvalidArgumentException('Ada GP I14; cegah double posting.');
        }
    }

    private static function sourceGp(string $table, string $company, string $id): object
    {
        $link = DB::table($table)->where('company_code', $company)->where('request_id', $id)->first();
        if (!$link) throw new InvalidArgumentException('GP I20-B/I20-C belum terbentuk.');
        $gp = DB::table('finance_general_postings')->where('id', $link->general_posting_id)
            ->where('company_code', $company)->first();
        $meta = $gp ? json_decode((string) $gp->metadata, true) : null;
        if (!$gp || $gp->status !== 'DRAFT' || (int) $gp->posting_version !== 0
            || !is_array($meta) || !empty($meta['manual_correction'])
            || DB::table('finance_general_posting_journals')->where('general_posting_id', $gp->id)->exists()) {
            throw new InvalidArgumentException('GP sumber pernah diubah/POST; perlu pemeriksaan Finance.');
        }
        return (object) ['link' => $link, 'gp' => $gp, 'meta' => $meta];
    }

    private function append(array &$legs, string $code, string $eventId, string $date, array $lines, string $sourceSha): void
    {
        if (count($lines) < 2) throw new InvalidArgumentException('GP leg harus punya minimal dua baris.');
        $legs[$code] = ['code' => $code, 'event_id' => $eventId,
            'business_date' => $date, 'lines' => $lines, 'source_sha256' => $sourceSha];
    }

    /**
     * Locked I12 snapshot only. A tax/difference draft is an ADJUSTMENT to I20-B,
     * never a second full recognition of the same expense.
     */
    private function purchase(string $company, string $id, object $doc): array
    {
        if ((string) $doc->status !== 'GR_COMPLETED') {
            throw new InvalidArgumentException('Realisasi belum menjadi I12 GR/SA COMPLETED.');
        }
        self::competing($id);
        if (DB::table('pur_v2_goods_receipts')->where('request_id', $id)->exists()
            || DB::table('pur_v2_finance_settlements')->where('request_id', $id)->exists()) {
            throw new InvalidArgumentException('Completion legacy dan I12 tidak boleh dicampur.');
        }
        $completion = DB::table('pur_v2_i12_completions')->where('request_id', $id)
            ->where('company_code', $company)->where('status', 'COMPLETED')->first();
        $draft = $completion ? DB::table('pur_v2_i11_acceptance_drafts')
            ->where('id', $completion->draft_id)->where('request_id', $id)
            ->where('company_code', $company)->where('status', 'COMPLETED')->first() : null;
        if (!$completion || !$draft
            || !hash_equals((string) $draft->snapshot_sha256, (string) $completion->locked_snapshot_sha256)) {
            throw new InvalidArgumentException('Completion I12/snapshot I11 tidak sah.');
        }
        $completionEvent = DB::table('pur_v2_request_events')
            ->where('id', $completion->completion_event_id)->where('request_id', $id)
            ->where('action_code', 'I12_ACCEPTANCE_COMPLETE')->first(['id']);
        if (!$completionEvent || (string) $completion->completed_on > now('Asia/Jakarta')->toDateString()) {
            throw new InvalidArgumentException('Event atau tanggal I12 completion tidak konsisten.');
        }
        $snapshot = json_decode((string) $draft->locked_snapshot, true);
        if (!is_array($snapshot)
            || (string) ($snapshot['company_code'] ?? '') !== $company
            || (string) ($snapshot['request_id'] ?? '') !== $id
            || (string) ($snapshot['category_code'] ?? '') !== (string) $doc->category_code) {
            throw new InvalidArgumentException('Snapshot I12 tidak sesuai request/PT.');
        }
        $po = DB::table('pur_v2_purchase_orders')->where('request_id', $id)
            ->where('company_code', $company)->where('status', 'RELEASED')->first();
        $dis = DB::table('pur_v2_disbursements')->where('request_id', $id)
            ->where('company_code', $company)->where('status', 'RELEASED')->first();
        if (!$po || !$dis || (string) $po->id !== (string) $dis->purchase_order_id
            || (string) $snapshot['po_id'] !== (string) $po->id
            || (string) $snapshot['initial_transfer_sha256'] !== (string) $dis->proof_sha256
            || (string) $completion->completed_on < (string) $dis->transferred_on) {
            throw new InvalidArgumentException('PO/Transfer tidak sesuai completion snapshot.');
        }
        $accrual = self::sourceGp('erp_ra_i20b_po_accrual_links', $company, $id);
        $prepay = self::sourceGp('erp_ra_i20c_transfer_gp_links', $company, $id);
        if ((string) $prepay->link->leg_code !== 'PREPAYMENT_TRANSFER'
            || (string) $accrual->link->purchase_order_id !== (string) $po->id
            || (string) $prepay->link->disbursement_id !== (string) $dis->id
            || (string) $accrual->gp->outlet_id !== (string) ($doc->outlet_id ?? '')
            || (string) $prepay->gp->outlet_id !== (string) ($doc->outlet_id ?? '')) {
            throw new InvalidArgumentException('GP sumber bukan prepayment satu PT/outlet yang benar.');
        }
        $initial = self::cents($snapshot['released_amount']);
        $actual = self::cents($snapshot['actual_total']);
        $dpp = self::cents($snapshot['dpp']);
        $vat = self::cents($snapshot['ppn']);
        $pph = self::cents($snapshot['pph']);
        $extra = self::cents($snapshot['additional_amount']);
        $refund = self::cents($snapshot['refund_amount']);
        $estimate = self::cents($po->estimated_total);
        if (self::cents($accrual->gp->amount) !== $estimate
            || self::cents($prepay->gp->amount) !== $initial) {
            throw new InvalidArgumentException('Nilai GP accrual/prepayment berubah sejak source event.');
        }
        if ($pph !== 0) throw new InvalidArgumentException('PPh belum netted dengan pembayaran bank; wajib rekonsiliasi Finance.');
        if ($dpp + $vat !== $actual || $initial + $extra - $refund !== $actual) {
            throw new InvalidArgumentException('DPP/PPN atau sumber dana neto tidak sama dengan realisasi.');
        }
        Money::reconcile(self::money($initial), self::money($actual),
            (string) $snapshot['difference_amount'], (string) $snapshot['classification'],
            self::money($extra), self::money($refund));
        if ($actual !== self::cents($completion->actual_total)
            || (string) $completion->classification !== (string) $snapshot['classification']) {
            throw new InvalidArgumentException('Nilai I12 berbeda dari realisasi terkunci.');
        }
        $intents = DB::table('pur_v2_i12_posting_intents')->where('request_id', $id)->get();
        $expected = ['INITIAL_ADVANCE' => $initial, 'REALIZATION' => $actual];
        if ($extra > 0) $expected['SHORTFALL_ADVANCE'] = $extra;
        if ($refund > 0) $expected['SURPLUS_REFUND'] = $refund;
        if ($intents->count() !== count($expected)) throw new InvalidArgumentException('Jumlah intent I12 tidak sesuai.');
        foreach ($intents as $intent) {
            if (!array_key_exists((string) $intent->leg_code, $expected)
                || (string) $intent->completion_id !== (string) $completion->id
                || (string) $intent->company_code !== $company
                || (string) $intent->status !== 'POLICY_REVIEW_REQUIRED'
                || $intent->general_posting_id
                || !hash_equals((string) $intent->snapshot_sha256, (string) $completion->locked_snapshot_sha256)
                || self::cents($intent->amount) !== $expected[$intent->leg_code]) {
                throw new InvalidArgumentException('Intent I12 pernah dipakai atau mismatch; jangan duplikasi.');
            }
        }
        $category = (string) $doc->category_code;
        $ap = $this->role($company, 'PURCHASE_ORDER', $category, 'AP_PO');
        $cost = $this->role($company, 'PURCHASE_ORDER', $category, 'PO_COST_OR_ASSET');
        $advance = $this->role($company, 'PURCHASE_ORDER', $category, 'PO_PREPAYMENT');
        $tax = $vat > 0 ? $this->role($company, 'PURCHASE_ORDER', $category, 'PUR_TAX_INPUT') : null;
        if ($tax !== null) self::assertInputVatAccount($company, $tax);
        if (count(array_unique(array_filter([$ap, $cost, $advance, $tax]))) !== count(array_filter([$ap, $cost, $advance, $tax]))) {
            throw new InvalidArgumentException('Akun Biaya/AP/Uang Muka/Pajak harus berbeda.');
        }
        // Reject changed mapping: I20-B/C must remain economically aligned to I20-D.
        $aLines = $accrual->meta['v11_i10']['v11_lines'] ?? [];
        $pLines = $prepay->meta['v11_i10']['v11_lines'] ?? [];
        if (($aLines[0]['v11_coa_id'] ?? '') !== $cost || ($aLines[1]['v11_coa_id'] ?? '') !== $ap
            || ($pLines[0]['v11_coa_id'] ?? '') !== $advance) {
            throw new InvalidArgumentException('Mapping source GP I20-B/C sudah berubah; review snapshot CoA.');
        }
        $initialBank = $this->bank($company, 'PURCHASE_ORDER', $category,
            (string) $dis->funding_treasury_account_id, 'BANK_CASH');
        if (($pLines[1]['v11_coa_id'] ?? '') !== $initialBank) {
            throw new InvalidArgumentException('Akun BANK I20-C berbeda dari mapping Treasury saat ini.');
        }
        $legs = [];
        $sha = (string) $completion->locked_snapshot_sha256;
        $date = (string) $completion->completed_on;
        $deltaCost = $dpp - $estimate;
        $deltaAp = $actual - $estimate;
        $adjust = [];
        if ($deltaCost !== 0) $adjust[] = self::line($cost, max($deltaCost, 0), max(-$deltaCost, 0), 'Koreksi biaya PO ke DPP aktual');
        if ($vat > 0) $adjust[] = self::line((string) $tax, $vat, 0, 'PPN Masukan terverifikasi');
        if ($deltaAp !== 0) $adjust[] = self::line($ap, max(-$deltaAp, 0), max($deltaAp, 0), 'Koreksi utang PO ke invoice aktual');
        if (count($adjust) >= 2) $this->append($legs, 'ACCRUAL_ADJUSTMENT',
            (string) $completion->completion_event_id, $date, $adjust, $sha);
        if ($extra > 0) {
            $short = DB::table('pur_v2_shortfalls')->where('request_id', $id)->orderByDesc('round_no')->first();
            if (!$short || $short->status !== 'CONFIRMED'
                || (string) $short->company_code !== $company
                || self::cents($short->confirmed_amount) !== $extra
                || !$short->confirmation_event_id || !$short->release_event_id) {
                throw new InvalidArgumentException('Bukti shortfall belum CONFIRMED.');
            }
            self::evidence((string) $short->proof_storage_path, (string) $short->proof_sha256);
            $bank = $this->bank($company, 'PURCHASE_ORDER', $category,
                (string) $short->funding_treasury_account_id, 'BANK_CASH');
            $this->append($legs, 'SHORTFALL_ADVANCE', (string) $short->confirmation_event_id,
                (string) $short->transferred_on, [
                    self::line($advance, $extra, 0, 'Tambahan uang muka terkonfirmasi'),
                    self::line($bank, 0, $extra, 'Bank transfer shortfall terverifikasi'),
                ], hash('sha256', (string) $short->proof_sha256.'|'.$sha));
        }
        if ($refund > 0) {
            $surplus = DB::table('pur_v2_surplus_returns')->where('request_id', $id)->orderByDesc('round_no')->first();
            $proof = $surplus ? DB::table('pur_v2_surplus_return_proofs')
                ->where('id', $surplus->latest_proof_id)->where('surplus_return_id', $surplus->id)->first() : null;
            if (!$surplus || $surplus->status !== 'VERIFIED' || !$surplus->verify_event_id
                || (string) $surplus->company_code !== $company
                || self::cents($surplus->verified_amount) !== $refund
                || !$proof || $proof->status !== 'VERIFIED') {
                throw new InvalidArgumentException('Bukti pengembalian surplus belum VERIFIED.');
            }
            self::evidence((string) $proof->storage_path, (string) $proof->sha256);
            $bank = $this->bank($company, 'PURCHASE_ORDER', $category,
                (string) $surplus->receiving_treasury_account_id, 'BANK_CASH');
            $this->append($legs, 'SURPLUS_RETURN', (string) $surplus->verify_event_id,
                (string) $surplus->received_on, [
                    self::line($bank, $refund, 0, 'Pengembalian surplus diterima di BANK'),
                    self::line($advance, 0, $refund, 'Pengurangan uang muka atas surplus'),
                ], hash('sha256', (string) $proof->sha256.'|'.$sha));
        }
        $this->append($legs, 'ADVANCE_CLEARING', (string) $completion->completion_event_id,
            $date, [
                self::line($ap, $actual, 0, 'Pelunasan AP dari uang muka setelah GR/SA'),
                self::line($advance, 0, $actual, 'Clearing uang muka PO setelah GR/SA'),
            ], $sha);
        return $legs;
    }

    private function reimburse(string $company, string $id, object $doc, string $type): array
    {
        self::competing($id);
        $reim = DB::table('pur_v2_reimbursements')->where('request_id', $id)->first();
        if (!$reim || !$reim->approved_at || !$reim->finance_reviewer_user_id
            || !$reim->finance_approver_user_id
            || (string) $reim->finance_reviewer_user_id === (string) $reim->finance_approver_user_id
            || !$reim->finance_treasury_account_id) {
            throw new InvalidArgumentException('Approval reimburse belum sah atau terjadi SoD.');
        }
        $amount = self::cents($reim->total_paid);
        if ($amount <= 0) throw new InvalidArgumentException('Nominal reimburse nol.');
        $expense = $this->role($company, 'REIMBURSE', (string) $doc->category_code, 'RB_EXPENSE');
        $ap = $this->role($company, 'REIMBURSE', (string) $doc->category_code, 'RB_AP');
        if ($expense === $ap) throw new InvalidArgumentException('Expense dan AP reimburse harus berbeda.');
        $approved = DB::table('pur_v2_request_events')->where('request_id', $id)
            ->where('action_code', 'APPROVER_APPROVE')->orderByDesc('sequence_no')->first();
        if (!$approved || (string) $approved->actor_user_id !== (string) $reim->finance_approver_user_id) {
            throw new InvalidArgumentException('Event dan aktor Finance Approver reimburse tidak konsisten.');
        }
        $signature = hash('sha256', json_encode([$id,$reim->approved_at,$amount,
            $reim->finance_reviewer_user_id,$reim->finance_approver_user_id], JSON_THROW_ON_ERROR));
        if ($type === self::RB_ACCRUAL) {
            if (!in_array((string) $doc->status, ['APPROVED_FOR_PAYMENT', 'PAID'], true)) {
                throw new InvalidArgumentException('Reimburse belum disetujui untuk dibayar.');
            }
            return ['REIMBURSE_ACCRUAL' => [
                'code' => 'REIMBURSE_ACCRUAL', 'event_id' => (string) $approved->id,
                'business_date' => substr((string) $reim->approved_at, 0, 10),
                'lines' => [self::line($expense, $amount, 0, 'Biaya reimburse terverifikasi'),
                    self::line($ap, 0, $amount, 'Utang reimburse')],
                'source_sha256' => $signature,
            ]];
        }
        if ($type !== self::RB_PAYMENT || (string) $doc->status !== 'PAID') {
            throw new InvalidArgumentException('Reimburse belum PAID.');
        }
        $link = DB::table(self::LINKS)->where('request_id', $id)
            ->where('leg_code', 'REIMBURSE_ACCRUAL')->first();
        $accrualGp = $link ? DB::table('finance_general_postings')
            ->where('id', $link->general_posting_id)->where('company_code', $company)->first() : null;
        if (!$link || !$accrualGp || (string) $accrualGp->status !== 'DRAFT') {
            throw new InvalidArgumentException('Draft pengakuan reimburse belum sah.');
        }
        $payouts = DB::table('pur_v2_reimbursement_payouts')->where('request_id', $id)
            ->where('company_code', $company)->limit(2)->get();
        $payout = $payouts->count() === 1 ? $payouts->first() : null;
        if (!$payout || self::cents($payout->amount) !== $amount
            || (string) $payout->gl_status !== 'NOT_POSTED'
            || !$payout->release_event_id
            || (string) $payout->treasury_account_id !== (string) $reim->finance_treasury_account_id
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', (string) $payout->transferred_on)
            || (string) $payout->transferred_on > now('Asia/Jakarta')->toDateString()) {
            throw new InvalidArgumentException('Payout reimburse/GL legacy tidak konsisten.');
        }
        $release = DB::table('pur_v2_request_events')->where('id', $payout->release_event_id)
            ->where('request_id', $id)->where('action_code', 'RECORD_RELEASE')
            ->first(['actor_user_id']);
        if (!$release || (string) $release->actor_user_id !== (string) $payout->released_by_user_id) {
            throw new InvalidArgumentException('Event dan aktor release reimburse tidak konsisten.');
        }
        if (DB::table('finance_general_postings')->where('source_key', $payout->gl_source_key)->exists()
            || DB::table('finance_journal_entries')->where('source_key', $payout->gl_source_key)->exists()) {
            throw new InvalidArgumentException('Reimburse sudah mempunyai GP/GL legacy; perlu rekonsiliasi.');
        }
        if (DB::table('finance_treasury_transactions')->where('company_code', $company)
            ->where('reference_number', $payout->bank_reference)
            ->whereIn('transaction_type', ['bank_out', 'book_transfer'])
            ->whereNotIn('status', ['CANCELLED','REJECTED'])->exists()) {
            throw new InvalidArgumentException('Bank Out Treasury sudah mencatat referensi reimburse ini.');
        }
        self::evidence((string) $payout->proof_path, (string) $payout->proof_sha256);
        $bank = $this->bank($company, 'REIMBURSE', (string) $doc->category_code,
            (string) $payout->treasury_account_id, 'RB_BANK');
        return ['REIMBURSE_PAYMENT' => [
            'code' => 'REIMBURSE_PAYMENT', 'event_id' => (string) $payout->release_event_id,
            'business_date' => (string) $payout->transferred_on,
            'lines' => [self::line($ap, $amount, 0, 'Pelunasan hutang reimburse'),
                self::line($bank, 0, $amount, 'Transfer reimburse via BANK')],
            'source_sha256' => hash('sha256', (string) $payout->proof_sha256.'|'.$signature),
        ]];
    }

    public function preview(string $company, string $id, string $type): array
    {
        $type = strtoupper(trim($type));
        if (!in_array($type, [self::PURCHASE, self::RB_ACCRUAL, self::RB_PAYMENT], true)) {
            throw new InvalidArgumentException('Mode I20-D tidak dikenal.');
        }
        $doc = self::doc($company, $id, $type === self::PURCHASE ? 'PENGAJUAN' : 'REIMBURSE');
        $blockers = [];
        $legs = [];
        try {
            $legs = $type === self::PURCHASE
                ? $this->purchase($company, $id, $doc)
                : $this->reimburse($company, $id, $doc, $type);
            foreach ($legs as $leg) {
                $this->gp->prepare($company, $doc->outlet_id ?: null, $leg['lines']);
                if (count($leg['lines']) > 8) throw new InvalidArgumentException('Terlalu banyak baris adjustment.');
            }
        } catch (Throwable $e) {
            $blockers[] = $e->getMessage();
            $legs = [];
        }
        $allLinked = DB::table(self::LINKS)->where('request_id', $id)->get();
        foreach ($allLinked as $link) {
            if ((string) $link->company_code !== $company || !isset($legs[$link->leg_code])) {
                $blockers[] = 'Ada leg GP I20-D di luar source PT/hasil realisasi. Wajib review, bukan auto-cancel.';
            }
        }
        $linked = $allLinked->whereIn('leg_code', array_keys($legs))->keyBy('leg_code');
        foreach ($linked as $legCode => $link) {
            $gp = DB::table('finance_general_postings')->where('id', $link->general_posting_id)
                ->where('company_code', $company)->first();
            $meta = $gp ? json_decode((string) $gp->metadata, true) : null;
            $snapshot = is_array($meta) ? ($meta['snapshot_lines'] ?? []) : [];
            $expected = $legs[$legCode]['lines'] ?? [];
            $cashLeg = in_array((string) $legCode,
                ['SHORTFALL_ADVANCE', 'SURPLUS_RETURN', 'REIMBURSE_PAYMENT'], true);
            $expectedModule = $cashLeg ? 'TRANSFER' : 'BIAYA';
            $snapshotSame = is_array($snapshot) && count($snapshot) === count($expected);
            if ($snapshotSame) {
                try {
                    foreach ($expected as $index => $line) {
                        $actual = $snapshot[$index] ?? null;
                        if (!is_array($actual)
                            || (string) ($actual['v11_coa_id'] ?? '') !== $line['v11_coa_id']
                            || (string) ($actual['description'] ?? '') !== $line['description']
                            || self::cents($actual['debit'] ?? '') !== self::cents($line['debit'])
                            || self::cents($actual['credit'] ?? '') !== self::cents($line['credit'])) {
                            $snapshotSame = false;
                            break;
                        }
                    }
                } catch (Throwable) {
                    $snapshotSame = false;
                }
            }
            if (!isset($legs[$legCode]) || !$gp || (string) $gp->status !== 'DRAFT'
                || (int) $gp->posting_version !== 0 || $gp->posted_at
                || !is_array($meta) || !empty($meta['manual_correction'])
                || (string) ($meta['posting_mode'] ?? '') !== 'V11_NATIVE_SNAPSHOT'
                || (string) ($meta['source_identity'] ?? '') !== 'ERP_RA_I20D:'.$legCode.':'.$id
                || (string) ($meta['source_module'] ?? '') !== $expectedModule
                || !$snapshotSame
                || DB::table('finance_general_posting_journals')->where('general_posting_id', $gp->id)->exists()
                || (string) $link->company_code !== $company
                || (string) $link->source_event_id !== (string) $legs[$legCode]['event_id']
                || (string) ($gp->outlet_id ?? '') !== (string) ($doc->outlet_id ?? '')
                || !hash_equals((string) $link->source_sha256, (string) $legs[$legCode]['source_sha256'])
                || !hash_equals((string) $link->mapping_snapshot_sha256,
                    hash('sha256', json_encode($legs[$legCode]['lines'], JSON_THROW_ON_ERROR)))) {
                $blockers[] = 'GP I20-D existing berubah atau berbeda PT/outlet/source. Review Finance.';
            }
        }
        return [
            'contract' => 'ERP-RA-V1-I20D', 'status' => $blockers ? 'BLOCKED'
                : ($legs !== [] && $linked->count() === count($legs) ? 'ALREADY_STAGED' : 'READY_TO_DRAFT'),
            'company_code' => $company, 'request_id' => $id, 'mode' => $type,
            'source_status' => (string) $doc->status, 'legs' => array_values($legs),
            'linked_count' => $linked->count(), 'blockers' => array_values(array_unique($blockers)),
            'ready' => $blockers === [] && $legs !== [],
            'database_writes' => 0, 'gl_posted' => false, 'auto_post_gl' => false,
            'gate' => 'NO_GO_I20F_GL_PARITY',
        ];
    }

    public function stage(string $company, string $id, string $type, ?string $actor): array
    {
        return DB::transaction(function () use ($company, $id, $type, $actor): array {
            $locked = DB::table('pur_v2_requests')->where('id', $id)
                ->where('company_code', $company)->lockForUpdate()->first(['id']);
            if (!$locked) throw new InvalidArgumentException('PR tidak ada pada PT.');
            $pre = $this->preview($company, $id, $type);
            if (!$pre['ready']) return ['status' => 'PENDING_FINANCE_REVIEW', 'blockers' => $pre['blockers'],
                'gp_drafts_created' => 0, 'gl_posted' => false];
            $created = 0;
            $existing = DB::table(self::LINKS)->where('request_id', $id)->get()->keyBy('leg_code');
            foreach ($pre['legs'] as $leg) {
                if (isset($existing[$leg['code']])) continue;
                $cashLeg = in_array((string) $leg['code'],
                    ['SHORTFALL_ADVANCE', 'SURPLUS_RETURN', 'REIMBURSE_PAYMENT'], true);
                $gp = $this->gp->stage([
                    'company_code' => $company,
                    'outlet_id' => DB::table('pur_v2_requests')->where('id', $id)->value('outlet_id'),
                    'source_module' => $cashLeg ? 'TRANSFER' : 'BIAYA',
                    'source_identity' => 'ERP_RA_I20D:'.$leg['code'].':'.$id,
                    'business_date' => $leg['business_date'],
                    'journal_date' => $leg['business_date'], 'marking' => 'UNMARKING',
                    'reference_no' => (string) DB::table('pur_v2_requests')->where('id', $id)->value('request_number'),
                    'description' => $leg['code'].' I20-D: '.$id.' (draft review Finance)',
                    'lines' => $leg['lines'],
                ], $actor);
                if (($gp['status'] ?? '') !== 'DRAFT') {
                    throw new InvalidArgumentException('GP I20-D tidak berada pada DRAFT.');
                }
                DB::table(self::LINKS)->insert([
                    'id' => (string) Str::ulid(), 'company_code' => $company, 'request_id' => $id,
                    'leg_code' => $leg['code'], 'source_event_id' => $leg['event_id'],
                    'general_posting_id' => $gp['general_posting_id'],
                    'source_sha256' => $leg['source_sha256'],
                    'mapping_snapshot_sha256' => hash('sha256', json_encode($leg['lines'], JSON_THROW_ON_ERROR)),
                    'source_actor_user_id' => $actor, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $created++;
            }
            return ['contract' => 'ERP-RA-V1-I20D', 'status' => $created ? 'DRAFT_CREATED' : 'SKIP_IDENTICAL',
                'request_id' => $id, 'company_code' => $company,
                'gp_drafts_created' => $created, 'gl_posted' => false, 'auto_post_gl' => false,
                'gate' => 'NO_GO_I20F_GL_PARITY'];
        }, 3);
    }

    /** Source transaction is committed already. Missing CoA must never undo acceptance/payout. */
    public function afterEvent(string $company, string $id, string $type, ?string $actor): void
    {
        try {
            $outcome = $this->stage($company, $id, $type, $actor);
            if (($outcome['status'] ?? '') === 'PENDING_FINANCE_REVIEW') {
                Log::warning('ERP_RA_V1_I20D_GP_DRAFT_PENDING', [
                    'company_code' => $company, 'request_id' => $id, 'type' => $type,
                    'blocker_count' => count($outcome['blockers'] ?? []),
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('ERP_RA_V1_I20D_GP_DRAFT_RETRY_REQUIRED', [
                'company_code' => $company, 'request_id' => $id, 'type' => $type,
                'exception_type' => class_basename($e),
            ]);
        }
    }
}
