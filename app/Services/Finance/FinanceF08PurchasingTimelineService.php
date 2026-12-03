<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * P01-P10 finance history. READ ONLY: a PO, funding intent or a posting intent
 * must never be projected as a journal. Only an actual linked GP has GP status.
 */
final class FinanceF08PurchasingTimelineService
{
    private const REQUIRED = [
        'pur_v2_requests', 'pur_v2_request_events', 'pur_v2_purchase_orders',
        'pur_v2_disbursements', 'pur_v2_i12_completions', 'pur_v2_i12_posting_intents',
        'erp_ra_i20b_po_accrual_links', 'erp_ra_i20c_transfer_gp_links',
        'erp_ra_i20d_gp_links', 'finance_general_postings',
        'finance_f03_gp_v11_draft_lines', 'finance_v11_i14_events',
    ];

    private const LEG_LABELS = [
        'PO_ACCRUAL' => 'Akrual PO (beban/aset · utang)',
        'TRANSFER_PAYMENT' => 'Transfer (uang muka · bank)',
        'ACCRUAL_ADJUSTMENT' => 'Penyesuaian realisasi',
        'SHORTFALL_ADVANCE' => 'Kekurangan dana',
        'SURPLUS_RETURN' => 'Pengembalian kelebihan dana',
        'ADVANCE_CLEARING' => 'Penyelesaian uang muka',
    ];

    private function ready(): void
    {
        foreach (self::REQUIRED as $table) {
            if (!Schema::hasTable($table)) {
                throw new InvalidArgumentException("F08 membutuhkan tabel {$table}; periksa migration P01–P10/F03.");
            }
        }
    }

