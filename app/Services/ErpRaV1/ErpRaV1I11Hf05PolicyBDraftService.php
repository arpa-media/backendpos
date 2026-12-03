<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Domain\PurchasingV2\FundRequestV2FinalContract as Money;
use App\Services\ErpPdFixV1\{I25PoCommitmentReadService, I26AdvanceHandoffService};
use App\Services\ErpV11\I10GeneralPostingBridgeService;
use App\Services\PurchasingV2\FundRequestV2I12BankGateService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Model B: two atomic General Posting DRAFTs, never POST.
 * The existing General Posting postOne() has an explicit HF05 hard hold.
 */
final class ErpRaV1I11Hf05PolicyBDraftService
{
    private const LINKS = 'erp_ra_i11_hf05_gp_links';
    private const LEGS = ['ACCEPTANCE_AP_ACCRUAL', 'RELEASED_AP_PAYMENT'];

    public function __construct(
        private readonly I25PoCommitmentReadService $queue,
        private readonly I26AdvanceHandoffService $proof,
        private readonly FundRequestV2I12BankGateService $bankGate,
        private readonly I12I13R02UniversalTemplateService $templates,
        private readonly I10GeneralPostingBridgeService $general,
    ) {}

    private static function ready(): void
    {
        foreach ([self::LINKS, 'pur_v2_requests', 'pur_v2_purchase_orders', 'pur_v2_disbursements',
            'pur_v2_i12_completions', 'pur_v2_i12_posting_intents', 'pur_v2_i11_acceptance_drafts',
            'pur_v2_tax_reviews', 'pur_v2_i09_reviewer_snapshots', 'pur_v2_finance_settlements',
            'pur_v2_ap_liabilities',
            'finance_general_postings', 'finance_general_posting_journals', 'finance_journal_entries', 'finance_v11_i14_events',
            'finance_v11_company_coas', 'finance_v11_i10_coa_gl_bridges',
            'finance_treasury_accounts', 'finance_companies'] as $table) {
            if (!Schema::hasTable($table)) {
                throw ValidationException::withMessages(['setup' => ['Master Pengajuan Dana / GP belum lengkap: '.$table]]);
            }
        }
    }

