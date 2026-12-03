<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FZ09: bounded, read-only operational-to-General-Posting reconciliation.
 * This class deliberately never stages or posts an accounting entry.
 */
final class Fz09PettyCashOutstandingService
{
    public function topups(array $filters, array $allowedOutletIds): array
    {
        $empty = ['data' => [], 'limit' => 40, 'truncated' => false, 'ready' => false];
        foreach (['finance_outlet_cash_entries_i20', 'finance_petty_cash_balance_requests_i18',
            'finance_v11_i18_events', 'finance_general_postings', 'outlets'] as $table) {
            if (! Schema::hasTable($table)) return $empty;
        }

        $ids = array_values(array_unique(array_filter(array_map('strval', $allowedOutletIds))));
        if ($ids === []) return ['data' => [], 'limit' => 40, 'truncated' => false, 'ready' => true];
        $outlet = trim((string) ($filters['outlet_id'] ?? ''));
        if ($outlet !== '') {
            if (! in_array($outlet, $ids, true)) return $empty;
            $ids = [$outlet];
        }
        $from = (string) ($filters['date_from'] ?? now('Asia/Jakarta')->startOfMonth()->toDateString());
        $to = (string) ($filters['date_to'] ?? now('Asia/Jakarta')->toDateString());
        if ($from > $to) [$from, $to] = [$to, $from];

        // One bounded source query, one event query, one legacy-writer check.
        // Never join event rows into source rows: partial allocations must not multiply topups.
        $records = DB::table('finance_outlet_cash_entries_i20 as e')
            ->join('finance_petty_cash_balance_requests_i18 as r', 'r.id', '=', 'e.request_id')
            ->join('outlets as o', 'o.id', '=', 'e.outlet_id')
            ->whereIn('e.outlet_id', $ids)
            ->where('e.entry_type', 'PETTY_CASH_TOPUP')
            ->where('r.status', 'FULFILLED')
            ->whereBetween('e.business_date', [$from, $to])
            ->orderByDesc('e.business_date')->orderByDesc('e.created_at')
            ->limit(41)
            ->get(['e.id', 'e.request_id', 'e.outlet_id', 'e.company_code', 'e.business_date',
                'e.amount', 'e.journal_status', 'o.code as outlet_code', 'o.name as outlet_name']);
        $truncated = $records->count() > 40;
        $records = $records->take(40);
        $sourceIds = $records->pluck('id')->map(fn ($id) => (string) $id)->all();
        if ($sourceIds === []) return ['data' => [], 'limit' => 40, 'truncated' => false, 'ready' => true];

        $events = DB::table('finance_v11_i18_events')
            ->where('source_type', 'TOPUP')->whereIn('reference_id', $sourceIds)
            ->get(['reference_id', 'amount', 'status', 'general_posting_id', 'evidence_path'])
            ->groupBy('reference_id');
        $legacy = DB::table('finance_general_postings')
            ->where('source_code', 'PETTY_CASH_TOPUP')
            ->whereIn('source_identity', $sourceIds)
            ->pluck('source_identity')->map(fn ($id) => (string) $id)->flip();

        $data = $records->map(function ($row) use ($events, $legacy): array {
            $history = $events->get((string) $row->id, collect());
            $active = $history->filter(fn ($e) => in_array(strtoupper((string) $e->status), ['DRAFT', 'POSTED'], true));
            $totalCents = (int) round(((float) $row->amount) * 100);
            $allocatedCents = $active->sum(fn ($e) => (int) round(((float) $e->amount) * 100));
            $remainingCents = max(0, $totalCents - $allocatedCents);
            $hasLegacy = $legacy->has((string) $row->id)
                || ! in_array(strtoupper((string) $row->journal_status), ['', 'NOT_POSTED'], true);
            $posted = $active->contains(fn ($e) => strtoupper((string) $e->status) === 'POSTED');
            $draft = $active->contains(fn ($e) => strtoupper((string) $e->status) === 'DRAFT');
            $status = $hasLegacy ? 'LEGACY' : ($remainingCents > 0
                ? ($active->isEmpty() ? 'READY' : 'PARTIAL')
                : ($draft ? 'DRAFT' : ($posted ? 'POSTED' : 'READY')));

            return [
                'id' => (string) $row->id,
                'request_id' => (string) $row->request_id,
                'company_code' => strtoupper((string) $row->company_code),
                'outlet_id' => (string) $row->outlet_id,
                'outlet_label' => trim((string) $row->outlet_code.' · '.(string) $row->outlet_name, ' ·'),
                'business_date' => (string) $row->business_date,
                'amount' => $totalCents / 100,
                'allocated' => $allocatedCents / 100,
                'outstanding' => $remainingCents / 100,
                'status' => $status,
                'has_evidence' => $history->contains(fn ($e) => trim((string) $e->evidence_path) !== ''),
                'general_posting_id' => (string) ($active->last()?->general_posting_id ?? ''),
                'can_review' => ! $hasLegacy && $remainingCents > 0
                    && in_array(strtoupper((string) $row->company_code), ['BKJB', 'MDMF'], true),
            ];
        })->values()->all();

        return ['data' => $data, 'limit' => 40, 'truncated' => $truncated, 'ready' => true];
    }

    /** Existing I18 events reserve expense items even before GP is posted. */
    public function expenseEventStatuses(array $itemIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $itemIds))));
        if ($ids === [] || ! Schema::hasTable('finance_v11_i18_events')) return [];

        return DB::table('finance_v11_i18_events')
            ->where('source_type', 'EXPENSE')->whereIn('reference_id', $ids)
            ->orderByDesc('created_at')->get(['reference_id', 'status'])
            ->groupBy('reference_id')
            ->map(fn ($events) => strtoupper((string) $events->first()->status))
            ->all();
    }
}
