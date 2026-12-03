<?php

declare(strict_types=1);

namespace App\Services\ErpPdFixV1;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * One scoped PRv2 projection reused across Finance Posting, Reconciliation and GP.
 * I25 owns outlet/PT visibility. I07 never stages, transfers, posts or alters a role.
 */
final class ErpPdFlowV2I07PostingParityService
{
    public const CONTRACT = 'ERP-PD-FLOW-V2-I07';

    private const REQUIRED = [
        'pur_v2_disbursements' => ['request_id', 'purchase_order_id', 'company_code', 'status', 'amount', 'funding_treasury_account_id', 'proof_sha256', 'proof_storage_path', 'bank_transfer_reference', 'release_event_id'],
        'finance_v11_i14_events' => ['id', 'request_id', 'stage', 'status', 'company_code', 'outlet_id', 'amount', 'general_posting_id'],
        'finance_v11_i14_account_maps' => ['company_code', 'outlet_id', 'role', 'treasury_account_id', 'is_active'],
        'finance_general_postings' => ['id', 'company_code', 'outlet_id', 'status', 'source_key', 'posting_no', 'reference_no'],
        'finance_general_posting_journals' => ['general_posting_id', 'journal_entry_id', 'reversal_journal_id', 'journal_no'],
        'finance_journal_entries' => ['id', 'company_code', 'status', 'total_debit', 'total_credit'],
    ];

    public function __construct(private readonly I25PoCommitmentReadService $commitments) {}

    private static function assertBackoffice(Request $request): void
    {
        $user = $request->user();
        if (!$user || !$user->is_active) throw new AuthorizationException('Akun Backoffice tidak aktif.');
        $token = strtolower((string) ($user->currentAccessToken()?->name ?? ''));
        if ($token === 'pos' || str_starts_with($token, 'pos:')) {
            throw new AuthorizationException('Token Android POS tidak dapat membuka laporan Finance.');
        }
    }

