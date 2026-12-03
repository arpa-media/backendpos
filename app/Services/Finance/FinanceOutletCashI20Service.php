<?php

namespace App\Services\Finance;

use App\Support\TransactionDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * I20 operational cash read model. This is NOT a General Posting journal.
 * An outlet's latest explicitly stored opening is the reconciliation anchor;
 * only posted top-ups and expenses from that business date onward are counted.
 */
final class FinanceOutletCashI20Service
{
    public const ENTRIES = 'finance_outlet_cash_entries_i20';
    public const REQUESTS = 'finance_petty_cash_balance_requests_i18';

    public function summaries(array $ids, ?string $requestedDate = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
        if (!$ids) return [];
        $outlets = DB::table('outlets')->whereIn('id', $ids)
            ->orderBy('name')->get(['id', 'code', 'name', 'timezone']);
        $groups = [];
        foreach ($outlets as $outlet) {
            $tz = TransactionDate::normalizeTimezone((string) ($outlet->timezone ?? ''), TransactionDate::appTimezone());
            $date = $requestedDate ?: TransactionDate::businessTodayDateString($tz);
            $groups[$date][] = $outlet;
        }
        $result = [];
        foreach ($groups as $date => $items) {
            $result = array_merge($result, $this->atDate($items, (string) $date));
        }
        return $result;
    }

    public function one(string $outletId, string $date): array
    {
        return $this->summaries([$outletId], $date)[0] ?? [
            'outlet_id' => $outletId, 'business_date' => $date, 'petty_cash_balance' => 0.0,
            'modal_amount' => 0.0, 'magic_amount' => 0.0, 'has_basis' => false,
            'has_modal_entry' => false, 'has_magic_entry' => false,
        ];
    }

    /** Daily top-ups are additive, and never counted as expense items or General Posting. */
    public function topupsForDate(string $outletId, string $date): array
    {
        if (!Schema::hasTable(self::ENTRIES)) return [];
        return DB::table(self::ENTRIES)->where('outlet_id', $outletId)
            ->where('business_date', $date)->where('entry_type', 'PETTY_CASH_TOPUP')
            ->orderBy('created_at')->orderBy('id')->get()
            ->map(fn ($r) => [
                'id' => (string) $r->id, 'amount' => (float) $r->amount,
                'note' => (string) $r->note, 'created_at' => (string) $r->created_at,
                'time_local' => substr((string) ($r->entry_time_local ?? ''), 0, 5),
                'request_id' => $r->request_id ? (string) $r->request_id : null,
            ])->all();
    }

    private function atDate(array $outlets, string $date): array
    {
        $ids = array_map(fn ($r) => (string) $r->id, $outlets);
        $latestQuery = DB::table('finance_expense_reports')
            ->whereIn('outlet_id', $ids)->where('business_date', '<=', $date)
            ->select('outlet_id')->selectRaw('MAX(business_date) as anchor_date')
            ->groupBy('outlet_id');
        $anchors = DB::table('finance_expense_reports as r')
            ->joinSub($latestQuery, 'a', fn ($j) => $j->on('r.outlet_id', '=', 'a.outlet_id')
                ->on('r.business_date', '=', 'a.anchor_date'))
            ->get(['r.outlet_id', 'r.business_date', 'r.opening_balance', 'r.opening_source'])
            ->keyBy('outlet_id');
        $expense = DB::table('finance_expense_reports as r')
            ->joinSub($latestQuery, 'a', fn ($j) => $j->on('r.outlet_id', '=', 'a.outlet_id'))
            ->join('finance_expense_report_items as i', 'i.report_id', '=', 'r.id')
            ->whereIn('r.outlet_id', $ids)->where('r.business_date', '<=', $date)
            ->whereColumn('r.business_date', '>=', 'a.anchor_date')
            ->select('r.outlet_id')->selectRaw('SUM(i.amount) as total')
            ->groupBy('r.outlet_id')->pluck('total', 'r.outlet_id');
        $positions = [];
        $topupTotals = collect();
        if (Schema::hasTable(self::ENTRIES)) {
            $topupTotals = DB::table(self::ENTRIES.' as e')
                ->leftJoinSub($latestQuery, 'a', fn ($j) => $j->on('e.outlet_id', '=', 'a.outlet_id'))
                ->whereIn('e.outlet_id', $ids)->where('e.business_date', '<=', $date)
                ->where('e.entry_type', 'PETTY_CASH_TOPUP')
                ->where(fn ($q) => $q->whereNull('a.anchor_date')
                    ->orWhereColumn('e.business_date', '>=', 'a.anchor_date'))
                ->select('e.outlet_id')->selectRaw('SUM(e.amount) as total')
                ->groupBy('e.outlet_id')->pluck('total', 'e.outlet_id');
            $positions = DB::table(self::ENTRIES)->whereIn('outlet_id', $ids)
                ->whereIn('entry_type', ['MODAL_SET', 'MAGIC_SET'])
                ->where('business_date', '<=', $date)
                ->orderByDesc('business_date')->orderByDesc('created_at')->orderByDesc('id')
                ->get(['outlet_id', 'entry_type', 'amount', 'business_date', 'id'])
                ->groupBy(fn ($r) => (string) $r->outlet_id)
                ->map(fn ($records) => $records->unique('entry_type')->keyBy('entry_type'));
        }
        $out = [];
        foreach ($outlets as $outlet) {
            $id = (string) $outlet->id;
            $anchor = $anchors->get($id);
            $add = round((float) ($topupTotals[$id] ?? 0), 2);
            $spent = round((float) ($expense[$id] ?? 0), 2);
            $opening = round((float) ($anchor->opening_balance ?? 0), 2);
            $modal = $positions[$id]['MODAL_SET'] ?? null;
            $magic = $positions[$id]['MAGIC_SET'] ?? null;
            $out[] = [
                'outlet_id' => $id, 'outlet_code' => (string) ($outlet->code ?? ''),
                'outlet_name' => (string) ($outlet->name ?? $id), 'business_date' => $date,
                'anchor_date' => $anchor ? (string) $anchor->business_date : null,
                'opening_source' => $anchor ? (string) $anchor->opening_source : null,
                'opening_balance' => $opening, 'petty_cash_topups' => $add,
                'petty_cash_expenses' => $spent,
                'petty_cash_balance' => round($opening + $add - $spent, 2),
                'modal_amount' => round((float) ($modal->amount ?? 0), 2),
                'magic_amount' => round((float) ($magic->amount ?? 0), 2),
                'has_basis' => (bool) $anchor || $add > 0,
                'has_modal_entry' => (bool) $modal,
                'has_magic_entry' => (bool) $magic,
                'modal_date' => $modal ? (string) $modal->business_date : null,
                'magic_date' => $magic ? (string) $magic->business_date : null,
            ];
        }
        return $out;
    }
}