    private static function rights(Request $request, bool $write): void
    {
        $actor = $request->user();
        $permission = $write ? 'finance.general_posting.create' : 'finance.general_posting.view';
        $token = strtolower((string) ($actor?->currentAccessToken()?->name ?? ''));
        if (!$actor || !(bool) $actor->is_active || $token === 'pos'
            || str_starts_with($token, 'pos:') || !$actor->hasPermissionTo($permission, 'web')) {
            throw new AuthorizationException('Akses General Posting Finance ditolak.');
        }
        foreach (['access_menus', 'access_portals', 'user_access_assignments',
            'access_role_portal_permissions', 'access_role_menu_permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new AuthorizationException('Access Matrix tidak tersedia.');
        }
        $assignment = DB::table('user_access_assignments')->where('user_id', $actor->getKey())->limit(2)
            ->get(['access_role_id', 'access_level_id']);
        if ($assignment->count() !== 1) throw new AuthorizationException('Access Matrix perlu satu assignment.');
        $role = $assignment->first();
        $portal = DB::table('access_portals')->where('code', 'finance')->where('is_active', true)->first(['id']);
        $menu = $portal ? DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', 'finance-general-posting')->where('is_active', true)->first(['id']) : null;
        if (!$menu || !$portal) throw new AuthorizationException('Menu Finance GP belum terdaftar.');
        foreach ([['access_role_portal_permissions', 'portal_id', (string) $portal->id],
            ['access_role_menu_permissions', 'menu_id', (string) $menu->id]] as [$table, $col, $id]) {
            $level = $role->access_level_id;
            $rows = DB::table($table)->where('access_role_id', $role->access_role_id)
                ->where($col, $id)->where(static function ($q) use ($level): void {
                    $q->whereNull('access_level_id');
                    if ($level !== null) $q->orWhere('access_level_id', $level);
                })->limit(4)->get(['access_level_id', 'can_view', ...($table === 'access_role_menu_permissions' ? ['can_edit'] : [])]);
            $exact = $level !== null ? $rows->filter(static fn ($r): bool => (string) $r->access_level_id === (string) $level) : collect();
            $base = $rows->filter(static fn ($r): bool => $r->access_level_id === null);
            $selected = $level !== null && $exact->count() === 1 ? $exact->first()
                : ($exact->count() === 0 && $base->count() === 1 ? $base->first() : null);
            if (!$selected || !$selected->can_view
                || ($write && $table === 'access_role_menu_permissions' && !$selected->can_edit)) {
                throw new AuthorizationException('Access Matrix menolak GP Finance.');
            }
        }
    }

    private static function money(mixed $amount): string
    {
        $value = trim((string) $amount);
        if (preg_match('/^(\d{1,12})(?:\.(\d{1,2}))?$/D', $value, $match) !== 1) {
            throw new InvalidArgumentException('Nilai transaksi tidak valid.');
        }
        $integer = ltrim($match[1], '0');
        $integer = $integer === '' ? '0' : $integer;
        $fraction = str_pad($match[2] ?? '', 2, '0');
        if ($integer === '0' && $fraction === '00') throw new InvalidArgumentException('Nilai harus positif.');
        return $integer.'.'.$fraction;
    }

    public function queue(Request $request, string $company, ?string $exact = null): array
    {
        self::rights($request, false);
        self::ready();
        return $this->queue->list($request, $company, 100, $exact);
    }

    public function preview(Request $request, string $company, string $id): array
    {
        self::rights($request, false);
        self::ready();
        $matching = $this->queue->list($request, $company, 1, $id)['items'];
        if (count($matching) !== 1 || (string) $matching[0]['request_id'] !== $id) {
            throw new AuthorizationException('Pengajuan Dana tidak ada dalam scope Finance akun ini.');
        }
        $po = $matching[0];
        $blocks = [];
        $add = static function (string $message) use (&$blocks): void { $blocks[] = $message; };
        if ((string) $po['po_status'] !== 'RELEASED' || (string) $po['request_status'] !== 'GR_COMPLETED') {
            $add('Menunggu PO RELEASED dan penerimaan I12 GR_COMPLETED.');
        }
        $completion = DB::table('pur_v2_i12_completions')->where('request_id', $id)->first();
        $draft = $completion ? DB::table('pur_v2_i11_acceptance_drafts')
            ->where('id', $completion->draft_id)->first() : null;
        $snapshot = $draft ? json_decode((string) $draft->locked_snapshot, true) : null;
        if (!$completion || (string) $completion->company_code !== $company
            || (string) $completion->status !== 'COMPLETED' || !$draft || !is_array($snapshot)
            || (string) $draft->status !== 'COMPLETED'
            || !hash_equals((string) $completion->locked_snapshot_sha256, (string) $draft->snapshot_sha256)
            || trim((string) $completion->evidence_sha256) === '') {
            $add('Penerimaan I12, dokumen bukti, atau snapshot terkunci belum konsisten.');
        }
        $disb = DB::table('pur_v2_disbursements')->where('request_id', $id)->limit(2)->get();
        $transfer = $disb->count() === 1 ? $disb->first() : null;
        if (!$transfer || (string) $transfer->company_code !== $company
            || (string) $transfer->purchase_order_id !== (string) $po['purchase_order_id']
            || (string) $transfer->status !== 'RELEASED') {
            $add('Bukti transfer RELEASED yang terikat PO/PT belum valid.');
        }
        if ($completion && (preg_match('/^\d{4}-\d{2}-\d{2}$/D', (string) $completion->completed_on) !== 1
            || (string) $completion->completed_on > now('Asia/Jakarta')->toDateString())) {
            $add('Tanggal pengakuan penerimaan belum valid.');
        }
        if ($transfer && (preg_match('/^\d{4}-\d{2}-\d{2}$/D', (string) $transfer->transferred_on) !== 1
            || (string) $transfer->transferred_on > now('Asia/Jakarta')->toDateString())) {
            $add('Tanggal transfer bank belum valid.');
        }
        if ($completion && $transfer && (string) $transfer->transferred_on < (string) $completion->completed_on) {
            $add('Transfer mendahului penerimaan: perlu jurnal uang muka dan aturan cutoff tersendiri, bukan pelunasan AP langsung.');
        }
        if ($transfer) {
            try {
                $this->proof->assertProofIntegrity($transfer, $id);
                $this->proof->assertNoTreasuryDuplicate($transfer);
            } catch (\Throwable $exception) { $add('Bukti transfer / Bank Out membutuhkan pemeriksaan ulang I26.'); }
            $bank = $this->bankGate->inspect($company, (string) $transfer->funding_treasury_account_id);
            if (!$bank['ready']) $add('Master rekening sumber atau CoA BANK belum siap: '.$bank['reason']);
        }
        $amount = null;
        try {
            $amount = self::money($po['amount']);
            if (!$completion || self::money($completion->actual_total) !== $amount
                || !$transfer || self::money($transfer->amount) !== $amount
                || (string) ($completion->classification ?? '') !== 'SESUAI') {
                $add('Model B sederhana hanya untuk realisasi SESUAI dan jumlah PO/transfer/penerimaan sama.');
            }
        } catch (InvalidArgumentException $e) { $add('Nominal PO/transfer/acceptance tidak valid.'); }
        if (is_array($snapshot)) {
            try {
                Money::assertPostingTax((string) ($snapshot['pph'] ?? '0.00'));
                Money::reconcile((string) ($snapshot['released_amount'] ?? '0.00'),
                    (string) ($snapshot['actual_total'] ?? '0.00'),
                    (string) ($snapshot['difference_amount'] ?? '0.00'),
                    (string) ($snapshot['classification'] ?? ''),
                    (string) ($snapshot['additional_amount'] ?? '0.00'),
                    (string) ($snapshot['refund_amount'] ?? '0.00'));
                if (self::money($snapshot['actual_total']) !== $amount
                    || (float) ($snapshot['ppn'] ?? 0) !== 0.0
                    || (float) ($snapshot['pph'] ?? 0) !== 0.0) {
                    $add('PPN/PPh atau selisih membutuhkan jurnal terinci; belum tersedia di HF05.');
                }
            } catch (\Throwable $exception) { $add('Snapshot realisasi atau pajak belum dapat direkonsiliasi.'); }
        }
        $tax = DB::table('pur_v2_tax_reviews')->where('request_id', $id)->first();
        if ($tax && ((float) $tax->ppn_amount !== 0.0 || (float) $tax->pph_amount !== 0.0)) {
            $add('Ada transaksi PPN/PPh yang membutuhkan mapping jurnal terinci.');
        }
        $adjustments = DB::table('pur_v2_i09_reviewer_snapshots')->where('request_id', $id)
            ->orderByDesc('revision')->first();
        if ($adjustments && ((float) $adjustments->discount_amount !== 0.0
            || (float) $adjustments->deduction_amount !== 0.0)) {
            $add('Diskon atau potongan belum direkonsiliasi untuk Model B.');
        }
        $intents = DB::table('pur_v2_i12_posting_intents')->where('request_id', $id)->limit(6)->get();
        if (!$completion || $intents->count() !== 2 || $intents->contains(static fn ($row): bool =>
            (string) $row->completion_id !== (string) $completion->id
            || (string) $row->company_code !== $company
            || (string) $row->status !== 'POLICY_REVIEW_REQUIRED'
            || $row->general_posting_id !== null
            || !hash_equals((string) $row->snapshot_sha256, (string) $completion->locked_snapshot_sha256))) {
            $add('Intent I12 sudah berubah atau tidak cocok dengan completion.');
        }
        if ($intents->count() === 2 && $intents->pluck('leg_code')->sort()->values()->all()
            !== ['INITIAL_ADVANCE', 'REALIZATION']) $add('Leg I12 di luar skenario sederhana.');
        $existing = DB::table(self::LINKS)->where('request_id', $id)->get(['leg_code', 'general_posting_id']);
        if ($existing->isNotEmpty()) $add('Draft HF05 sudah dibuat. Periksa General Posting yang ada; jangan buat ulang.');
        if (DB::table('finance_v11_i14_events')->where('request_id', $id)
                ->where('stage', '<>', 'PO_COMMITMENT')->exists()
            || DB::table('pur_v2_finance_settlements')->where('request_id', $id)->exists()
            || DB::table('finance_general_postings')->where('company_code', $company)
                ->where('source_key', 'like', 'PURV2:I14:'.$id.':%')->exists()
            || DB::table('finance_general_postings')->where('company_code', $company)
                ->where('source_key', 'like', '%'.$id.'%')->whereIn('status', ['DRAFT', 'POSTED'])->exists()
            || DB::table('finance_journal_entries')->where('company_code', $company)
                ->where(static function ($q) use ($id): void {
                    $q->where('source_id', $id)->orWhere('source_key', 'like', '%'.$id.'%');
                })->exists()) {
            $add('Jurnal I14/settlement lain sudah ada. Rekonsiliasi duplikasi wajib.');
        }
        if (DB::table('pur_v2_ap_liabilities')->where('request_id', $id)
            ->where(static function ($q): void {
                $q->whereNull('gl_posting_status')
                    ->orWhereNotIn('gl_posting_status', ['NOT_POSTED', 'NO_AP_GL']);
            })->exists()) {
            $add('AP sudah mempunyai jejak ledger; rekonsiliasi diperlukan sebelum GP baru.');
        }
        if ($po['provisional_ap_amount'] === null
            || ($amount !== null && (string) $po['provisional_ap_amount'] !== $amount)) {
            $add('Provisional AP berbeda dari nilai PO.');
        }
        $maps = []; $lines = [];
        if ($transfer) {
            try {
                $resolve = $this->templates->resolveDefaults($request, $company, 'PURCHASE_ORDER',
                    (string) $po['category_code'], (string) $transfer->funding_treasury_account_id);
                foreach (['PO_COST_OR_ASSET', 'AP_PO', 'BANK_CASH'] as $role) {
                    $maps[$role] = $resolve['resolved_roles'][$role]['company_coa_id'] ?? null;
                    if (!$maps[$role]) $add('Mapping CoA '.$role.' belum disimpan untuk PT/kategori ini.');
                }
                $accounts = DB::table('finance_v11_company_coas')->where('company_code', $company)
                    ->whereIn('id', array_values(array_filter($maps)))
                    ->get(['id', 'code', 'name'])->keyBy('id');
                if ($maps['BANK_CASH']) {
                    $matches = DB::table('finance_v11_i10_coa_gl_bridges as b')
                        ->join('finance_treasury_accounts as t', 't.finance_coa_id', '=', 'b.legacy_coa_id')
                        ->where('b.company_code', $company)->where('b.v11_coa_id', $maps['BANK_CASH'])
                        ->where('b.is_active', true)->where('t.id', $transfer->funding_treasury_account_id)
                        ->where('t.company_code', $company)->where('t.is_active', true)->count();
                    if ($matches !== 1) $add('CoA BANK template tidak sama dengan rekening Treasury sumber.');
                }
                if (!in_array(null, $maps, true) && count(array_unique($maps)) === 3 && $amount !== null) {
                    $lines = [
                        'ACCEPTANCE_AP_ACCRUAL' => [
                            ['v11_coa_id' => $maps['PO_COST_OR_ASSET'], 'coa_code' => $accounts->get($maps['PO_COST_OR_ASSET'])?->code, 'coa_name' => $accounts->get($maps['PO_COST_OR_ASSET'])?->name, 'debit' => $amount, 'credit' => '0.00', 'description' => 'Pengakuan biaya/aset saat penerimaan'],
                            ['v11_coa_id' => $maps['AP_PO'], 'coa_code' => $accounts->get($maps['AP_PO'])?->code, 'coa_name' => $accounts->get($maps['AP_PO'])?->name, 'debit' => '0.00', 'credit' => $amount, 'description' => 'Utang pembelian'],
                        ],
                        'RELEASED_AP_PAYMENT' => [
                            ['v11_coa_id' => $maps['AP_PO'], 'coa_code' => $accounts->get($maps['AP_PO'])?->code, 'coa_name' => $accounts->get($maps['AP_PO'])?->name, 'debit' => $amount, 'credit' => '0.00', 'description' => 'Pelunasan utang pembelian'],
                            ['v11_coa_id' => $maps['BANK_CASH'], 'coa_code' => $accounts->get($maps['BANK_CASH'])?->code, 'coa_name' => $accounts->get($maps['BANK_CASH'])?->name, 'debit' => '0.00', 'credit' => $amount, 'description' => 'Transfer bank sumber'],
                        ],
                    ];
                    foreach ($lines as $legLines) $this->general->prepare($company, $po['outlet_id'], $legLines);
                } else $add('Akun biaya, utang, dan bank harus berbeda dan aktif.');
            } catch (\Throwable $exception) { $add('Mapping CoA, hak akses, atau bridge GP belum siap: '.$exception->getMessage()); }
        }
        $fingerprint = hash('sha256', json_encode([
            $company, $id, $completion?->locked_snapshot_sha256, $completion?->completed_on,
            $transfer?->id, $transfer?->proof_sha256, $transfer?->transferred_on,
            $po['purchase_order_id'], $po['amount'], $maps,
        ], JSON_THROW_ON_ERROR));
        return ['contract' => 'ERP-RA-V1-I11-HF05', 'request_id' => $id,
            'company_code' => $company, 'request_number' => $po['request_number'],
            'order_number' => $po['order_number'], 'outlet_id' => $po['outlet_id'],
            'category_code' => $po['category_code'], 'amount' => $amount,
            'recognition_date' => $completion?->completed_on,
            'payment_date' => $transfer?->transferred_on,
            'fingerprint' => $fingerprint, 'lines' => $lines,
            'existing_drafts' => $existing->all(), 'blockers' => array_values(array_unique($blocks)),
            'ready' => $blocks === [], 'auto_post_gl' => false, 'gl_post_allowed' => false];
    }

    public function stage(Request $request, string $company, string $id, string $expectedFingerprint): array
    {
        self::rights($request, true);
        self::ready();
        return DB::transaction(function () use ($request, $company, $id, $expectedFingerprint): array {
            $lock = DB::table('pur_v2_requests')->where('id', $id)->where('company_code', $company)
                ->lockForUpdate()->first(['id']);
            if (!$lock) throw new AuthorizationException('PR tidak tersedia pada PT ini.');
            $preview = $this->preview($request, $company, $id);
            if (!$preview['ready']) {
                throw ValidationException::withMessages(['request_id' => $preview['blockers']]);
            }
            if (!hash_equals($preview['fingerprint'], $expectedFingerprint)) {
                throw ValidationException::withMessages(['fingerprint' => ['Dokumen atau mapping berubah. Refresh dahulu.']]);
            }
            $links = [];
            foreach (self::LEGS as $leg) {
                $gp = $this->general->stage([
                    'company_code' => $company, 'outlet_id' => $preview['outlet_id'],
                    'source_module' => $leg === 'ACCEPTANCE_AP_ACCRUAL' ? 'BIAYA' : 'TRANSFER',
                    'source_identity' => 'ERP_RA_HF05:POLICY_B:'.$id.':'.$leg,
                    'business_date' => $leg === 'ACCEPTANCE_AP_ACCRUAL' ? $preview['recognition_date'] : $preview['payment_date'],
                    'journal_date' => $leg === 'ACCEPTANCE_AP_ACCRUAL' ? $preview['recognition_date'] : $preview['payment_date'],
                    'marking' => 'UNMARKING', 'reference_no' => $preview['request_number'],
                    'description' => $leg === 'ACCEPTANCE_AP_ACCRUAL'
                        ? 'Accrual AP penerimaan '.$preview['order_number']
                        : 'Pembayaran AP '.$preview['order_number'],
                    'lines' => $preview['lines'][$leg],
                ], (string) $request->user()->getKey());
                if (($gp['status'] ?? '') !== 'DRAFT') throw new InvalidArgumentException('GP tidak menghasilkan DRAFT.');
                $links[] = [
                    'id' => (string) Str::ulid(), 'request_id' => $id,
                    'completion_id' => (string) DB::table('pur_v2_i12_completions')->where('request_id', $id)->value('id'),
                    'company_code' => $company, 'leg_code' => $leg,
                    'general_posting_id' => $gp['general_posting_id'],
                    'completion_sha256' => (string) DB::table('pur_v2_i12_completions')
                        ->where('request_id', $id)->value('locked_snapshot_sha256'),
                    'source_fingerprint' => $preview['fingerprint'],
                    'template_sha256' => hash('sha256', json_encode($preview['lines'][$leg], JSON_THROW_ON_ERROR)),
                    'acknowledged_by_user_id' => (string) $request->user()->getKey(),
                    'acknowledged_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ];
            }
            DB::table(self::LINKS)->insert($links);
            return ['status' => 'DRAFT_CREATED', 'request_id' => $id, 'company_code' => $company,
                'gp_drafts' => array_map(static fn (array $row): array => [
                    'leg' => $row['leg_code'], 'general_posting_id' => $row['general_posting_id'],
                    'status' => 'DRAFT',
                ], $links), 'journal_entries_posted' => 0, 'auto_post_gl' => false,
                'post_gate' => 'HF06_SIGNOFF_REQUIRED'];
        }, 3);
    }
}