    private static function verifySchema(): void
    {
        foreach (self::REQUIRED as $table => $columns) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException('I07 schema belum lengkap: ' . $table);
            foreach ($columns as $column) {
                if (!Schema::hasColumn($table, $column)) {
                    throw new InvalidArgumentException('I07 kolom belum tersedia: ' . $table . '.' . $column);
                }
            }
        }
    }

    private static function rows(string $table, string $field, array $ids, int $cap, array $columns): array
    {
        if ($ids === []) return [];
        $rows = DB::table($table)->whereIn($field, $ids)->limit($cap + 1)->get($columns);
        if ($rows->count() > $cap) throw new InvalidArgumentException('I07 READ_LIMIT_TRUNCATED: ' . $table);
        return $rows->all();
    }

    private static function grouped(array $rows, string $field): array
    {
        $result = [];
        foreach ($rows as $row) $result[(string) $row->{$field}][] = $row;
        return $result;
    }

    private static function cents(string $value): int
    {
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $value)) {
            throw new InvalidArgumentException('Nominal ledger tidak valid; perlu audit I24.');
        }
        [$int, $dec] = array_pad(explode('.', $value, 2), 2, '');
        return (int) $int * 100 + (int) str_pad($dec, 2, '0');
    }

    private static function mappingState(array $maps, string $role, ?string $outlet, string $treasury = ''): string
    {
        $eligible = array_values(array_filter($maps, static fn ($row): bool => (string) $row->role === $role
            && (string) $row->treasury_account_id === $treasury
            && ($row->outlet_id === null || (string) $row->outlet_id === (string) $outlet)));
        $specific = array_values(array_filter($eligible, static fn ($row): bool => $outlet !== null && (string) $row->outlet_id === $outlet));
        $effective = $specific !== [] ? $specific : array_values(array_filter($eligible, static fn ($row): bool => $row->outlet_id === null));
        if ($effective === []) return 'MISSING';
        return count($effective) === 1 ? 'PRESENT_NEEDS_I26_COA_VERIFICATION' : 'AMBIGUOUS';
    }

    private static function stageOf(?object $event, ?string $outlet, array $gpById, array $journalByGp, array $entryById): array
    {
        if (!$event) return ['event_status' => 'NOT_STAGED', 'gp_status' => 'NOT_CREATED',
            'gl_status' => 'NOT_POSTED', 'general_posting_id' => null, 'posting_no' => null,
            'journal_no' => null];
        $gpId = $event->general_posting_id ? (string) $event->general_posting_id : '';
        $gp = $gpById[$gpId] ?? null;
        $outletMismatch = $gp && (string) ($gp->outlet_id ?? '') !== (string) ($event->outlet_id ?? '');
        $eventOutletMismatch = (string) ($event->outlet_id ?? '') !== (string) ($outlet ?? '');
        $gpCompanyMismatch = $gp && (string) $gp->company_code !== (string) $event->company_code;
        $links = $journalByGp[$gpId] ?? [];
        $activeLinks = array_values(array_filter($links, static fn ($link): bool => $link->reversal_journal_id === null));
        $entry = count($activeLinks) === 1 ? ($entryById[(string) $activeLinks[0]->journal_entry_id] ?? null) : null;
        $balanced = $entry && self::cents((string) $entry->total_debit) > 0
            && self::cents((string) $entry->total_debit) === self::cents((string) $entry->total_credit);
        $actualGl = $entry && $entry->status === 'POSTED' && $gp && $gp->status === 'POSTED'
            && $gp->company_code === $event->company_code && !$outletMismatch && !$eventOutletMismatch && $event->status === 'POSTED'
            && $balanced ? 'POSTED_CONFIRMED' : 'NOT_POSTED';
        $gpStatus = $gp ? (string) $gp->status : ($gpId !== '' ? 'BROKEN_LINK' : 'NOT_CREATED');
        if (($event->stage !== 'PO_COMMITMENT' && $gpId === '' && in_array($event->status, ['DRAFT','POSTED'], true))
            || ($event->stage === 'PO_COMMITMENT' && $gpId !== '')
            || ($event->status === 'POSTED' && $actualGl !== 'POSTED_CONFIRMED')
            || ($event->status === 'DRAFT' && $gpStatus !== 'DRAFT')
            || $gpCompanyMismatch
            || $outletMismatch
            || $eventOutletMismatch
            || ($entry && $entry->company_code !== $event->company_code)) {
            $gpStatus = 'RECONCILE_I14_GP_GL';
        }
        $scopeMismatch = $outletMismatch || $eventOutletMismatch || $gpCompanyMismatch;
        return ['event_status' => (string) $event->status, 'gp_status' => $gpStatus,
            'gl_status' => $actualGl, 'general_posting_id' => $scopeMismatch ? null : ($gpId !== '' ? $gpId : null),
            'posting_no' => $scopeMismatch ? null : $gp?->posting_no, 'journal_no' => $actualGl === 'POSTED_CONFIRMED'
                ? (string) $activeLinks[0]->journal_no : null];
    }

    public function list(Request $request, string $company, int $perPage, ?string $exactRequest = null): array
    {
        self::assertBackoffice($request);
        if (!in_array($company, ['BKJB', 'MDMF', 'APB'], true) || $perPage < 10 || $perPage > 100) {
            throw new InvalidArgumentException('Company/per_page di luar kontrak I07.');
        }
        self::verifySchema();

        // I25 is the authority for visibility: matrix + authorized outlet + active PT.
        $source = $this->commitments->list($request, $company, $perPage, $exactRequest);
        if (($source['contract'] ?? '') !== I25PoCommitmentReadService::CONTRACT
            || ($source['mode'] ?? '') !== 'READ_ONLY_NON_GL') {
            throw new InvalidArgumentException('Sumber I25 bukan kontrak PO non-ledger yang dikenal.');
        }
        $commitments = $source['items'] ?? [];
        if ($commitments === []) return $this->result($company, [], (bool) ($source['has_more'] ?? false), $perPage);
        $ids = array_values(array_unique(array_column($commitments, 'request_id')));
        $outlets = array_values(array_unique(array_filter(array_column($commitments, 'outlet_id'))));

        $disRows = self::rows('pur_v2_disbursements', 'request_id', $ids, $perPage + 1,
            ['request_id', 'purchase_order_id', 'company_code', 'status', 'amount', 'funding_treasury_account_id',
                'proof_sha256', 'proof_storage_path', 'bank_transfer_reference', 'release_event_id']);
        $disbursements = self::grouped($disRows, 'request_id');
        $eventRows = self::rows('finance_v11_i14_events', 'request_id', $ids, $perPage * 9 + 1,
            ['id','request_id','stage','status','company_code','outlet_id','amount','general_posting_id']);
        $events = self::grouped($eventRows, 'request_id');
        // ERP_RA_V1_I20B: only retrieve I20-B links after I25 Matrix/PT/outlet filtered requests.
        $i20bLinks = Schema::hasTable('erp_ra_i20b_po_accrual_links')
            ? self::rows('erp_ra_i20b_po_accrual_links', 'request_id', $ids, $perPage + 1,
                ['request_id','purchase_order_id','company_code','general_posting_id']) : [];
        $i20bByRequest = self::grouped($i20bLinks, 'request_id');
        // ERP_RA_V1_I20C: fetch only links for Matrix/PT-filtered I25 request IDs.
        $i20cLinks = Schema::hasTable('erp_ra_i20c_transfer_gp_links')
            ? self::rows('erp_ra_i20c_transfer_gp_links', 'request_id', $ids, $perPage + 1,
                ['request_id','disbursement_id','company_code','leg_code','general_posting_id']) : [];
        $i20cByRequest = self::grouped($i20cLinks, 'request_id');
        // ERP_RA_V1_I20D: I12 final GP links limited by I25 Matrix/PT-scoped $ids.
        $i20dLinks = Schema::hasTable('erp_ra_i20d_gp_links')
            ? self::rows('erp_ra_i20d_gp_links', 'request_id', $ids, $perPage * 4 + 1,
                ['request_id','company_code','leg_code','general_posting_id']) : [];
        $i20dByRequest = self::grouped($i20dLinks, 'request_id');
        $gpIds = array_values(array_unique(array_filter(array_map(
            static fn ($row): string => (string) $row->general_posting_id,
            array_merge($eventRows, $i20bLinks, $i20cLinks, $i20dLinks)))));
        $gpRows = self::rows('finance_general_postings', 'id', $gpIds, $perPage * 18 + 1,
            ['id','company_code','outlet_id','status','source_key','posting_no','reference_no']);
        $gpById = [];
        foreach ($gpRows as $gp) $gpById[(string) $gp->id] = $gp;
        $links = self::rows('finance_general_posting_journals', 'general_posting_id', $gpIds, $perPage * 12 + 1,
            ['general_posting_id','journal_entry_id','reversal_journal_id','journal_no']);
        $journalByGp = self::grouped($links, 'general_posting_id');
        // ERP_RA_V1_I20E: cancelled statuses only for PT-visible source-linked GP IDs.
        $i20eControls = Schema::hasTable('erp_ra_i20e_gp_controls')
            ? self::rows('erp_ra_i20e_gp_controls','general_posting_id',$gpIds, $perPage * 18 + 1,
                ['general_posting_id','company_code','request_id','control_status']) : [];
        $i20eControlByGp = [];
        foreach ($i20eControls as $row) $i20eControlByGp[(string) $row->general_posting_id] = $row;
        $entryIds = array_values(array_unique(array_map(static fn ($row): string => (string) $row->journal_entry_id, $links)));
        $entryRows = self::rows('finance_journal_entries', 'id', $entryIds, $perPage * 12 + 1,
            ['id','company_code','status','total_debit','total_credit']);
        $entryById = [];
        foreach ($entryRows as $entry) $entryById[(string) $entry->id] = $entry;

        $mapQuery = DB::table('finance_v11_i14_account_maps')->where('company_code', $company)
            ->where('is_active', true)->whereIn('role', ['ADVANCE_ASSET', 'BANK_CASH']);
        $mapQuery->where(static function ($q) use ($outlets): void {
            $q->whereNull('outlet_id');
            if ($outlets !== []) $q->orWhereIn('outlet_id', $outlets);
        });
        $maps = $mapQuery->limit(1001)->get(['role','outlet_id','treasury_account_id'])->all();
        if (count($maps) > 1000) throw new InvalidArgumentException('I07 READ_LIMIT_TRUNCATED: I14 CoA mappings.');

        // Supplementary GP rows may be legacy/unlinked. Never present them as I14 drafts.
        $refs = array_values(array_unique(array_filter(array_merge(
            array_map(static fn (array $row): string => (string) $row['request_number'], $commitments),
            array_map(static fn (object $row): string => (string) $row->bank_transfer_reference, $disRows),
        ))));
        $gpByRef = [];
        if ($refs !== []) {
            $referenceGp = DB::table('finance_general_postings')->where('company_code', $company)
                ->whereIn('reference_no', $refs)->whereIn('status', ['DRAFT','POSTED'])
                ->limit($perPage * 12 + 1)->get(['id','company_code','outlet_id','status','reference_no']);
            if ($referenceGp->count() > $perPage * 12) throw new InvalidArgumentException('I07 READ_LIMIT_TRUNCATED: GP references.');
            $gpByRef = self::grouped($referenceGp->all(), 'reference_no');
        }

        $items = [];
        foreach ($commitments as $c) {
            $id = (string) $c['request_id'];
            $warnings = array_values(array_unique((array) ($c['warnings'] ?? [])));
            $docs = $disbursements[$id] ?? [];
            if (count($docs) > 1) $warnings[] = 'DUPLICATE_DISBURSEMENT_ROWS';
            $dis = $docs[0] ?? null;
            $transfer = ['status' => $dis ? (string) $dis->status : 'NOT_RECORDED',
                'amount' => $dis ? (string) $dis->amount : null,
                'proof_metadata_present' => $dis && $dis->proof_sha256 && $dis->proof_storage_path
                    && $dis->release_event_id ? true : false,
                'proof_integrity' => $dis ? 'VERIFY_USING_I26_DETAIL' : 'NOT_AVAILABLE'];
            if ($dis && ((string) $dis->company_code !== $company
                || (string) $dis->purchase_order_id !== (string) $c['purchase_order_id'])) {
                $warnings[] = 'TRANSFER_PT_PO_MISMATCH';
            }
            if ((string) $c['request_status'] === 'FUNDS_RELEASED'
                && (!$dis || (string) $dis->status !== 'RELEASED')) $warnings[] = 'RELEASE_WITHOUT_DISBURSEMENT';
            if ($dis && (string) $dis->status === 'RELEASED'
                && self::cents((string) $dis->amount) !== self::cents((string) $c['amount'])) {
                $warnings[] = 'PO_TRANSFER_AMOUNT_MISMATCH';
            }
            $eventMap = [];
            $outlet = $c['outlet_id'] ? (string) $c['outlet_id'] : null;
            foreach ($events[$id] ?? [] as $evt) {
                if ((string) $evt->company_code !== $company) $warnings[] = 'I14_EVENT_CROSS_PT';
                if ((string) ($evt->outlet_id ?? '') !== (string) ($c['outlet_id'] ?? '')) $warnings[] = 'I14_EVENT_CROSS_OUTLET';
                if (isset($eventMap[(string) $evt->stage])) $warnings[] = 'DUPLICATE_I14_STAGE';
                $eventMap[(string) $evt->stage] = $evt;
            }
            $stages = [];
            foreach (['PO_COMMITMENT','ADVANCE','SHORTFALL_ADVANCE','SURPLUS_REFUND','REALIZATION'] as $stage) {
                $stageView = self::stageOf($eventMap[$stage] ?? null, $outlet, $gpById, $journalByGp, $entryById);
                $stageView['stage'] = $stage;
                $stageView['non_ledger'] = $stage === 'PO_COMMITMENT';
                $stageView['amount'] = isset($eventMap[$stage]) ? (string) $eventMap[$stage]->amount : null;
                if ($stageView['gp_status'] === 'RECONCILE_I14_GP_GL') $warnings[] = 'I14_GP_GL_DRIFT_' . $stage;
                $stages[] = $stageView;
            }
            // ERP_RA_V1_I20B: real PO accrual GP stage, never virtual PO commitment.
            $i20bForRequest = $i20bByRequest[$id] ?? [];
            if (count($i20bForRequest) > 1) $warnings[] = 'I20B_DUPLICATE_LINK';
            $i20bLink = count($i20bForRequest) === 1 ? $i20bForRequest[0] : null;
            $i20bGp = $i20bLink ? ($gpById[(string) $i20bLink->general_posting_id] ?? null) : null;
            $i20bMismatch = $i20bLink && (
                (string) $i20bLink->company_code !== $company
                || (string) $i20bLink->purchase_order_id !== (string) $c['purchase_order_id']
                || !$i20bGp || (string) $i20bGp->company_code !== $company
                || (string) ($i20bGp->outlet_id ?? '') !== (string) ($c['outlet_id'] ?? ''));
            if ($i20bMismatch) $warnings[] = 'I20B_GP_PT_OR_LINK_MISMATCH';
            $i20bStatus = !$i20bLink ? 'NOT_CREATED' : (
                $i20bMismatch || (string) $i20bGp->status !== 'DRAFT'
                    ? 'RECONCILE_I20B_GP_GL' : 'DRAFT');
            $stages[] = [
                'stage' => 'PO_ACCRUAL', 'non_ledger' => false,
                'event_status' => $i20bLink ? 'DRAFT_CREATED' : 'NOT_STAGED',
                'gp_status' => $i20bStatus, 'gl_status' => 'NOT_POSTED',
                'general_posting_id' => $i20bMismatch ? null : $i20bGp?->id,
                'posting_no' => $i20bMismatch ? null : $i20bGp?->posting_no,
                'journal_no' => null, 'amount' => (string) $c['amount'],
            ];
            // ERP_RA_V1_I20C: a real transfer draft, one bank credit; not an I14 duplicate.
            $i20cForRequest = $i20cByRequest[$id] ?? [];
            if (count($i20cForRequest) > 1) $warnings[] = 'I20C_DUPLICATE_TRANSFER_LINK';
            $i20cLink = count($i20cForRequest) === 1 ? $i20cForRequest[0] : null;
            $i20cGp = $i20cLink ? ($gpById[(string) $i20cLink->general_posting_id] ?? null) : null;
            $i20cMismatch = $i20cLink && (
                (string) $i20cLink->company_code !== $company
                || (string) $i20cLink->disbursement_id !== (string) ($dis?->id ?? '')
                || !$i20cGp || (string) $i20cGp->company_code !== $company
                || (string) ($i20cGp->outlet_id ?? '') !== (string) ($c['outlet_id'] ?? ''));
            if ($i20cMismatch) $warnings[] = 'I20C_GP_PT_OR_BANK_LINK_MISMATCH';
            $i20cStatus = !$i20cLink ? 'NOT_CREATED' : (
                $i20cMismatch || (string) $i20cGp->status !== 'DRAFT'
                    ? 'RECONCILE_I20C_GP_GL' : 'DRAFT');
            $stages[] = [
                'stage' => 'TRANSFER_PAYMENT', 'non_ledger' => false,
                'event_status' => $i20cLink ? 'DRAFT_CREATED' : 'NOT_STAGED',
                'gp_status' => $i20cStatus, 'gl_status' => 'NOT_POSTED',
                'leg_code' => $i20cLink?->leg_code,
                'general_posting_id' => $i20cMismatch ? null : $i20cGp?->id,
                'posting_no' => $i20cMismatch ? null : $i20cGp?->posting_no,
                'journal_no' => null, 'amount' => (string) $c['amount'],
            ];
            // ERP_RA_V1_I20D: existing, source-linked I12 adjustment/settlement GP stages.
            foreach (['ACCRUAL_ADJUSTMENT','SHORTFALL_ADVANCE','SURPLUS_RETURN','ADVANCE_CLEARING'] as $leg) {
                $matched = array_values(array_filter($i20dByRequest[$id] ?? [],
                    static fn ($row): bool => (string) $row->leg_code === $leg));
                if (count($matched) > 1) $warnings[] = 'I20D_DUPLICATE_'.$leg;
                $link = count($matched) === 1 ? $matched[0] : null;
                $pgp = $link ? ($gpById[(string) $link->general_posting_id] ?? null) : null;
                $mismatch = $link && ((string) $link->company_code !== $company
                    || !$pgp || (string) $pgp->company_code !== $company
                    || (string) ($pgp->outlet_id ?? '') !== (string) ($c['outlet_id'] ?? ''));
                if ($mismatch) $warnings[] = 'I20D_PT_GP_MISMATCH_'.$leg;
                $stages[] = [
                    'stage' => 'I20D_'.$leg, 'non_ledger' => false,
                    'event_status' => $link ? 'DRAFT_CREATED' : 'NOT_STAGED',
                    'gp_status' => !$link ? 'NOT_CREATED' : ($mismatch || (string) $pgp->status !== 'DRAFT' ? 'RECONCILE_I20D_GP' : 'DRAFT'),
                    'gl_status' => 'NOT_POSTED',
                    'general_posting_id' => $mismatch ? null : $pgp?->id,
                    'posting_no' => $mismatch ? null : $pgp?->posting_no,
                    'journal_no' => null, 'amount' => null,
                ];
            }
            // ERP_RA_V1_I20F: actual GP/GL reader, not an inferred POSTED label.
            foreach ($stages as &$postedStage) {
                $legName = (string) ($postedStage['stage'] ?? '');
                if (!in_array($legName, ['PO_ACCRUAL','TRANSFER_PAYMENT'], true) && !str_starts_with($legName, 'I20D_')) continue;
                $postingId = (string) ($postedStage['general_posting_id'] ?? '');
                $gp = $gpById[$postingId] ?? null;
                if (!$gp || (string) $gp->status !== 'POSTED') continue;
                $active = array_values(array_filter($journalByGp[$postingId] ?? [],
                    static fn ($link): bool => $link->reversal_journal_id === null));
                $entry = count($active) === 1 ? ($entryById[(string) $active[0]->journal_entry_id] ?? null) : null;
                $valid = count($active) === 1 && $entry && (string) $entry->status === 'POSTED'
                    && (string) $entry->company_code === $company
                    && (string) $gp->company_code === $company
                    && (string) ($gp->outlet_id ?? '') === (string) $outlet
                    && self::cents((string) $entry->total_debit) > 0
                    && self::cents((string) $entry->total_debit) === self::cents((string) $entry->total_credit);
                $postedStage['gp_status'] = $valid ? 'POSTED' : 'RECONCILE_I20F_GL';
                $postedStage['gl_status'] = $valid ? 'POSTED_CONFIRMED' : 'RECONCILE_I20F_GL';
                $postedStage['journal_no'] = $valid ? (string) $active[0]->journal_no : null;
                if (!$valid) $warnings[] = 'I20F_GL_DRIFT_'.$legName;
            }
            unset($postedStage);
            // ERP_RA_V1_I20E: a cancelled draft is never reported as ready to POST.
            foreach ($stages as &$postingStage) {
                $controlGpId = (string) ($postingStage['general_posting_id'] ?? '');
                $control = $i20eControlByGp[$controlGpId] ?? null;
                if ($control && (string) $control->request_id === $id
                    && (string) $control->company_code === $company
                    && (string) $control->control_status === 'CANCELLED'
                    && (string) ($postingStage['gp_status'] ?? '') === 'DRAFT') {
                    $postingStage['gp_status'] = 'CANCELLED';
                }
            }
            unset($postingStage);
            $mapping = ['ADVANCE_ASSET' => self::mappingState($maps,'ADVANCE_ASSET',$outlet),
                'BANK_CASH' => $dis ? self::mappingState($maps,'BANK_CASH',$outlet,
                    (string) $dis->funding_treasury_account_id) : 'AWAIT_TRANSFER_BANK_CHOICE'];
            if ($dis && (string) $dis->status === 'RELEASED') {
                foreach ($mapping as $role => $state) {
                    if ($state !== 'PRESENT_NEEDS_I26_COA_VERIFICATION') $warnings[] = 'I14_' . $role . '_' . $state;
                }
            }

            $refsForThis = array_values(array_unique(array_filter([(string) $c['request_number'],
                (string) ($dis?->bank_transfer_reference ?? '')])));
            $unlinked = [];
            foreach ($refsForThis as $ref) foreach ($gpByRef[$ref] ?? [] as $gp) {
                if ((string) ($gp->outlet_id ?? '') === (string) ($c['outlet_id'] ?? '')
                    && !isset($gpById[(string) $gp->id])) {
                    $unlinked[(string) $gp->id] = ['status' => (string) $gp->status,
                        'linked_to_i14' => false];
                }
            }
            if ($unlinked !== []) $warnings[] = 'GP_REFERENCE_UNLINKED_REQUIRES_RECONCILIATION';
            $advance = $stages[1];
            $next = $c['po_status'] === 'ISSUED' ? 'TRANSFER_I09_FINANCE_REVIEWER'
                : ($advance['event_status'] === 'NOT_STAGED' ? 'AUDIT_I24_I26_THEN_DRAFT_ADVANCE'
                    : ($advance['gp_status'] === 'DRAFT' ? 'REVIEW_GENERAL_POSTING_DRAFT'
                        : ($advance['gl_status'] === 'POSTED_CONFIRMED' ? 'AWAIT_REALIZATION_OR_SETTLEMENT' : 'RECONCILE_GP_GL')));
            $items[] = [
                'request_id' => $id, 'request_number' => (string) $c['request_number'],
                'purchase_order_id' => (string) $c['purchase_order_id'],
                'order_number' => (string) $c['order_number'],
                // ERP-FZ04:I07-ISSUED-DATE — from the authorized I25 PO projection.
                'issued_at' => (string) ($c['issued_at'] ?? ''),
                'company_code' => $company, 'outlet_id' => $c['outlet_id'],
                'category_code' => (string) $c['category_code'], 'source_chamber' => (string) $c['source_chamber'],
                'request_status' => (string) $c['request_status'], 'po_status' => (string) $c['po_status'],
                'po_amount' => (string) $c['amount'],
                'po_commitment' => ['type' => 'NON_LEDGER_VIRTUAL', 'amount' => (string) $c['amount'],
                    'provisional_ap_amount' => $c['provisional_ap_amount'],
                    'i14_status' => $stages[0]['event_status'], 'gp_created_by_po' => false],
                'transfer' => $transfer, 'mapping' => $mapping, 'stages' => $stages,
                'unlinked_gp_reference' => array_values($unlinked),
                'warnings' => array_values(array_unique($warnings)), 'next_action' => $next,
                'policy_gate' => 'I06_PO_ACCRUAL_NOT_APPROVED',
            ];
        }
        return $this->result($company, $items, (bool) ($source['has_more'] ?? false), $perPage);
    }

    private function result(string $company, array $items, bool $hasMore, int $limit): array
    {
        return ['contract' => self::CONTRACT, 'mode' => 'READ_ONLY_LEDGER_PARITY',
            'company_code' => $company, 'items' => $items, 'has_more' => $hasMore,
            'limit' => $limit, 'policy_gate' => 'I06_PO_ACCRUAL_NOT_APPROVED',
            'counts' => [
                'visible_requests' => count($items),
                'funds_released' => count(array_filter($items, static fn (array $r): bool => $r['request_status'] === 'FUNDS_RELEASED')),
                'advance_draft' => count(array_filter($items, static fn (array $r): bool => $r['stages'][1]['gp_status'] === 'DRAFT')),
                'advance_gl_posted' => count(array_filter($items, static fn (array $r): bool => $r['stages'][1]['gl_status'] === 'POSTED_CONFIRMED')),
            ],
            'database_writes' => 0, 'gp_drafts_created' => 0,
            'note' => 'PO commitment non-GL, bank release source evidence, I14 event, GP DRAFT, dan GL POSTED adalah status berbeda. I07 tidak membuat dua posting accrual PO.',
        ];
    }
}
