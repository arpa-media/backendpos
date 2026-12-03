<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Services\ErpV11\I10GeneralPostingBridgeService;
use App\Services\Finance\PtJournalPeriodEvidenceService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Policy B prepayment: three DRAFT legs. No GL journal, no I12/I14 intent mutation. */
final class ErpRaV1I11Hf06aPrepaymentService
{
    private const LINKS = 'erp_ra_i11_hf06a_gp_links';
    private const CUTOFF = 'Transfer mendahului penerimaan: perlu jurnal uang muka dan aturan cutoff tersendiri, bukan pelunasan AP langsung.';
    private const LEGS = ['PREPAYMENT_TRANSFER', 'ACCEPTANCE_AP_ACCRUAL', 'AP_PREPAYMENT_CLEARING'];

    public function __construct(
        private readonly ErpRaV1I11Hf05PolicyBDraftService $hf05,
        private readonly I12I13R02UniversalTemplateService $templates,
        private readonly I10GeneralPostingBridgeService $general,
        private readonly PtJournalPeriodEvidenceService $periods,
    ) {}

    private static function rights(Request $request): void
    {
        $actor = $request->user();
        $token = strtolower((string) ($actor?->currentAccessToken()?->name ?? ''));
        if (!$actor || !(bool) $actor->is_active || $token === 'pos' || str_starts_with($token, 'pos:')
            || !$actor->hasPermissionTo('finance.general_posting.create', 'web')) {
            throw new AuthorizationException('Tidak memiliki hak membuat General Posting.');
        }
        foreach (['user_access_assignments', 'access_portals', 'access_menus',
            'access_role_menu_permissions', 'access_role_portal_permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new AuthorizationException('Access Matrix tidak tersedia.');
        }
        $assignment = DB::table('user_access_assignments')->where('user_id', $actor->getKey())
            ->limit(2)->get(['access_role_id', 'access_level_id']);
        if ($assignment->count() !== 1) throw new AuthorizationException('Assignment Access Matrix tidak unik.');
        $role = $assignment->first();
        $portal = DB::table('access_portals')->where('code', 'finance')->where('is_active', true)->first(['id']);
        $menu = $portal ? DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', 'finance-general-posting')->where('is_active', true)->first(['id']) : null;
        if (!$portal || !$menu) throw new AuthorizationException('Menu GP Finance tidak aktif.');
        foreach ([['access_role_portal_permissions', 'portal_id', $portal->id],
            ['access_role_menu_permissions', 'menu_id', $menu->id]] as [$table, $col, $value]) {
            $level = $role->access_level_id;
            $rows = DB::table($table)->where('access_role_id', $role->access_role_id)
                ->where($col, $value)->where(static function ($q) use ($level): void {
                    $q->whereNull('access_level_id');
                    if ($level !== null) $q->orWhere('access_level_id', $level);
                })->limit(4)->get(['access_level_id', 'can_view', ...($table === 'access_role_menu_permissions' ? ['can_edit'] : [])]);
            $exact = $level !== null ? $rows->filter(static fn ($r): bool =>
                (string) $r->access_level_id === (string) $level) : collect();
            $base = $rows->filter(static fn ($r): bool => $r->access_level_id === null);
            $grant = $level !== null && $exact->count() === 1 ? $exact->first()
                : ($exact->count() === 0 && $base->count() === 1 ? $base->first() : null);
            if (!$grant || !$grant->can_view
                || ($table === 'access_role_menu_permissions' && !$grant->can_edit)) {
                throw new AuthorizationException('Access Matrix menolak pembuatan DRAFT.');
            }
        }
    }

    private static function ready(): void
    {
        foreach ([self::LINKS, 'erp_ra_i11_hf05_gp_links', 'finance_v11_company_coas',
            'finance_general_postings', 'finance_general_posting_journals', 'finance_journal_entries',
            'pur_v2_requests', 'pur_v2_i12_completions'] as $table) {
            if (!Schema::hasTable($table)) {
                throw ValidationException::withMessages(['setup' => ['Skema Finance belum lengkap: '.$table]]);
            }
        }
    }

    public function preview(Request $request, string $company, string $id): array
    {
        self::ready();
        $base = $this->hf05->preview($request, $company, $id); // PT/outlet, Matrix+Spatie, I12, I26, CoA, duplicate guard.
        $blocks = array_values(array_filter($base['blockers'], static fn (string $reason): bool => $reason !== self::CUTOFF));
        $recognition = (string) ($base['recognition_date'] ?? '');
        $transferDate = (string) ($base['payment_date'] ?? '');
        try {
            PtJournalPeriodEvidenceService::assertDate($recognition);
            PtJournalPeriodEvidenceService::assertDate($transferDate);
        } catch (\Throwable $exception) { $blocks[] = 'Tanggal I12/transfer tidak valid.'; }
        if ($transferDate === '' || $recognition === '' || $transferDate >= $recognition) {
            $blocks[] = 'Skema ini hanya untuk transfer sebelum tanggal penerimaan.';
        }
        if (!in_array(self::CUTOFF, $base['blockers'], true)) {
            $blocks[] = 'Validasi cutoff HF05 belum mengonfirmasi transfer mendahului GR.';
        }

        $existing = DB::table(self::LINKS)->where('request_id', $id)
            ->get(['leg_code', 'general_posting_id']);
        if ($existing->isNotEmpty()) $blocks[] = 'Draft uang muka sudah ada. Jangan buat ulang.';

        $period = null;
        if ($recognition !== '' && $transferDate !== '') {
            try {
                $period = $this->periods->inspect($company, $transferDate, $recognition);
                foreach ($period['periods'] as $row) {
                    if ($row['is_locked'] === true) $blocks[] = 'Periode '.$row['period_ym'].' dikunci; tidak boleh membuat draft bertanggal periode ini.';
                }
                if (substr($recognition, 0, 7) !== substr($transferDate, 0, 7)
                    && !$period['i06_periods_all_explicit_open']) {
                    $blocks[] = 'Cutoff lintas bulan memerlukan status OPEN eksplisit di kontrol periode kedua bulan.';
                }
            } catch (\Throwable $exception) { $blocks[] = 'Kontrol periode jurnal perlu ditinjau.'; }
        }

        $amount = (string) ($base['amount'] ?? '');
        $accrual = $base['lines']['ACCEPTANCE_AP_ACCRUAL'] ?? [];
        $payment = $base['lines']['RELEASED_AP_PAYMENT'] ?? [];
        $lines = [];
        if (count($accrual) === 2 && count($payment) === 2 && $amount !== '') {
            try {
                $cost = $accrual[0]; $ap = $accrual[1]; $bank = $payment[1];
                if (($payment[0]['v11_coa_id'] ?? '') !== ($ap['v11_coa_id'] ?? '')) {
                    throw new InvalidArgumentException('Mapping AP berbeda antara pengakuan dan pembayaran.');
                }
                $resolve = $this->templates->resolveDefaults($request, $company, 'TREASURY', 'ADVANCE');
                $advanceId = (string) ($resolve['resolved_roles']['TR_CLEARING']['company_coa_id'] ?? '');
                $advance = $advanceId !== '' ? DB::table('finance_v11_company_coas')
                    ->where('company_code', $company)->where('id', $advanceId)
                    ->where('is_active', true)->where('is_postable', true)->where('is_header', false)
                    ->first(['id', 'code', 'name', 'account_type']) : null;
                if (!$advance || strtoupper((string) $advance->account_type) !== 'ASSET') {
                    throw new InvalidArgumentException('Mapping Treasury → ADVANCE → Akun Penampung wajib CoA aset aktif.');
                }
                if (count(array_unique([$cost['v11_coa_id'], $ap['v11_coa_id'], $bank['v11_coa_id'], $advanceId])) !== 4) {
                    throw new InvalidArgumentException('CoA aset uang muka, biaya/aset, utang, dan bank harus berbeda.');
                }
                $prepay = ['v11_coa_id' => $advanceId, 'coa_code' => $advance->code,
                    'coa_name' => $advance->name];
                $lines = [
                    'PREPAYMENT_TRANSFER' => [
                        $prepay + ['debit' => $amount, 'credit' => '0.00', 'description' => 'Uang muka pembelian'],
                        ['v11_coa_id' => $bank['v11_coa_id'], 'coa_code' => $bank['coa_code'],
                            'coa_name' => $bank['coa_name'], 'debit' => '0.00', 'credit' => $amount,
                            'description' => 'Transfer bank sumber'],
                    ],
                    'ACCEPTANCE_AP_ACCRUAL' => $accrual,
                    'AP_PREPAYMENT_CLEARING' => [
                        ['v11_coa_id' => $ap['v11_coa_id'], 'coa_code' => $ap['coa_code'],
                            'coa_name' => $ap['coa_name'], 'debit' => $amount, 'credit' => '0.00',
                            'description' => 'Pelunasan AP dengan uang muka'],
                        $prepay + ['debit' => '0.00', 'credit' => $amount, 'description' => 'Penyelesaian uang muka'],
                    ],
                ];
                foreach ($lines as $leg => $legLines) {
                    $this->general->prepare($company, $base['outlet_id'], $legLines);
                }
            } catch (\Throwable $exception) { $blocks[] = 'Mapping uang muka / bridge GP belum siap: '.$exception->getMessage(); }
        } else $blocks[] = 'Mapping AP/biaya/bank Purchase Order belum lengkap.';

        $fingerprint = hash('sha256', json_encode([
            $base['fingerprint'], $company, $id, $transferDate, $recognition, $lines,
            $period['periods'] ?? [],
        ], JSON_THROW_ON_ERROR));
        return ['contract' => 'ERP-RA-V1-I11-HF06A', 'company_code' => $company,
            'request_id' => $id, 'request_number' => $base['request_number'],
            'order_number' => $base['order_number'], 'outlet_id' => $base['outlet_id'],
            'amount' => $base['amount'], 'recognition_date' => $recognition,
            'payment_date' => $transferDate, 'lines' => $lines,
            'blockers' => array_values(array_unique($blocks)), 'ready' => $blocks === [],
            'fingerprint' => $fingerprint, 'period_evidence' => $period,
            'existing_drafts' => $existing->all(), 'auto_post_gl' => false,
            'gl_post_allowed' => false, 'post_gate' => 'HF06B_SIGNOFF_REQUIRED'];
    }

    public function stage(Request $request, string $company, string $id, string $fingerprint): array
    {
        self::rights($request);
        self::ready();
        return DB::transaction(function () use ($request, $company, $id, $fingerprint): array {
            $locked = DB::table('pur_v2_requests')->where('id', $id)
                ->where('company_code', $company)->lockForUpdate()->first(['id']);
            if (!$locked) throw new AuthorizationException('PR tidak tersedia untuk PT ini.');
            $preview = $this->preview($request, $company, $id);
            if (!$preview['ready']) throw ValidationException::withMessages(['request_id' => $preview['blockers']]);
            if (!hash_equals($preview['fingerprint'], $fingerprint)) {
                throw ValidationException::withMessages(['fingerprint' => ['Dokumen/mapping berubah. Refresh dahulu.']]);
            }
            $completion = DB::table('pur_v2_i12_completions')->where('request_id', $id)->first(['id', 'locked_snapshot_sha256']);
            if (!$completion) throw new InvalidArgumentException('Completion I12 tidak tersedia.');
            $rows = [];
            foreach (self::LEGS as $leg) {
                $transferLeg = $leg === 'PREPAYMENT_TRANSFER';
                $date = $transferLeg ? $preview['payment_date'] : $preview['recognition_date'];
                $gp = $this->general->stage([
                    'company_code' => $company, 'outlet_id' => $preview['outlet_id'],
                    'source_module' => $transferLeg ? 'TRANSFER' : 'BIAYA',
                    // Reuse the existing HF05 hard POST hold; no extra GP writer or guard change.
                    'source_identity' => 'ERP_RA_HF05:POLICY_B:'.$id.':HF06A:'.$leg,
                    'business_date' => $date, 'journal_date' => $date, 'marking' => 'UNMARKING',
                    'reference_no' => $preview['request_number'],
                    'description' => match ($leg) {
                        'PREPAYMENT_TRANSFER' => 'Uang muka PO '.$preview['order_number'],
                        'ACCEPTANCE_AP_ACCRUAL' => 'Accrual AP PO '.$preview['order_number'],
                        default => 'Kliring AP dengan uang muka '.$preview['order_number'],
                    },
                    'lines' => $preview['lines'][$leg],
                ], (string) $request->user()->getKey());
                if (($gp['status'] ?? '') !== 'DRAFT') throw new InvalidArgumentException('General Posting tidak menghasilkan DRAFT.');
                $rows[] = [
                    'id' => (string) Str::ulid(), 'request_id' => $id,
                    'completion_id' => (string) $completion->id, 'company_code' => $company,
                    'leg_code' => $leg, 'general_posting_id' => (string) $gp['general_posting_id'],
                    'source_fingerprint' => $preview['fingerprint'],
                    'completion_sha256' => (string) $completion->locked_snapshot_sha256,
                    'template_sha256' => hash('sha256', json_encode($preview['lines'][$leg], JSON_THROW_ON_ERROR)),
                    'acknowledged_by_user_id' => (string) $request->user()->getKey(),
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
            DB::table(self::LINKS)->insert($rows);
            return ['contract' => 'ERP-RA-V1-I11-HF06A', 'status' => 'DRAFT_CREATED',
                'request_id' => $id, 'company_code' => $company,
                'gp_drafts' => array_map(static fn (array $row): array => [
                    'leg' => $row['leg_code'], 'general_posting_id' => $row['general_posting_id'],
                    'status' => 'DRAFT',
                ], $rows), 'journal_entries_posted' => 0,
                'auto_post_gl' => false, 'post_gate' => 'HF06B_SIGNOFF_REQUIRED'];
        }, 3);
    }
}
