<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Services\ErpV11\I10GeneralPostingBridgeService;
use App\Services\Finance\{FinanceGeneralPostingService, PtJournalPeriodEvidenceService};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Controlled HF05 / HF06A GP batch. The ONLY GL writer remains GP::postOne().
 * A per-request controller signature does not replace period, bank, proof, CoA or UAT gates.
 */
final class ErpRaV1I11Hf06bControlledPostingService
{
    private const SIGNOFF = 'erp_ra_i11_hf06b_signoffs';
    private const HF05 = 'erp_ra_i11_hf05_gp_links';
    private const HF06A = 'erp_ra_i11_hf06a_gp_links';
    private const HF05_LEGS = ['ACCEPTANCE_AP_ACCRUAL', 'RELEASED_AP_PAYMENT'];
    private const HF06A_LEGS = ['PREPAYMENT_TRANSFER', 'ACCEPTANCE_AP_ACCRUAL', 'AP_PREPAYMENT_CLEARING'];
    private static ?array $postingContext = null;

    public function __construct(
        private readonly ErpRaV1I11Hf05PolicyBDraftService $hf05,
        private readonly ErpRaV1I11Hf06aPrepaymentService $hf06a,
        private readonly FinanceGeneralPostingService $general,
        private readonly I10GeneralPostingBridgeService $bridge,
        private readonly PtJournalPeriodEvidenceService $periods,
    ) {}

