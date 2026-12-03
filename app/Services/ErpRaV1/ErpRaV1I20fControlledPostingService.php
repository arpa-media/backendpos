<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Services\ErpPdFixV1\I26AdvanceHandoffService;
use App\Services\ErpV11\I10GeneralPostingBridgeService;
use App\Services\Finance\FinanceGeneralPostingService;
use App\Services\Finance\PtJournalPeriodEvidenceService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * ERP-RA-V1-I20F. Exactly one economic batch / PR, posted atomically by GP.
 * No direct Finance Journal writes, no synthetic GR, no source state updates.
 * Every GP::postOne entrypoint stays blocked without a live in-process permit.
 */
final class ErpRaV1I20fControlledPostingService
{
    private const SIGNOFF = 'erp_ra_i20f_post_signoffs';
    private const B = 'erp_ra_i20b_po_accrual_links';
    private const C = 'erp_ra_i20c_transfer_gp_links';
    private const D = 'erp_ra_i20d_gp_links';
    private const CONTROL = 'erp_ra_i20e_gp_controls';
    private const TABLES = [self::SIGNOFF, self::B, self::C, self::D, self::CONTROL,
        'pur_v2_requests','pur_v2_purchase_orders','pur_v2_disbursements',
        'finance_general_postings','finance_general_posting_journals',
        'finance_journal_entries','finance_journal_entry_lines',
        'finance_v11_i10_coa_gl_bridges','finance_v11_company_coas',
        'finance_v1_i06_period_controls','finance_v11_i14_events'];
    private static ?array $postingContext = null;
    private static ?array $reversalContext = null;

    public function __construct(
        private readonly ErpRaV1I20dFinalDraftService $i20d,
        private readonly ErpRaV1I20ePurchasingControlService $i20e,
        private readonly I26AdvanceHandoffService $proof,
        private readonly I10GeneralPostingBridgeService $bridge,
        private readonly FinanceGeneralPostingService $general,
        private readonly PtJournalPeriodEvidenceService $periods,
    ) {}