    private static function exactMoney(mixed $value): int
    {
        $text = trim((string) $value);
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $text)) {
            throw new InvalidArgumentException('Nominal finansial di luar format dua desimal.');
        }
        [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '');
        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0', STR_PAD_RIGHT);
    }

    /** Read-only across PT, protected by finance.purchasing_posting.view route. */
    public function index(array $filters): array
    {
        $this->ready();
        $base = DB::table('pur_v2_requests as r')
            ->leftJoin('pur_v2_purchase_orders as p', 'p.request_id', '=', 'r.id')
            ->leftJoin('outlets as o', 'o.id', '=', 'r.outlet_id')
            ->whereIn('r.mode', ['PENGAJUAN', 'REIMBURSE'])
            ->when($filters['company_code'] ?? null, fn ($q, $v) => $q->where('r.company_code', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('r.status', $v))
            ->when($filters['search'] ?? null, static function ($q, $term): void {
                $q->where(static fn ($inner) => $inner->where('r.request_number', 'like', '%'.$term.'%')
                    ->orWhere('p.order_number', 'like', '%'.$term.'%')
                    ->orWhere('r.id', $term));
            });
        $rows = $base->orderByDesc('r.created_at')->orderByDesc('r.id')->limit(101)
            ->get(['r.id', 'r.request_number', 'r.mode', 'r.category_code', 'r.company_code',
                'r.outlet_id', 'r.status', 'r.source_chamber', 'r.requester_name_snapshot',
                'r.created_at', 'p.id as purchase_order_id', 'p.order_number', 'p.status as po_status',
                'p.estimated_total', 'p.issued_at', 'o.name as outlet_name']);
        $hasMore = $rows->count() > 100;
        $rows = $rows->take(100);
        $ids = $rows->pluck('id')->all();
        if (!$ids) return ['items' => [], 'count' => 0, 'has_more' => false,
            'database_writes' => 0, 'gl_posted' => false];

        $events = DB::table('pur_v2_request_events')->whereIn('request_id', $ids)
            ->orderBy('request_id')->orderBy('sequence_no')->limit(2001)
            ->get(['id', 'request_id', 'sequence_no', 'action_code', 'to_status', 'occurred_at']);
        if ($events->count() > 2000) throw new InvalidArgumentException('Terlalu banyak event. Gunakan filter nomor dokumen.');
        $eventMap = $events->groupBy('request_id');

        $pos = DB::table('pur_v2_disbursements')->whereIn('request_id', $ids)
            ->get(['id','request_id','company_code','purchase_order_id','status','amount',
                'funding_treasury_account_id','bank_transfer_reference','proof_sha256','proof_storage_path',
                'release_event_id','transferred_on'])->groupBy('request_id');
        $completions = DB::table('pur_v2_i12_completions')->whereIn('request_id', $ids)
            ->get(['request_id','company_code','status','actual_total','classification','completed_on',
                'evidence_sha256'])->groupBy('request_id');
        $intents = DB::table('pur_v2_i12_posting_intents')->whereIn('request_id', $ids)
            ->get(['request_id','company_code','leg_code','status','amount','general_posting_id','source_key'])
            ->groupBy('request_id');

        $b = DB::table('erp_ra_i20b_po_accrual_links')->whereIn('request_id', $ids)
            ->get(['request_id','company_code','purchase_order_id','general_posting_id','source_fingerprint'])
            ->groupBy('request_id');
        $c = DB::table('erp_ra_i20c_transfer_gp_links')->whereIn('request_id', $ids)
            ->get(['request_id','company_code','disbursement_id','general_posting_id','leg_code',
                'treasury_account_id','bank_reference_sha256','proof_sha256'])
            ->groupBy('request_id');
        $d = DB::table('erp_ra_i20d_gp_links')->whereIn('request_id', $ids)
            ->get(['request_id','company_code','leg_code','general_posting_id','source_event_id'])
            ->groupBy('request_id');
        $domain = DB::table('finance_v11_i14_events')->whereIn('request_id', $ids)->limit(1501)
            ->get(['request_id','company_code','stage','status','general_posting_id','amount']);
        if ($domain->count() > 1500) throw new InvalidArgumentException('Event I14 terlalu banyak untuk satu halaman.');
        $domainMap = $domain->groupBy('request_id');

        $linkedGpIds = [];
        foreach ([$b, $c, $d, $intents, $domainMap] as $table) {
            foreach ($table as $list) foreach ($list as $link) {
                if ($link->general_posting_id) $linkedGpIds[] = (string) $link->general_posting_id;
            }
        }
        $linkedGpIds = array_values(array_unique($linkedGpIds));
        $gps = $linkedGpIds ? DB::table('finance_general_postings')
            ->whereIn('id', $linkedGpIds)->get(['id','company_code','outlet_id','source_code',
                'status','posting_no','posting_version','metadata','amount'])->keyBy('id') : collect();

        $result = [];
        foreach ($rows as $r) {
            $rid = (string) $r->id;
            $warnings = [];
            $transferList = $pos->get($rid, collect());
            $transfer = $transferList->first();
            if ($transferList->count() > 1) $warnings[] = 'DUPLICATE_TRANSFER';
            if ($transfer && ((string) $transfer->company_code !== (string) $r->company_code
                || (string) $transfer->purchase_order_id !== (string) $r->purchase_order_id)) {
                $warnings[] = 'TRANSFER_SOURCE_SCOPE_MISMATCH';
            }
            $completeList = $completions->get($rid, collect());
            $completion = $completeList->first();
            if ($completeList->count() > 1) $warnings[] = 'DUPLICATE_COMPLETION';
            if ($completion && (string) $completion->company_code !== (string) $r->company_code) {
                $warnings[] = 'COMPLETION_CROSS_PT';
            }

            $stages = [];
            foreach ([['PO_ACCRUAL', $b->get($rid, collect())],
                ['TRANSFER_PAYMENT', $c->get($rid, collect())]] as [$stage, $links]) {
                $link = $links->first();
                if ($links->count() > 1) $warnings[] = 'DUPLICATE_'.$stage;
                $stages[] = $this->stage($stage, $link, $r, $gps, $warnings);
                if ($link && $stage === 'PO_ACCRUAL' && (string) $link->purchase_order_id !== (string) $r->purchase_order_id)
                    $warnings[] = 'PO_ACCRUAL_SOURCE_MISMATCH';
                if ($link && $stage === 'TRANSFER_PAYMENT' && (string) $link->disbursement_id !== (string) ($transfer?->id ?? ''))
                    $warnings[] = 'TRANSFER_PAYMENT_SOURCE_MISMATCH';
            }
            $byLeg = $d->get($rid, collect())->groupBy('leg_code');
            foreach (['ACCRUAL_ADJUSTMENT','SHORTFALL_ADVANCE','SURPLUS_RETURN','ADVANCE_CLEARING'] as $leg) {
                $links = $byLeg->get($leg, collect());
                if ($links->count() > 1) $warnings[] = 'DUPLICATE_'.$leg;
                $stages[] = $this->stage($leg, $links->first(), $r, $gps, $warnings);
            }
            $intentRows = [];
            foreach ($intents->get($rid, collect()) as $intent) {
                if ((string) $intent->company_code !== (string) $r->company_code) $warnings[] = 'INTENT_CROSS_PT';
                $intentRows[] = ['leg' => $intent->leg_code, 'status' => $intent->status,
                    'amount' => $intent->amount,
                    'gp_id' => $intent->general_posting_id, 'source_key' => $intent->source_key];
            }
            $domainRows = [];
            foreach ($domainMap->get($rid, collect()) as $evt) {
                if ((string) $evt->company_code !== (string) $r->company_code) $warnings[] = 'I14_CROSS_PT';
                $domainRows[] = ['stage' => $evt->stage, 'status' => $evt->status,
                    'amount' => $evt->amount, 'gp_id' => $evt->general_posting_id];
            }
            $history = $eventMap->get($rid, collect())->map(static fn ($evt) => [
                'sequence_no' => (int) $evt->sequence_no, 'action_code' => $evt->action_code,
                'to_status' => $evt->to_status, 'occurred_at' => $evt->occurred_at,
            ])->all();
            $result[] = [...(array) $r,
                'transfer' => $transfer ? ['status' => $transfer->status, 'amount' => $transfer->amount,
                    'transferred_on' => $transfer->transferred_on,
                    'bank_reference' => $transfer->bank_transfer_reference,
                    'evidence_present' => (bool) ($transfer->proof_sha256 && $transfer->proof_storage_path
                        && $transfer->release_event_id)] : null,
                'realization' => $completion ? ['status' => $completion->status,
                    'actual_total' => $completion->actual_total, 'classification' => $completion->classification,
                    'completed_on' => $completion->completed_on,
                    'evidence_present' => (bool) $completion->evidence_sha256] : null,
                'stages' => $stages, 'posting_intents' => $intentRows,
                'domain_events' => $domainRows, 'source_history' => $history,
                'warnings' => array_values(array_unique($warnings))];
        }
        return ['items' => $result, 'count' => count($result), 'has_more' => $hasMore,
            'database_writes' => 0, 'gl_posted' => false,
            'note' => 'PO dan transfer tanpa GP link tidak dianggap DRAFT/POSTED. Pembuatan GP tetap dilakukan melalui pipeline P01-P10/I20 yang sudah ada.'];
    }

    private function stage(string $leg, ?object $link, object $r, $gps, array &$warnings): array
    {
        $base = ['stage' => $leg, 'label' => self::LEG_LABELS[$leg],
            'gp_status' => 'NOT_CREATED', 'general_posting_id' => null,
            'posting_no' => null, 'posting_version' => null, 'source_code' => null,
            'snapshot_kind' => null];
        if (!$link) return $base;
        $gp = $gps->get((string) $link->general_posting_id);
        if (!$gp || (string) $link->company_code !== (string) $r->company_code
            || (string) $gp->company_code !== (string) $r->company_code
            || (string) ($gp->outlet_id ?? '') !== (string) ($r->outlet_id ?? '')) {
            $warnings[] = $leg.'_GP_LINK_OR_SCOPE_MISMATCH';
            return [...$base, 'gp_status' => 'NEEDS_RECONCILIATION'];
        }
        $meta = json_decode((string) ($gp->metadata ?? ''), true) ?: [];
        $identity = (string) ($meta['source_identity'] ?? '');
        $expected = match ($leg) {
            'PO_ACCRUAL' => 'ERP_RA_I20B:PO_ACCRUAL:'.(string) $link->purchase_order_id,
            'TRANSFER_PAYMENT' => 'ERP_RA_I20C:'.(string) $link->leg_code.':'.(string) $link->disbursement_id,
            default => 'ERP_RA_I20D:'.$leg.':'.(string) $r->id,
        };
        if ($identity !== $expected) {
            $warnings[] = $leg.'_SOURCE_IDENTITY_MISMATCH';
            return [...$base, 'gp_status' => 'NEEDS_RECONCILIATION'];
        }
        if ((string) ($meta['posting_mode'] ?? '') !== 'V11_NATIVE_SNAPSHOT') {
            $warnings[] = $leg.'_NOT_NATIVE_F03';
        }
        // GP status is displayed literally; a POSTED label is never proof of GL parity.
        return [...$base, 'gp_status' => (string) $gp->status,
            'general_posting_id' => (string) $gp->id, 'posting_no' => (string) $gp->posting_no,
            'posting_version' => (int) $gp->posting_version,
            'source_code' => (string) $gp->source_code,
            'snapshot_kind' => (string) ($meta['posting_mode'] ?? 'UNKNOWN')];
    }

    public function detail(string $id): array
    {
        $this->ready();
        $head = DB::table('pur_v2_requests')->where('id', $id)->first(['id','company_code']);
        if (!$head) throw new InvalidArgumentException('Pengajuan tidak ditemukan.');
        $index = $this->index(['company_code' => $head->company_code, 'search' => $id]);
        $row = collect($index['items'])->firstWhere('id', $id);
        if (!$row) throw new InvalidArgumentException('Pengajuan tidak ditemukan.');
        $gpIds = array_values(array_unique(array_filter(array_column($row['stages'], 'general_posting_id'))));
        $lines = $gpIds ? DB::table('finance_f03_gp_v11_draft_lines')
            ->whereIn('general_posting_id', $gpIds)->orderBy('general_posting_id')->orderBy('line_no')
            ->get(['general_posting_id','line_no','account_code','account_name','account_type',
                'normal_balance','debit','credit','description','snapshot_sha256'])->groupBy('general_posting_id') : collect();
        $details = [];
        foreach ($row['stages'] as $stage) {
            $gpId = (string) ($stage['general_posting_id'] ?? '');
            if (!$gpId) continue;
            $group = $lines->get($gpId, collect());
            $dr = 0; $cr = 0; $sha = [];
            foreach ($group as $line) {
                $dr += self::exactMoney($line->debit); $cr += self::exactMoney($line->credit);
                $sha[] = (string) $line->snapshot_sha256;
            }
            $details[$gpId] = ['lines' => $group->map(fn ($v) => (array) $v)->all(),
                'line_count' => $group->count(), 'balanced' => $dr > 0 && $dr === $cr,
                'frozen_hash_consistent' => count(array_unique($sha)) === 1 && count($sha) > 0,
                'snapshot_present' => $group->count() > 0];
        }
        return ['request' => $row, 'gp_details' => $details,
            'mode' => 'READ_ONLY', 'database_writes' => 0, 'gl_posted' => false];
    }
}