    private static function schema(): void
    {
        foreach ([self::SIGNOFF, self::HF05, self::HF06A, 'pur_v2_requests',
            'pur_v2_i12_completions', 'pur_v2_disbursements', 'pur_v2_tax_reviews',
            'finance_general_postings', 'finance_general_posting_journals',
            'finance_v11_company_coas', 'finance_v11_i10_coa_gl_bridges',
            'finance_journal_entries', 'finance_v11_i14_events',
            'finance_v1_i06_period_controls'] as $table) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException('Schema Finance belum siap: '.$table);
        }
    }

    /** Reuse the existing General Posting permission + Finance portal/menu Matrix. */
    private static function rights(Request $request, string $permission): string
    {
        $user = $request->user();
        $token = strtolower((string) ($user?->currentAccessToken()?->name ?? ''));
        if (!$user || !(bool) $user->is_active || $token === 'pos' || str_starts_with($token, 'pos:')
            || !$user->hasPermissionTo($permission, 'web')) {
            throw new AuthorizationException('Hak General Posting Finance ditolak.');
        }
        foreach (['user_access_assignments', 'access_portals', 'access_menus',
            'access_role_portal_permissions', 'access_role_menu_permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new AuthorizationException('Access Matrix belum siap.');
        }
        $assignments = DB::table('user_access_assignments')->where('user_id', $user->getKey())
            ->limit(2)->get(['access_role_id', 'access_level_id']);
        if ($assignments->count() !== 1) throw new AuthorizationException('Assignment Matrix harus tepat satu.');
        $role = $assignments->first();
        $portal = DB::table('access_portals')->where('code', 'finance')->where('is_active', true)->first(['id']);
        $menu = $portal ? DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', 'finance-general-posting')->where('is_active', true)->first(['id']) : null;
        if (!$portal || !$menu) throw new AuthorizationException('Menu GP Finance tidak tersedia.');
        foreach ([['access_role_portal_permissions', 'portal_id', $portal->id],
            ['access_role_menu_permissions', 'menu_id', $menu->id]] as [$table, $column, $value]) {
            $level = $role->access_level_id;
            $rows = DB::table($table)->where('access_role_id', $role->access_role_id)
                ->where($column, $value)->where(static function ($query) use ($level): void {
                    $query->whereNull('access_level_id');
                    if ($level !== null) $query->orWhere('access_level_id', $level);
                })->limit(4)->get(['access_level_id', 'can_view',
                    ...($table === 'access_role_menu_permissions' ? ['can_edit'] : [])]);
            $exact = $level !== null ? $rows->filter(static fn ($row): bool =>
                (string) $row->access_level_id === (string) $level) : collect();
            $base = $rows->filter(static fn ($row): bool => $row->access_level_id === null);
            $grant = $level !== null && $exact->count() === 1 ? $exact->first()
                : ($exact->count() === 0 && $base->count() === 1 ? $base->first() : null);
            if (!$grant || !$grant->can_view
                || ($permission !== 'finance.general_posting.view'
                    && $table === 'access_role_menu_permissions' && !$grant->can_edit)) {
                throw new AuthorizationException('Access Matrix General Posting menolak aksi.');
            }
        }
        return (string) $user->getKey();
    }

    private static function enabled(string $company): bool
    {
        $allowed = array_map('trim', explode(',', strtoupper((string) config('erp_ra_hf06b.post_companies', ''))));
        return config('erp_ra_hf06b.post_enabled') === true && in_array($company, $allowed, true);
    }

    private static function decimal(mixed $value): string
    {
        $value = trim((string) $value);
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $value)) {
            throw new InvalidArgumentException('Nominal GP harus positif, maksimal dua desimal.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value), 2, '');
        return (ltrim($whole, '0') ?: '0').'.'.str_pad($fraction, 2, '0');
    }

    /** Returns a full, revalidated immutable evidence payload; no DB write. */
    private function evidence(Request $request, string $company, string $id): array
    {
        self::schema();
        // The original HF05 queue enforces company/outlet access, Spatie and Matrix.
        $items = $this->hf05->queue($request, $company, $id)['items'] ?? [];
        if (count($items) !== 1 || (string) $items[0]['request_id'] !== $id) {
            throw new AuthorizationException('PR tidak dalam scope Finance pengguna.');
        }
        $a = DB::table(self::HF05)->where('company_code', $company)->where('request_id', $id)
            ->get()->keyBy('leg_code');
        $b = DB::table(self::HF06A)->where('company_code', $company)->where('request_id', $id)
            ->get()->keyBy('leg_code');
        $blocks = [];
        $flavor = $a->isNotEmpty() && $b->isEmpty() ? 'HF05'
            : ($b->isNotEmpty() && $a->isEmpty() ? 'HF06A' : 'INVALID');
        $links = $flavor === 'HF05' ? $a : $b;
        $expected = $flavor === 'HF05' ? self::HF05_LEGS : self::HF06A_LEGS;
        if ($flavor === 'INVALID' || $links->count() !== count($expected)
            || $links->keys()->sort()->values()->all() !== collect($expected)->sort()->values()->all()) {
            $blocks[] = 'Draft GP harus satu batch lengkap, tidak campur HF05 dan HF06-A.';
        }
        $base = $flavor === 'HF06A' ? $this->hf06a->preview($request, $company, $id)
            : $this->hf05->preview($request, $company, $id);
        $expectedSelfMessages = [
            'Draft HF05 sudah dibuat. Periksa General Posting yang ada; jangan buat ulang.',
            'Draft uang muka sudah ada. Jangan buat ulang.',
            'Jurnal I14/settlement lain sudah ada. Rekonsiliasi duplikasi wajib.',
        ];
        foreach ($base['blockers'] ?? [] as $block) {
            if (!in_array($block, $expectedSelfMessages, true)) $blocks[] = $block;
        }

        $gpIds = $links->pluck('general_posting_id')->map(static fn ($v): string => (string) $v)->all();
        if (count($gpIds) !== count(array_unique($gpIds))) $blocks[] = 'GP dalam batch tidak unik.';
        if (DB::table('finance_v11_i14_events')->where('request_id', $id)
            ->where('stage', '<>', 'PO_COMMITMENT')->exists()
            || DB::table('pur_v2_finance_settlements')->where('request_id', $id)->exists()
            || DB::table('finance_general_postings')
                ->where(static function ($q) use ($id): void {
                    $q->where('source_key', 'like', '%'.$id.'%')
                        ->orWhere('metadata', 'like', '%'.$id.'%');
                })->when($gpIds !== [],
                    static fn ($query) => $query->whereNotIn('id', $gpIds))->exists()
            || DB::table('finance_journal_entries')
                ->where(static fn ($q) => $q->where('source_id', $id)->orWhere('source_key', 'like', '%'.$id.'%'))->exists()) {
            $blocks[] = 'Ada writer I14, settlement atau jurnal lain; tolak double-post.';
        }
        $completion = DB::table('pur_v2_i12_completions')->where('request_id', $id)
            ->where('company_code', $company)->first(['id', 'locked_snapshot_sha256', 'completed_on']);
        if (!$completion) $blocks[] = 'Completion I12 hilang.';
        $disb = DB::table('pur_v2_disbursements')->where('request_id', $id)->where('company_code', $company)
            ->limit(2)->get(['id', 'proof_sha256', 'transferred_on']);
        if ($disb->count() !== 1) $blocks[] = 'Transfer bank tidak unik.';
        $gp = [];
        $accountRoles = [];
        $signedUsers = [];
        $periods = [];
        foreach ($expected as $leg) {
            $link = $links->get($leg);
            if (!$link) continue;
            if (!$completion || (string) $link->completion_id !== (string) $completion->id
                || !hash_equals((string) $link->completion_sha256, (string) $completion->locked_snapshot_sha256)) {
                $blocks[] = 'Snapshot completion berubah pada '.$leg;
            }
            $signedUsers[] = (string) $link->acknowledged_by_user_id;
            $row = DB::table('finance_general_postings')->where('id', $link->general_posting_id)->first();
            if (!$row || (string) $row->company_code !== $company
                || (string) $row->status !== 'DRAFT' || (int) $row->posting_version !== 0
                || DB::table('finance_general_posting_journals')->where('general_posting_id', $link->general_posting_id)->exists()) {
                $blocks[] = 'GP '.$leg.' bukan draft bersih untuk POST pertama.';
                continue;
            }
            $meta = json_decode((string) $row->metadata, true);
            $identity = $meta['v11_i10']['source_identity'] ?? '';
            $expectedIdentity = 'ERP_RA_HF05:POLICY_B:'.$id.':'.($flavor === 'HF06A' ? 'HF06A:' : '').$leg;
            if ($identity !== $expectedIdentity || !str_starts_with((string) $row->source_key, 'ERP11:')) {
                $blocks[] = 'Lineage source GP '.$leg.' berubah.';
            }
            $date = $leg === 'RELEASED_AP_PAYMENT' || $leg === 'PREPAYMENT_TRANSFER'
                ? (string) ($base['payment_date'] ?? '') : (string) ($base['recognition_date'] ?? '');
            if ((string) $row->business_date !== $date || (string) $row->journal_date !== $date
                || (string) ($base['outlet_id'] ?? '') !== (string) ($row->outlet_id ?? '')) {
                $blocks[] = 'Tanggal cutoff atau outlet GP '.$leg.' berubah.';
            }
            try {
                $period = $this->periods->inspect($company, (string) $row->business_date, (string) $row->journal_date);
                $periods[$leg] = $period['periods'];
                if (!$period['i06_periods_all_explicit_open']
                    || collect($period['periods'])->contains(static fn ($period): bool =>
                        !$period['approval_reference_present'])) $blocks[] = 'Periode '.$leg.' tidak OPEN dengan bukti approval.';
            } catch (\Throwable $error) { $blocks[] = 'Tanggal/periode GP '.$leg.' tidak valid.'; }
            try {
                $preview = $this->general->previewOne((string) $row->id);
                if (!$preview['balanced'] || count($preview['lines']) !== 2
                    || self::decimal($preview['total_debit']) !== (string) ($base['amount'] ?? '')
                    || self::decimal($preview['total_credit']) !== (string) ($base['amount'] ?? '')) {
                    throw new InvalidArgumentException('Nominal/debit-kredit berubah.');
                }
                $this->bridge->assertPersisted($row, $preview['lines']);
                $declared = $meta['v11_i10']['v11_lines'] ?? [];
                if (count($declared) !== 2) throw new InvalidArgumentException('Bridge dua baris tidak valid.');
                $accounts = [];
                foreach ($declared as $line) {
                    $account = DB::table('finance_v11_company_coas')
                        ->where('company_code', $company)->where('id', $line['v11_coa_id'] ?? '')
                        ->where('is_active', true)->where('is_postable', true)->where('is_header', false)
                        ->first(['id', 'code', 'account_type']);
                    if (!$account) throw new InvalidArgumentException('CoA PT tidak aktif.');
                    $accounts[] = $account;
                }
                $debitFirst = self::decimal($preview['lines'][0]['debit'] ?? 0) === (string) $base['amount'];
                $creditLast = self::decimal($preview['lines'][1]['credit'] ?? 0) === (string) $base['amount'];
                if (!$debitFirst || !$creditLast || self::decimal($preview['lines'][0]['credit'] ?? 0) !== '0.00'
                    || self::decimal($preview['lines'][1]['debit'] ?? 0) !== '0.00') {
                    throw new InvalidArgumentException('Orientasi Dr/Cr harus sesuai Model B.');
                }
                $types = array_map(static fn ($a): string => strtoupper((string) $a->account_type), $accounts);
                $expectedTypes = match ($leg) {
                    'ACCEPTANCE_AP_ACCRUAL' => [in_array($types[0], ['ASSET', 'EXPENSE'], true), $types[1] === 'LIABILITY'],
                    'RELEASED_AP_PAYMENT' => [$types[0] === 'LIABILITY', $types[1] === 'ASSET'],
                    'PREPAYMENT_TRANSFER' => [$types[0] === 'ASSET', $types[1] === 'ASSET'],
                    default => [$types[0] === 'LIABILITY', $types[1] === 'ASSET'],
                };
                if (in_array(false, $expectedTypes, true)) throw new InvalidArgumentException('Tipe CoA tidak sesuai Model B.');
                $accountRoles[$leg] = [$accounts[0]->id, $accounts[1]->id];
                $gp[$leg] = [
                    'id' => (string) $row->id, 'status' => (string) $row->status,
                    'posting_no' => (string) $row->posting_no,
                    'source_fingerprint' => (string) $row->source_fingerprint,
                    'posting_version' => (int) $row->posting_version,
                    'journal_date' => (string) $row->journal_date,
                    'accounts' => $accountRoles[$leg],
                    'debit' => self::decimal($preview['total_debit']),
                    'lines_sha256' => hash('sha256', json_encode($preview['lines'], JSON_THROW_ON_ERROR)),
                ];
            } catch (\Throwable $error) { $blocks[] = 'Validasi CoA/GL '.$leg.': '.$error->getMessage(); }
        }
        if (count($gp) === count($expected)) {
            $ap = $accountRoles['ACCEPTANCE_AP_ACCRUAL'][1];
            if ($flavor === 'HF05' && ($ap !== $accountRoles['RELEASED_AP_PAYMENT'][0]
                || $accountRoles['RELEASED_AP_PAYMENT'][0] === $accountRoles['RELEASED_AP_PAYMENT'][1])) {
                $blocks[] = 'AP harus sama pada accrual dan pelunasan.';
            }
            if ($flavor === 'HF06A' && ($ap !== $accountRoles['AP_PREPAYMENT_CLEARING'][0]
                || $accountRoles['PREPAYMENT_TRANSFER'][0] !== $accountRoles['AP_PREPAYMENT_CLEARING'][1])) {
                $blocks[] = 'AP dan akun uang muka harus klir 1:1.';
            }
            $bankAccount = $flavor === 'HF05' ? $accountRoles['RELEASED_AP_PAYMENT'][1]
                : $accountRoles['PREPAYMENT_TRANSFER'][1];
            $expectedBank = $flavor === 'HF05'
                ? ($base['lines']['RELEASED_AP_PAYMENT'][1]['v11_coa_id'] ?? null)
                : ($base['lines']['PREPAYMENT_TRANSFER'][1]['v11_coa_id'] ?? null);
            if ($bankAccount !== $expectedBank) $blocks[] = 'Rekening bank GP harus sama dengan rekening sumber Treasury.';
            $cost = $accountRoles['ACCEPTANCE_AP_ACCRUAL'][0];
            if (count(array_unique([$cost, $ap, $bankAccount])) !== 3) {
                $blocks[] = 'Akun biaya/aset, utang, dan bank wajib berbeda.';
            }
            if ($flavor === 'HF06A') {
                $advance = $accountRoles['PREPAYMENT_TRANSFER'][0];
                if (count(array_unique([$cost, $ap, $bankAccount, $advance])) !== 4) {
                    $blocks[] = 'Akun uang muka harus berbeda dari akun biaya, AP dan bank.';
                }
            }
        }
        $signoff = DB::table(self::SIGNOFF)->where('request_id', $id)
            ->where('company_code', $company)->first();
        $postedJournals = [];
        if ($signoff && (string) $signoff->status === 'POSTED') {
            foreach ($links as $leg => $link) {
                $journal = DB::table('finance_general_posting_journals as link')
                    ->join('finance_journal_entries as journal', 'journal.id', '=', 'link.journal_entry_id')
                    ->where('link.general_posting_id', $link->general_posting_id)
                    ->where('journal.company_code', $company)->where('journal.status', 'POSTED')
                    ->orderByDesc('link.posting_version')->first(['journal.journal_no', 'journal.id']);
                if ($journal) $postedJournals[$leg] = ['journal_entry_id' => $journal->id, 'journal_no' => $journal->journal_no];
            }
        }
        $payload = [
            'company' => $company, 'request' => $id, 'flavor' => $flavor,
            'completion_sha' => $completion?->locked_snapshot_sha256,
            'proof_sha' => $disb->first()?->proof_sha256,
            'source_fingerprint' => $base['fingerprint'] ?? null,
            'gp' => $gp, 'periods' => $periods,
        ];
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        return [
            'company_code' => $company, 'request_id' => $id,
            'request_number' => $base['request_number'] ?? null,
            'flavor' => $flavor, 'gp' => $gp, 'creator_user_ids' => array_values(array_unique($signedUsers)),
            'evidence_sha256' => $hash,
            'ready' => $blocks === [], 'blockers' => array_values(array_unique($blocks)),
            'controller_signoff' => $signoff ? [
                'status' => $signoff->status, 'reference' => $signoff->controller_reference,
                'signed_at' => $signoff->signed_at, 'posted_at' => $signoff->posted_at,
                'matches_current_evidence' => hash_equals((string) $signoff->evidence_sha256, $hash),
            ] : null,
            'posted_journals' => $postedJournals,
            'post_enabled_for_pt' => self::enabled($company),
            'database_writes' => 0, 'auto_post_gl' => false,
        ];
    }

    public function preview(Request $request, string $company, string $id): array
    {
        self::rights($request, 'finance.general_posting.view');
        return $this->evidence($request, $company, $id);
    }

    public function sign(Request $request, string $company, string $id, string $hash, string $reference): array
    {
        $actor = self::rights($request, 'finance.general_posting.post');
        return DB::transaction(function () use ($request, $company, $id, $hash, $reference, $actor): array {
            $this->lockRequest($company, $id);
            $this->lockPeriods($company, $id);
            $e = $this->evidence($request, $company, $id);
            if (!$e['ready']) throw ValidationException::withMessages(['review' => $e['blockers']]);
            if (!hash_equals($e['evidence_sha256'], $hash)) throw new InvalidArgumentException('Evidence berubah. Refresh sebelum sign-off.');
            if (in_array($actor, $e['creator_user_ids'], true)) {
                throw new AuthorizationException('Finance Controller harus berbeda dari pembuat draft.');
            }
            $old = DB::table(self::SIGNOFF)->where('request_id', $id)->lockForUpdate()->first();
            if ($old) throw new InvalidArgumentException('Sudah ada sign-off. Perubahan draft perlu prosedur pembatalan/review manual.');
            DB::table(self::SIGNOFF)->insert([
                'id' => (string) Str::ulid(), 'request_id' => $id, 'company_code' => $company,
                'flavor' => $e['flavor'], 'evidence_sha256' => $hash,
                'gp_snapshot_json' => json_encode($e['gp'], JSON_THROW_ON_ERROR),
                'controller_reference' => $reference, 'controller_user_id' => $actor,
                'signed_at' => now(), 'status' => 'SIGNED', 'created_at' => now(), 'updated_at' => now(),
            ]);
            return ['status' => 'SIGNED', 'request_id' => $id,
                'company_code' => $company, 'post_enabled_for_pt' => self::enabled($company)];
        }, 3);
    }

    public function post(Request $request, string $company, string $id, string $hash): array
    {
        $actor = self::rights($request, 'finance.general_posting.post');
        if (!self::enabled($company)) throw new InvalidArgumentException('Controlled GL POST belum diaktifkan untuk PT ini. UAT dan cutover sign-off wajib.');
        if (self::$postingContext !== null) throw new InvalidArgumentException('Posting batch rekursif ditolak.');
        return DB::transaction(function () use ($request, $company, $id, $hash, $actor): array {
            $this->lockRequest($company, $id);
            $record = DB::table(self::SIGNOFF)->where('request_id', $id)
                ->where('company_code', $company)->lockForUpdate()->first();
            if (!$record || (string) $record->status !== 'SIGNED') {
                throw new InvalidArgumentException('Sign-off aktif Finance Controller belum tersedia.');
            }
            if ((string) $record->controller_user_id === $actor) {
                throw new AuthorizationException('Poster harus berbeda dari Finance Controller penandatangan.');
            }
            $this->lockPeriods($company, $id);
            $e = $this->evidence($request, $company, $id);
            if (!$e['ready']) throw ValidationException::withMessages(['review' => $e['blockers']]);
            if (!hash_equals($e['evidence_sha256'], $hash)
                || !hash_equals((string) $record->evidence_sha256, $hash)
                || (string) $record->flavor !== $e['flavor']
                || !hash_equals((string) $record->gp_snapshot_json, json_encode($e['gp'], JSON_THROW_ON_ERROR))) {
                throw new InvalidArgumentException('GP, bukti, CoA atau periode berubah sejak sign-off. POST dibatalkan.');
            }
            // In-process permit covers ONLY this request/GP batch; normal GP POST stays hard-held.
            self::$postingContext = ['actor' => $actor, 'ids' => array_column($e['gp'], 'id')];
            try {
                $results = [];
                foreach ($e['gp'] as $leg => $row) {
                    $results[$leg] = $this->general->postOne((string) $row['id'], $actor,
                        (string) $row['source_fingerprint']);
                    if (($results[$leg]['status'] ?? null) !== 'POSTED'
                        || !($results[$leg]['journal_entry_id'] ?? null)
                        || !empty($results[$leg]['idempotent'])) {
                        throw new InvalidArgumentException('Hasil GP POST tidak lengkap. Seluruh batch dibatalkan.');
                    }
                }
            } finally { self::$postingContext = null; }
            DB::table(self::SIGNOFF)->where('request_id', $id)->update([
                'status' => 'POSTED', 'posted_by_user_id' => $actor,
                'posted_at' => now(), 'updated_at' => now(),
            ]);
            return ['status' => 'POSTED', 'request_id' => $id, 'company_code' => $company,
                'journals' => $results, 'atomic_leg_count' => count($results),
                'gl_writer' => 'FINANCE_GENERAL_POSTING', 'duplicate_post_denied' => true];
        }, 3);
    }

    private function lockRequest(string $company, string $id): void
    {
        if (!DB::table('pur_v2_requests')->where('id', $id)->where('company_code', $company)
            ->lockForUpdate()->first(['id'])) {
            throw new AuthorizationException('PR tidak ada pada PT ini.');
        }
    }

    /** Keep month control records locked throughout the complete multi-leg GL transaction. */
    private function lockPeriods(string $company, string $id): void
    {
        $gpIds = DB::table(self::HF05)->where('request_id', $id)->where('company_code', $company)
            ->pluck('general_posting_id')->merge(DB::table(self::HF06A)->where('request_id', $id)
                ->where('company_code', $company)->pluck('general_posting_id'))->all();
        $dates = DB::table('finance_general_postings')->whereIn('id', $gpIds)
            ->where('company_code', $company)->get(['business_date', 'journal_date']);
        if ($dates->count() !== count($gpIds) || $gpIds === []) {
            throw new InvalidArgumentException('Batch GP tidak lengkap untuk mengunci periode.');
        }
        $months = [];
        foreach ($dates as $gp) {
            foreach ([(string) $gp->business_date, (string) $gp->journal_date] as $date) {
                PtJournalPeriodEvidenceService::assertDate($date);
                $months[] = substr($date, 0, 7);
            }
        }
        $months = array_values(array_unique($months));
        sort($months);
        $records = DB::table('finance_v1_i06_period_controls')
            ->where('company_code', $company)->whereIn('period_ym', $months)
            ->orderBy('period_ym')->lockForUpdate()
            ->get(['period_ym', 'is_locked', 'approval_reference']);
        if ($records->count() !== count($months) || $records->contains(static fn ($r): bool =>
            (bool) $r->is_locked || trim((string) $r->approval_reference) === '')) {
            throw new InvalidArgumentException('Periode wajib OPEN dan mempunyai approval reference sebelum POST.');
        }
    }

    /** Called at the existing HF05 guard in postOne(), including other entrypoints. */
    public static function assertBatchAuthorization(object $gp, ?string $userId): void
    {
        $context = self::$postingContext;
        if (!$context || (string) ($context['actor'] ?? '') !== (string) $userId
            || !in_array((string) $gp->id, $context['ids'] ?? [], true)
            || !self::enabled((string) $gp->company_code)) {
            throw new InvalidArgumentException('Model B HF05/HF06A hanya bisa POST melalui batch HF06-B berizin.');
        }
    }

    public static function assertNoSingleLegReopen(string $generalPostingId): void
    {
        if ((Schema::hasTable(self::HF05)
                && DB::table(self::HF05)->where('general_posting_id', $generalPostingId)->exists())
            || (Schema::hasTable(self::HF06A)
                && DB::table(self::HF06A)->where('general_posting_id', $generalPostingId)->exists())) {
            throw new InvalidArgumentException('Reversal Policy B harus seluruh batch dengan approval terpisah, tidak boleh unpost satu leg.');
        }
    }
}