    private static function ready(string $company, string $id): void
    {
        if (!in_array($company, ['BKJB','MDMF'], true)
            || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $id) !== 1) {
            throw new InvalidArgumentException('PT atau ULID Pengajuan Dana tidak valid.');
        }
        foreach (self::TABLES as $table) {
            if (!Schema::hasTable($table)) {
                throw new InvalidArgumentException('Migrasi Finance I20-B/C/D/E/F belum lengkap: '.$table);
            }
        }
    }

    private static function cents(mixed $amount): int
    {
        $value = trim((string) $amount);
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $value)) {
            throw new InvalidArgumentException('Nominal jurnal harus valid hingga dua desimal.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        return ((int) $whole) * 100 + (int) str_pad($fraction, 2, '0');
    }

    private static function enabled(string $company): bool
    {
        $allowed = array_values(array_filter(array_map('trim',
            explode(',', strtoupper((string) config('erp_ra_i20f.post_companies', ''))))));
        return config('erp_ra_i20f.post_enabled') === true && in_array($company, $allowed, true);
    }

    /** Spatie AND active Access Matrix role/level, without login-name exceptions. */
    private static function rights(Request $r, string $permission): array
    {
        $user = $r->user();
        $token = strtolower((string) ($user?->currentAccessToken()?->name ?? ''));
        if (!$user || !(bool) $user->is_active || $token === 'pos' || str_starts_with($token, 'pos:')
            || !$user->hasPermissionTo($permission, 'web')) {
            throw new AuthorizationException('Hak Finance General Posting tidak tersedia.');
        }
        foreach (['user_access_assignments','access_portals','access_menus',
            'access_role_portal_permissions','access_role_menu_permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new AuthorizationException('Access Matrix belum siap.');
        }
        $roles = DB::table('user_access_assignments')->where('user_id', $user->getKey())
            ->limit(2)->get(['access_role_id','access_level_id']);
        if ($roles->count() !== 1) throw new AuthorizationException('Access Matrix harus satu assignment.');
        $role = $roles->first();
        $portal = DB::table('access_portals')->where('code', 'finance')->where('is_active', true)->first(['id']);
        $menu = $portal ? DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', 'finance-general-posting')->where('is_active', true)->first(['id']) : null;
        if (!$portal || !$menu) throw new AuthorizationException('Menu Finance General Posting tidak tersedia.');
        foreach ([['access_role_portal_permissions','portal_id',$portal->id],
            ['access_role_menu_permissions','menu_id',$menu->id]] as [$table,$column,$value]) {
            $level = $role->access_level_id;
            $records = DB::table($table)->where('access_role_id', $role->access_role_id)
                ->where($column, $value)->where(static function ($q) use ($level): void {
                    $q->whereNull('access_level_id');
                    if ($level !== null) $q->orWhere('access_level_id', $level);
                })->limit(4)->get(['access_level_id','can_view',
                    ...($table === 'access_role_menu_permissions' ? ['can_edit'] : [])]);
            $exact = $level !== null ? $records->filter(static fn ($x): bool =>
                (string) $x->access_level_id === (string) $level) : collect();
            $base = $records->filter(static fn ($x): bool => $x->access_level_id === null);
            $granted = $level !== null && $exact->count() === 1 ? $exact->first()
                : ($exact->count() === 0 && $base->count() === 1 ? $base->first() : null);
            if (!$granted || !(bool)$granted->can_view
                || ($permission !== 'finance.general_posting.view'
                    && $table === 'access_role_menu_permissions' && !(bool)$granted->can_edit)) {
                throw new AuthorizationException('Access Matrix General Posting menolak tindakan.');
            }
        }
        return ['user_id' => (string)$user->getKey(), 'role_id' => (string)$role->access_role_id];
    }

    private static function signoffLatest(string $company, string $id): ?object
    {
        return DB::table(self::SIGNOFF)->where('company_code', $company)->where('request_id', $id)
            ->orderByDesc('batch_no')->first();
    }

    private static function histories(string $gpId, string $company): array
    {
        $links = DB::table('finance_general_posting_journals')->where('general_posting_id', $gpId)
            ->orderBy('posting_version')->get();
        $issues = []; $versions = [];
        foreach ($links as $row) {
            if (isset($versions[(int) $row->posting_version])) $issues[] = 'DUPLICATE_POSTING_VERSION';
            $versions[(int) $row->posting_version] = true;
            $original = DB::table('finance_journal_entries')->where('id', $row->journal_entry_id)
                ->where('company_code', $company)->first();
            $reversal = $row->reversal_journal_id ? DB::table('finance_journal_entries')
                ->where('id', $row->reversal_journal_id)->where('company_code', $company)->first() : null;
            if (!$original || (string)$original->status !== 'POSTED') $issues[] = 'GP_ORIGINAL_JOURNAL_INVALID';
            if (!$row->reversal_journal_id || !$reversal || (string)$reversal->status !== 'POSTED'
                || (string)($reversal->reversal_of_journal_id ?? '') !== (string)$row->journal_entry_id) {
                $issues[] = 'GP_JOURNAL_NOT_FULLY_REVERSED';
            } elseif ($original && (self::cents($original->total_debit) !== self::cents($reversal->total_credit)
                || self::cents($original->total_credit) !== self::cents($reversal->total_debit))) {
                $issues[] = 'REVERSAL_NOT_NET_ZERO';
            }
        }
        return array_values(array_unique($issues));
    }

    /** Pure read-only source+GP snapshot; CLI may run without impersonating a user. */
    public function snapshot(string $company, string $id): array
    {
        self::ready($company, $id);
        $doc = DB::table('pur_v2_requests')->where('id', $id)->where('company_code', $company)
            ->first(['id','mode','status','company_code','outlet_id','category_code','request_number','requester_user_id']);
        if (!$doc || !in_array((string)$doc->mode, ['PENGAJUAN','REIMBURSE'], true)) {
            throw new InvalidArgumentException('Pengajuan Dana/Reimburse tidak ditemukan pada PT ini.');
        }
        $mode = (string)$doc->mode;
        $issues = [];
        if (($mode === 'PENGAJUAN' && (string)$doc->status !== 'GR_COMPLETED')
            || ($mode === 'REIMBURSE' && (string)$doc->status !== 'PAID')) {
            $issues[] = 'SOURCE_NOT_FINALLY_COMPLETED';
        }
        $linkSets = [];
        if ($mode === 'PENGAJUAN') {
            $linkSets[] = [self::B, DB::table(self::B)->where('request_id', $id)->get()];
            $linkSets[] = [self::C, DB::table(self::C)->where('request_id', $id)->get()];
        }
        $linkSets[] = [self::D, DB::table(self::D)->where('request_id', $id)->get()];
        $links = []; $sourceActors = [(string)$doc->requester_user_id];
        foreach ($linkSets as [$table,$records]) {
            if (($table === self::B || $table === self::C) && $records->count() !== 1) {
                $issues[] = 'MISSING_OR_DUPLICATE_'.($table === self::B ? 'PO_ACCRUAL' : 'TRANSFER');
            }
            foreach ($records as $link) {
                if ((string)$link->company_code !== $company) $issues[] = 'CROSS_PT_LINK';
                $code = $table === self::B ? 'PO_ACCRUAL' : ($table === self::C
                    ? 'TRANSFER_PAYMENT' : (string)$link->leg_code);
                if (isset($links[$code])) $issues[] = 'DUPLICATE_ECONOMIC_LEG';
                $links[$code] = ['table' => $table, 'link' => $link];
                if ($link->source_actor_user_id) $sourceActors[] = (string)$link->source_actor_user_id;
            }
        }
        $expected = $mode === 'PENGAJUAN' ? ['PO_ACCRUAL','TRANSFER_PAYMENT']
            : ['REIMBURSE_ACCRUAL','REIMBURSE_PAYMENT'];
        $economic = [];
        try {
            $types = $mode === 'PENGAJUAN' ? ['PURCHASE'] : ['REIMBURSE_ACCRUAL','REIMBURSE_PAYMENT'];
            foreach ($types as $type) {
                $preview = $this->i20d->preview($company, $id, $type);
                if (empty($preview['ready'])) {
                    $issues[] = 'I20D_SOURCE_PROOF_OR_MAPPING_BLOCKED';
                }
                foreach ($preview['blockers'] ?? [] as $block) $issues[] = 'I20D:'.$block;
                foreach ($preview['legs'] ?? [] as $leg) {
                    $expected[] = (string)$leg['code'];
                    $economic[(string)$leg['code']] = $leg;
                }
            }
        } catch (Throwable $e) { $issues[] = 'I20D_ECONOMIC_PREFLIGHT:'.$e->getMessage(); }
        if ($mode === 'REIMBURSE') $expected = ['REIMBURSE_ACCRUAL','REIMBURSE_PAYMENT'];
        $expected = array_values(array_unique($expected));
        sort($expected);
        $actual = array_keys($links); sort($actual);
        if ($actual !== $expected) $issues[] = 'GP_LEG_SET_NOT_COMPLETE_OR_EXTRA';
        if (count($links) !== count(array_unique(array_map(static fn($x): string =>
            (string)$x['link']->general_posting_id, $links)))) $issues[] = 'GP_ID_REUSED';
        if ($mode === 'PENGAJUAN') {
            $po = DB::table('pur_v2_purchase_orders')->where('request_id', $id)->where('company_code', $company)
                ->where('status', 'RELEASED')->first();
            $dis = DB::table('pur_v2_disbursements')->where('request_id', $id)
                ->where('company_code', $company)->where('status', 'RELEASED')->first();
            if (!$po || !$dis || (string)$po->id !== (string)($dis->purchase_order_id ?? '')) {
                $issues[] = 'PO_RELEASED_BANK_CHAIN_MISMATCH';
            } else {
                if (($links['PO_ACCRUAL']['link']->purchase_order_id ?? '') !== $po->id
                    || ($links['TRANSFER_PAYMENT']['link']->disbursement_id ?? '') !== $dis->id
                    || ($links['TRANSFER_PAYMENT']['link']->leg_code ?? '') !== 'PREPAYMENT_TRANSFER') {
                    $issues[] = 'MODEL_B_PREPAYMENT_CHAIN_MISMATCH';
                }
                try {
                    $this->proof->assertProofIntegrity($dis, $id);
                    $this->proof->assertNoTreasuryDuplicate($dis);
                } catch (Throwable $e) { $issues[] = 'PRIVATE_PROOF_OR_TREASURY_RECONCILIATION_BLOCKED'; }
            }
            if (DB::table('finance_v11_i14_events')->where('request_id', $id)
                ->where('stage', '<>', 'PO_COMMITMENT')->exists()) {
                $issues[] = 'I14_LEGACY_COMPETING_WRITER';
            }
        }
        foreach (['erp_ra_i11_hf05_gp_links','erp_ra_i11_hf06a_gp_links'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->where('request_id', $id)->exists()) {
                $issues[] = 'HF05_HF06A_COMPETING_WRITER';
            }
        }

        $gpRows = []; $outstanding = []; $months = [];
        $totalDebit = 0; $totalCredit = 0;
        foreach ($links as $leg => $sourceLink) {
            $link = $sourceLink['link'];
            $gp = DB::table('finance_general_postings')->where('id', $link->general_posting_id)
                ->where('company_code', $company)->first();
            if (!$gp) { $issues[] = 'GP_MISSING_'.$leg; continue; }
            if ((string)($gp->outlet_id ?? '') !== (string)($doc->outlet_id ?? '')
                || (string)$gp->status !== 'DRAFT') $issues[] = 'GP_PT_OUTLET_OR_STATUS_'.$leg;
            if (DB::table(self::CONTROL)->where('general_posting_id', $gp->id)
                ->where('control_status', 'CANCELLED')->exists()) $issues[] = 'GP_CANCELLED_'.$leg;
            $metadata = json_decode((string)$gp->metadata, true);
            $identity = (string)($metadata['v11_i10']['source_identity'] ?? '');
            $prefix = $sourceLink['table'] === self::B ? 'ERP_RA_I20B:PO_ACCRUAL:'
                : ($sourceLink['table'] === self::C ? 'ERP_RA_I20C:' : 'ERP_RA_I20D:'.$leg.':'.$id);
            if (!str_starts_with($identity, $prefix) || !str_starts_with((string)$gp->source_key, 'ERP11:')) {
                $issues[] = 'GP_SOURCE_IDENTITY_'.$leg;
            }
            $previous = self::histories((string)$gp->id, $company);
            foreach ($previous as $issue) $issues[] = $leg.':'.$issue;
            $months[] = substr((string)$gp->business_date,0,7);
            $months[] = substr((string)$gp->journal_date,0,7);
            try {
                $period = $this->periods->inspect($company, (string)$gp->business_date, (string)$gp->journal_date);
                if (!$period['i06_periods_all_explicit_open']
                    || collect($period['periods'])->contains(static fn($p): bool => !$p['approval_reference_present'])) {
                    $issues[] = 'PERIOD_LOCK_OR_APPROVAL_MISSING_'.$leg;
                }
                $preview = $this->general->previewOne((string)$gp->id);
                if (empty($preview['balanced']) || !$preview['lines']) throw new InvalidArgumentException('Jurnal belum balance.');
                $this->bridge->assertPersisted($gp, $preview['lines']);
                $debit = self::cents($preview['total_debit']);
                $credit = self::cents($preview['total_credit']);
                if ($debit <= 0 || $debit !== $credit) throw new InvalidArgumentException('Debit/kredit tidak seimbang.');
                if (isset($economic[$leg])) {
                    $expectedDr = array_sum(array_map(static fn($x): int => self::cents($x['debit']), $economic[$leg]['lines']));
                    if ($expectedDr !== $debit || count($economic[$leg]['lines']) !== count($preview['lines'])) {
                        throw new InvalidArgumentException('Nilai ekonomi I20-D tidak sesuai.');
                    }
                }
                $totalDebit += $debit; $totalCredit += $credit;
                $gpRows[$leg] = ['id' => (string)$gp->id, 'posting_no' => (string)$gp->posting_no,
                    'status' => (string)$gp->status, 'source_fingerprint' => (string)$gp->source_fingerprint,
                    'posting_version' => (int)$gp->posting_version,
                    'journal_date' => (string)$gp->journal_date,
                    'business_date' => (string)$gp->business_date,
                    'lines_sha256' => hash('sha256', json_encode($preview['lines'], JSON_THROW_ON_ERROR))];
            } catch (Throwable $e) { $issues[] = 'GP_COA_OR_BALANCE_'.$leg.':'.$e->getMessage(); }
        }
        if ($totalDebit !== $totalCredit || $totalDebit <= 0) $issues[] = 'TOTAL_BATCH_UNBALANCED';
        if (count($gpRows) !== count($expected)) $issues[] = 'GP_BATCH_INCOMPLETE';
        $ids = array_column($gpRows,'id');
        if ($ids && DB::table('finance_general_postings')->where('company_code', $company)
            ->where('reference_no', $doc->request_number)->whereNotIn('id', $ids)
            ->whereIn('status',['DRAFT','POSTED'])->exists()) $issues[] = 'COMPETING_GP_REFERENCE';
        $issues = array_values(array_unique($issues));
        $evidence = ['company_code' => $company, 'request_id' => $id, 'mode' => $mode,
            'source_status' => $doc->status, 'expected' => $expected, 'gp' => $gpRows,
            'total_debit_cents' => $totalDebit, 'total_credit_cents' => $totalCredit,
            'issues' => $issues];
        $hash = hash('sha256', json_encode($evidence, JSON_THROW_ON_ERROR));
        return ['contract' => 'ERP-RA-V1-I20F', 'mode' => 'READ_ONLY_PREFLIGHT',
            'company_code' => $company, 'request_id' => $id, 'document_mode' => $mode,
            'source_status' => (string)$doc->status,
            'ready' => $issues === [], 'status' => $issues ? 'BLOCKED' : 'READY_TO_SIGN',
            'blockers' => $issues, 'expected_legs' => $expected, 'gp' => $gpRows,
            'total_debit_cents' => $totalDebit, 'total_credit_cents' => $totalCredit,
            'source_actor_user_ids' => array_values(array_unique(array_filter($sourceActors))),
            'months' => array_values(array_unique($months)), 'evidence_sha256' => $hash,
            'post_enabled_for_pt' => self::enabled($company), 'database_writes' => 0,
            'auto_post_gl' => false, 'report_gate' => 'I16_I17_UAT_REQUIRED'];
    }

    public function preflight(Request $request, string $company, string $id): array
    {
        self::rights($request, 'finance.general_posting.view');
        $snapshot = $this->snapshot($company, $id);
        foreach ($snapshot['gp'] as $row) $this->i20e->show($request, $row['id']);
        $signed = self::signoffLatest($company, $id);
        $snapshot['signoff'] = $signed ? [ 'status' => $signed->status,
            'batch_no' => (int)$signed->batch_no,
            'matches_current_evidence' => hash_equals((string)$signed->evidence_sha256, $snapshot['evidence_sha256'])] : null;
        return $snapshot;
    }

    private static function lockPeriods(string $company, array $gpRows): void
    {
        $months = [];
        foreach ($gpRows as $gp) {
            $months[] = substr($gp['business_date'], 0, 7);
            $months[] = substr($gp['journal_date'], 0, 7);
        }
        $months = array_values(array_unique($months)); sort($months);
        if ($months === []) throw new InvalidArgumentException('Tidak ada periode jurnal untuk POST.');
        $rows = DB::table('finance_v1_i06_period_controls')->where('company_code', $company)
            ->whereIn('period_ym', $months)->orderBy('period_ym')->lockForUpdate()
            ->get(['period_ym','is_locked','approval_reference']);
        if ($rows->count() !== count($months) || $rows->contains(static fn($p): bool =>
            (bool)$p->is_locked || trim((string)$p->approval_reference) === '')) {
            throw new InvalidArgumentException('Periode wajib OPEN dengan approval reference sah.');
        }
    }

    public function signoff(Request $r, string $company, string $id, string $hash,
        string $uatSha, string $reference): array
    {
        $actor = self::rights($r, 'finance.general_posting.post');
        return DB::transaction(function () use ($r,$company,$id,$hash,$uatSha,$reference,$actor): array {
            DB::table('pur_v2_requests')->where('id', $id)->where('company_code', $company)
                ->lockForUpdate()->first(['id']) ?: throw new InvalidArgumentException('PR PT tidak ditemukan.');
            $pre = $this->preflight($r, $company, $id);
            if (!$pre['ready']) throw new InvalidArgumentException('Accounting preflight belum siap: '.implode(', ', $pre['blockers']));
            if (!hash_equals($pre['evidence_sha256'], $hash)) throw new InvalidArgumentException('Evidence berubah. Muat ulang.');
            if (in_array($actor['user_id'], $pre['source_actor_user_ids'], true)) {
                throw new AuthorizationException('Finance Controller harus berbeda dari requester/pembuat draft.');
            }
            self::lockPeriods($company, $pre['gp']);
            $last = DB::table(self::SIGNOFF)->where('company_code', $company)
                ->where('request_id', $id)->orderByDesc('batch_no')->lockForUpdate()->first();
            if ($last && $last->status === 'SIGNED') throw new InvalidArgumentException('Sign-off aktif sudah ada.');
            $number = $last ? (int)$last->batch_no + 1 : 1;
            DB::table(self::SIGNOFF)->insert(['id' => (string)Str::ulid(),
                'company_code' => $company, 'request_id' => $id, 'batch_no' => $number,
                'mode' => $pre['document_mode'], 'evidence_sha256' => $hash,
                'gp_snapshot_json' => json_encode($pre['gp'], JSON_THROW_ON_ERROR),
                'controller_reference' => $reference, 'uat_sha256' => $uatSha,
                'controller_user_id' => $actor['user_id'], 'controller_role_id' => $actor['role_id'],
                'signed_at' => now(), 'status' => 'SIGNED', 'created_at' => now(), 'updated_at' => now()]);
            return ['status'=>'SIGNED','company_code'=>$company,'request_id'=>$id,
                'batch_no'=>$number,'post_enabled_for_pt'=>self::enabled($company),
                'auto_post_gl'=>false];
        }, 3);
    }

    public function post(Request $r, string $company, string $id, string $hash): array
    {
        $actor = self::rights($r, 'finance.general_posting.post');
        if (!self::enabled($company)) throw new InvalidArgumentException('Posting I20-F untuk PT belum diaktifkan setelah accounting UAT.');
        if (self::$postingContext !== null) throw new InvalidArgumentException('Posting rekursif ditolak.');
        return DB::transaction(function () use ($r,$company,$id,$hash,$actor): array {
            DB::table('pur_v2_requests')->where('id', $id)->where('company_code', $company)
                ->lockForUpdate()->first(['id']) ?: throw new InvalidArgumentException('PR PT tidak ditemukan.');
            $sign = DB::table(self::SIGNOFF)->where('company_code', $company)
                ->where('request_id', $id)->orderByDesc('batch_no')->lockForUpdate()->first();
            if (!$sign || (string)$sign->status !== 'SIGNED') throw new InvalidArgumentException('Sign-off Finance Controller aktif belum tersedia.');
            if ((string)$sign->controller_user_id === $actor['user_id']
                || (string)$sign->controller_role_id === $actor['role_id']) {
                throw new AuthorizationException('Poster harus berbeda user dan Matrix Role dari Controller.');
            }
            $pre = $this->preflight($r, $company, $id);
            if (!$pre['ready']) throw new InvalidArgumentException('Preflight berubah, POST ditolak.');
            if (!hash_equals($pre['evidence_sha256'], $hash)
                || !hash_equals((string)$sign->evidence_sha256, $hash)
                || !hash_equals((string)$sign->gp_snapshot_json,
                    json_encode($pre['gp'], JSON_THROW_ON_ERROR))) {
                throw new InvalidArgumentException('CoA/saldo/bukti/fingerprint berubah sejak sign-off.');
            }
            self::lockPeriods($company, $pre['gp']);
            // The only authorization permit is local to this process and full DB transaction.
            self::$postingContext = ['actor' => $actor['user_id'], 'company' => $company,
                'gp_ids' => array_column($pre['gp'], 'id')];
            try {
                $posted = [];
                foreach ($pre['expected_legs'] as $leg) {
                    $gp = $pre['gp'][$leg] ?? null;
                    if (!$gp) throw new InvalidArgumentException('Leg GP tidak lengkap: '.$leg);
                    $result = $this->general->postOne($gp['id'], $actor['user_id'], $gp['source_fingerprint']);
                    if (($result['status'] ?? '') !== 'POSTED' || !($result['journal_entry_id'] ?? '')
                        || !empty($result['idempotent'])) throw new InvalidArgumentException('GL POST tidak lengkap. Rollback batch.');
                    $this->assertPostedJournal($company, $gp, $result);
                    $posted[$leg] = ['general_posting_id' => $gp['id'],
                        'journal_entry_id' => $result['journal_entry_id'], 'journal_no' => $result['journal_no']];
                }
                if (count($posted) !== count($pre['expected_legs'])) {
                    throw new InvalidArgumentException('Jumlah jurnal POST tidak sesuai leg sumber.');
                }
                DB::table(self::SIGNOFF)->where('id', $sign->id)->update([
                    'status'=>'POSTED','posted_by_user_id'=>$actor['user_id'],
                    'posted_at'=>now(), 'posted_journals_json'=>json_encode($posted, JSON_THROW_ON_ERROR),
                    'updated_at'=>now(),
                ]);
                return ['status'=>'POSTED','company_code'=>$company,'request_id'=>$id,
                    'batch_no'=>(int)$sign->batch_no,'journal_count'=>count($posted),
                    'journals'=>$posted,'gl_writer'=>'FINANCE_GENERAL_POSTING',
                    'report_reader'=>'EXISTING_I16_I17_COMPANY_COA', 'auto_post_gl'=>false,
                    'accounting_uat_gate'=>'POSTED_REQUIRES_INDEPENDENT_REPORT_PARITY_AUDIT'];
            } finally { self::$postingContext = null; }
        }, 3);
    }

    private static function assertPostedJournal(string $company, array $gp, array $result): void
    {
        $journal = DB::table('finance_journal_entries')->where('id', $result['journal_entry_id'])
            ->where('company_code', $company)->where('status', 'POSTED')->first();
        $link = DB::table('finance_general_posting_journals')
            ->where('general_posting_id', $gp['id'])->where('journal_entry_id', $result['journal_entry_id'])
            ->whereNull('reversal_journal_id')->first();
        $active = DB::table('finance_general_posting_journals')
            ->where('general_posting_id', $gp['id'])->whereNull('reversal_journal_id')->count();
        if (!$journal || !$link || self::cents($journal->total_debit) <= 0
            || $active !== 1
            || self::cents($journal->total_debit) !== self::cents($journal->total_credit)) {
            throw new InvalidArgumentException('Journal link atau saldo GL tidak valid, rollback batch.');
        }
        $lines = DB::table('finance_journal_entry_lines')->where('journal_entry_id', $journal->id)->get();
        $dr = 0; $cr = 0;
        foreach ($lines as $line) { $dr += self::cents($line->debit); $cr += self::cents($line->credit); }
        if ($lines->count() < 2 || $dr !== $cr || $dr !== self::cents($journal->total_debit)) {
            throw new InvalidArgumentException('Line journal GL berbeda dari total, rollback batch.');
        }
    }

    /** Read-only independent evidence after posting, without re-running DRAFT-only I20D previews. */
    public function auditPosted(string $company, string $id): array
    {
        self::ready($company, $id);
        $sign = self::signoffLatest($company, $id);
        $issues = [];
        if (!$sign || (string)$sign->status !== 'POSTED' || !$sign->posted_at) {
            $issues[] = 'BATCH_SIGNOFF_NOT_POSTED';
        }
        $snapshots = $sign ? json_decode((string)$sign->gp_snapshot_json, true) : [];
        $posted = $sign ? json_decode((string)$sign->posted_journals_json, true) : [];
        if (!is_array($snapshots) || !$snapshots || !is_array($posted)
            || count($snapshots) !== count($posted)) $issues[] = 'POSTED_BATCH_INCOMPLETE';
        $journalDates = []; $byLeg = [];
        foreach ((array)$snapshots as $leg => $snapshot) {
            $gpId = (string)($snapshot['id'] ?? '');
            $journalId = (string)($posted[$leg]['journal_entry_id'] ?? '');
            $gp = DB::table('finance_general_postings')->where('id', $gpId)
                ->where('company_code', $company)->first();
            $journal = DB::table('finance_journal_entries')->where('id', $journalId)
                ->where('company_code', $company)->first();
            $history = DB::table('finance_general_posting_journals')
                ->where('general_posting_id', $gpId)->where('journal_entry_id', $journalId)
                ->whereNull('reversal_journal_id')->first();
            $activeLinks = DB::table('finance_general_posting_journals')
                ->where('general_posting_id', $gpId)->whereNull('reversal_journal_id')->count();
            if (!$gp || !$journal || !$history || (string)$gp->status !== 'POSTED'
                || (string)$journal->status !== 'POSTED'
                || $activeLinks !== 1
                || (int)$history->posting_version !== (int)$gp->posting_version) {
                $issues[] = 'GP_GL_ACTIVE_LINK_MISSING_'.$leg;
                continue;
            }
            if ((string)$gp->source_fingerprint !== (string)($snapshot['source_fingerprint'] ?? '')
                || (string)($gp->outlet_id ?? '') !== (string)($journal->outlet_id ?? '')
                // Journal source_key is a versioned projection of the GP source_key.
                || !str_starts_with((string)$journal->source_key, 'GENERAL:'.(string)$gp->source_key.':V')) {
                $issues[] = 'GP_GL_FINGERPRINT_OR_SCOPE_DRIFT_'.$leg;
            }
            try {
                $lines = DB::table('finance_journal_entry_lines')
                    ->where('journal_entry_id', $journalId)->orderBy('line_no')->get();
                $expected = $this->general->previewOne($gpId);
                $this->bridge->assertPersisted($gp, $expected['lines']);
                $dr = 0; $cr = 0;
                foreach ($lines as $index => $line) {
                    $dr += self::cents($line->debit);
                    $cr += self::cents($line->credit);
                    $want = $expected['lines'][$index] ?? null;
                    if (!$want || (string)$line->account_id !== (string)$want['account_id']
                        || self::cents($line->debit) !== self::cents($want['debit'])
                        || self::cents($line->credit) !== self::cents($want['credit'])) {
                        $issues[] = 'GL_LINES_NOT_PT_COA_DRAFT_'.$leg;
                    }
                }
                if ($lines->count() < 2 || $lines->count() !== count($expected['lines'])
                    || $dr <= 0 || $dr !== $cr
                    || $dr !== self::cents($journal->total_debit)
                    || $cr !== self::cents($journal->total_credit)) {
                    $issues[] = 'GL_UNBALANCED_'.$leg;
                }
            } catch (Throwable $e) { $issues[] = 'GL_AUDIT_FAILED_'.$leg; }
            $journalDates[] = (string)$journal->journal_date;
            $byLeg[$leg] = ['gp_id' => $gpId, 'status' => $gp->status,
                'journal_no' => $journal->journal_no, 'journal_date' => $journal->journal_date];
        }
        if ($sign && count($byLeg) !== count((array)$snapshots)) $issues[] = 'GL_LEGS_INCOMPLETE';
        $all = array_values(array_unique($issues));
        return ['contract' => 'ERP-RA-V1-I20F', 'mode' => 'READ_ONLY_POSTED_AUDIT',
            'company_code' => $company, 'request_id' => $id,
            'status' => $all ? 'REVIEW_REQUIRED' : 'POSTED_GL_PARITY_CANDIDATE',
            'blockers' => $all, 'gp_gl' => $byLeg, 'journal_dates' => $journalDates,
            'batch_no' => $sign ? (int)$sign->batch_no : null, 'database_writes' => 0,
            'report_gate' => 'I16_I17_NUMERIC_AND_ACCOUNTING_UAT_REQUIRED',
            'runtime_http_verified' => false, 'auto_post_gl' => false, 'gate' => 'NO_GO_UAT'];
    }

    public static function assertContext(object $gp, ?string $userId): void
    {
        $context = self::$postingContext;
        if (!$context || (string)($context['actor'] ?? '') !== (string)$userId
            || (string)($context['company'] ?? '') !== (string)$gp->company_code
            || !in_array((string)$gp->id, $context['gp_ids'] ?? [], true)
            || !self::enabled((string)$gp->company_code)) {
            throw new InvalidArgumentException('GP I20-B/C/D hanya dapat POST melalui batch I20-F berizin.');
        }
    }

    /** Prevent I20-E or the standard GP editor reversing only one leg of a signed batch. */
    public static function assertNoSingleLegReopen(string $gpId): void
    {
        if (!Schema::hasTable(self::SIGNOFF)) return;
        foreach ([self::B, self::C, self::D] as $table) {
            if (!Schema::hasTable($table)) continue;
            $link = DB::table($table)->where('general_posting_id', $gpId)
                ->first(['company_code','request_id']);
            if (!$link) continue;
            $latest = self::signoffLatest((string)$link->company_code, (string)$link->request_id);
            if (!$latest || (string)$latest->status !== 'POSTED') continue;
            $snapshot = json_decode((string)$latest->gp_snapshot_json, true);
            if (!in_array($gpId, array_column(is_array($snapshot) ? $snapshot : [], 'id'), true)) continue;
            if (!self::$reversalContext || !in_array($gpId, self::$reversalContext['gp_ids'], true)
                || (string)$link->request_id !== self::$reversalContext['request_id']
                || (string)$link->company_code !== self::$reversalContext['company_code']) {
                throw new InvalidArgumentException('GP I20-F harus reversal bersama melalui Accounting batch di Purchasing Posting.');
            }
        }
    }

    public function reverse(Request $request, string $company, string $id, string $reason): array
    {
        $actor = self::rights($request, 'finance.general_posting.reopen');
        if (self::$reversalContext !== null) throw new InvalidArgumentException('Reversal rekursif ditolak.');
        return DB::transaction(function () use ($request,$company,$id,$reason,$actor): array {
            DB::table('pur_v2_requests')->where('id', $id)->where('company_code', $company)
                ->lockForUpdate()->first(['id']) ?: throw new InvalidArgumentException('PR PT tidak ditemukan.');
            $latest = DB::table(self::SIGNOFF)->where('company_code', $company)
                ->where('request_id', $id)->orderByDesc('batch_no')->lockForUpdate()->first();
            if (!$latest || (string)$latest->status !== 'POSTED')
                throw new InvalidArgumentException('Batch belum POSTED, tidak dapat reversal.');
            if ((string)$latest->posted_by_user_id === $actor['user_id'])
                throw new AuthorizationException('Reversal harus disetujui operator berbeda dari poster.');
            $posted = $this->auditPosted($company, $id);
            if ($posted['status'] !== 'POSTED_GL_PARITY_CANDIDATE')
                throw new InvalidArgumentException('Ada drift GP/GL; reversal otomatis ditahan untuk audit.');
            $gpRows = json_decode((string)$latest->gp_snapshot_json, true);
            self::lockPeriods($company, $gpRows);
            foreach ($gpRows as $gp) $this->i20e->show($request, (string)$gp['id']);
            self::$reversalContext = ['company_code'=>$company,'request_id'=>$id,
                'gp_ids'=>array_column($gpRows,'id')];
            try {
                foreach (array_reverse($gpRows) as $gp) {
                    $this->general->reopen((string)$gp['id'], $reason, $actor['user_id']);
                }
                DB::table(self::SIGNOFF)->where('id', $latest->id)->update([
                    'status'=>'REVERSED','reversed_by_user_id'=>$actor['user_id'],
                    'reversed_at'=>now(),'reversal_reason_sha256'=>hash('sha256', $reason),
                    'updated_at'=>now(),
                ]);
                return ['contract'=>'ERP-RA-V1-I20F','status'=>'REVERSED',
                    'request_id'=>$id,'company_code'=>$company,'journal_count'=>count($gpRows),
                    'gl_writer'=>'FINANCE_GENERAL_POSTING',
                    'history_preserved'=>true,'source_request_unchanged'=>true];
            } finally { self::$reversalContext = null; }
        }, 3);
    }
}
