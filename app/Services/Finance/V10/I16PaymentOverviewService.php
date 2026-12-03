<?php

namespace App\Services\Finance\V10;

use App\Support\FinanceOutletFilter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** ERP V10 I16: read-only payment column identity, PT scope, and reconciliation. */
final class I16PaymentOverviewService
{
    private const LEGACY = [
        'cash' => 'Tunai', 'qris_bca' => 'Qris BCA', 'edc_bca' => 'EDC BCA',
        'tf_bca' => 'TF BCA', 'qris_bri' => 'Qris BRI', 'edc_bri' => 'EDC BRI',
        'tf_bri' => 'TF BRI', 'gofood' => 'Gofood', 'grabfood' => 'Grabfood',
        'debit_card' => 'Debit/Card',
    ];

    public static function bucketKey(string $name, string $type): string
    {
        $n = self::canonical($name);
        $t = self::canonical(\App\Support\CanonicalPaymentC02::type($type, null, $name));
        $known = match ($n) {
            'cash', 'tunai' => 'cash', 'qris bca' => 'qris_bca', 'edc bca' => 'edc_bca',
            'tf bca', 'transfer bca' => 'tf_bca', 'qris bri' => 'qris_bri',
            'edc bri' => 'edc_bri', 'tf bri', 'transfer bri' => 'tf_bri',
            'gofood' => 'gofood', 'grabfood' => 'grabfood',
            'debit/card', 'debit card', 'debit', 'card' => 'debit_card',
            default => null,
        };
        if ($known !== null && ($known === 'cash' ? $t === 'cash' : $t !== 'cash')) return $known;
        if ($n === '' && $t === 'cash') return 'cash';
        // Never group all cash/card/QRIS providers merely because their TYPE matches.
        return 'pm_' . substr(sha1($n . '|' . $t), 0, 12);
    }

    private static function canonical(string $value): string
    {
                $normalized = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
        return function_exists('mb_strtolower') ? mb_strtolower($normalized) : strtolower($normalized);
    }

    /** Revision is part of the report cache key: master/pivot/PT changes are visible immediately. */
    public function catalogRevision(): string
    {
        $parts = [];
        foreach ([
            'payment_methods' => ['id', 'name', 'type', 'is_active', 'deleted_at', 'updated_at'],
            'outlet_payment_method' => ['outlet_id', 'payment_method_id', 'is_active', 'updated_at'],
            'finance_outlet_company_mappings' => ['outlet_id', 'company_code', 'is_active', 'effective_from', 'effective_to', 'updated_at'],
        ] as $table => $columns) {
            if (!Schema::hasTable($table)) { $parts[] = $table . ':missing'; continue; }
            $existing = Schema::getColumnListing($table);
            $available = array_values(array_intersect($columns, $existing));
            $sort = in_array('id', $available, true) ? 'id' : ($available[0] ?? null);
            $query = DB::table($table)->select($available);
            if ($sort !== null) $query->orderBy($sort);
            // Bounded catalog tables (not transaction tables). No report-day N+1 queries.
            foreach ($query->cursor() as $row) $parts[] = $table . ':' . json_encode((array)$row, JSON_UNESCAPED_UNICODE);
        }
        return substr(hash('sha256', implode("\n", $parts)), 0, 24);
    }

    public function scope(?string $raw): array
    {
        $filter = trim((string)$raw);
        $original = FinanceOutletFilter::resolve($filter);
        if ($filter === '' || strtoupper($filter) === 'ALL') return $this->withCompanyOptions($original);
        if (preg_match('/^GROUP:PT_(BKJB|MDMF|APB)$/', $filter, $matches)) {
            if (! Schema::hasTable('finance_outlet_company_mappings')) {
                throw ValidationException::withMessages(['outlet_filter' => 'Mapping outlet → PT Finance tidak tersedia; filter PT diblokir.']);
            }
            $ids = DB::table('finance_outlet_company_mappings as m')
                ->join('outlets as o', 'o.id', '=', 'm.outlet_id')
                ->where('o.type', 'outlet')->where('m.is_active', true)
                ->where('m.company_code', $matches[1])
                ->where(function ($q) { $q->whereNull('m.effective_from')->orWhereDate('m.effective_from', '<=', now()->toDateString()); })
                ->where(function ($q) { $q->whereNull('m.effective_to')->orWhereDate('m.effective_to', '>=', now()->toDateString()); })
                ->pluck('o.id')->map(fn ($id) => (string)$id)->values()->all();
            $original['value'] = $filter;
            $original['label'] = 'PT. ' . $matches[1];
            $original['outlet_ids'] = $ids;
            return $this->withCompanyOptions($original);
        }
        $original = $this->withCompanyOptions($original);
        if ((string)($original['value'] ?? '') !== $filter) {
            // FinanceOutletFilter legacy falls back to ALL for unknown identifiers. Fail closed.
            throw ValidationException::withMessages(['outlet_filter' => 'Filter outlet tidak dikenali.']);
        }
        return $original;
    }

    private function withCompanyOptions(array $filter): array
    {
        $options = $filter['options'] ?? [];
        if (! collect($options)->contains(fn ($o) => ($o['value'] ?? '') === 'GROUP:PT_APB')) {
            array_splice($options, 3, 0, [[ 'value' => 'GROUP:PT_APB', 'label' => 'PT. APB', 'kind' => 'group' ]]);
        }
        $filter['options'] = $options;
        return $filter;
    }

    public function columns(iterable $payments = [], array $outletIds = []): array
    {
        $columns = [];
        foreach (self::LEGACY as $key => $label) $columns[$key] = ['key' => $key, 'label' => $label];
        if ($outletIds !== [] && Schema::hasTable('outlet_payment_method')) {
            $master = DB::table('payment_methods as pm')
                ->join('outlet_payment_method as opm', 'opm.payment_method_id', '=', 'pm.id')
                ->whereIn('opm.outlet_id', $outletIds)
                ->where('pm.is_active', true)->where('opm.is_active', true)
                ->whereNull('pm.deleted_at')
                ->orderBy('pm.sort_order')->orderBy('pm.name')
                ->distinct()->get(['pm.name', 'pm.type', 'pm.sort_order']);
        } else {
            $master = collect();
        }
        foreach ([$master, collect($payments)] as $rows) {
            foreach ($rows as $row) {
                $name = trim((string)($row->payment_method_name ?? $row->name ?? ''));
                $type = trim((string)($row->payment_method_type ?? $row->type ?? ''));
                $key = self::bucketKey($name, $type);
                if (!isset($columns[$key])) $columns[$key] = [
                    'key' => $key,
                    'label' => $name !== '' && $name !== '-' ? $name : ($type !== '' ? $type : 'Metode tidak dikenal'),
                ];
            }
        }
        return array_values($columns);
    }

    /** Pure arithmetic contract; reusable in tests without Laravel/database. */
    public static function reconciliation(
        int $unadjustedGrandTotal,
        int $voidTotal,
        int $paymentTotal,
        int $unmappedCount,
        bool $hasUnidentified,
        bool $ambiguousSplitVoid
    ): array {
        $expected = max(0, $unadjustedGrandTotal - $voidTotal);
        $difference = $paymentTotal - $expected;
        $status = $hasUnidentified || $unmappedCount > 0 || $ambiguousSplitVoid
            ? 'unverified' : (abs($difference) <= 1 ? 'verified' : 'mismatch');
        return [
            'status' => $status,
            'payment_total' => $paymentTotal,
            'expected_collected' => $expected,
            'difference' => $difference,
            'void_adjustment' => $voidTotal,
            'unmapped_outlet_count' => $unmappedCount,
            'unidentified_payment' => $hasUnidentified,
            'ambiguous_split_void' => $ambiguousSplitVoid,
            'basis' => 'report_daily grand_sales minus approved void collected; compare net payment breakdown',
        ];
    }

    public function annotate(array $payload, int $unadjustedGrandTotal, array $adjustments, array $outletIds): array
    {
        $voidTotal = array_sum(array_map(fn ($a) => (int)($a['total_collected'] ?? 0), $adjustments));
        $actual = array_sum(array_map(fn ($p) => (int)($p['amount'] ?? 0), $payload['payment_method_totals'] ?? []));
        $companyByOutlet = [];
        if ($outletIds !== [] && Schema::hasTable('finance_outlet_company_mappings')) {
            $records = DB::table('finance_outlet_company_mappings')
                ->whereIn('outlet_id', $outletIds)->where('is_active', true)
                ->where(function ($q) { $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', now()->toDateString()); })
                ->where(function ($q) { $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', now()->toDateString()); })
                ->get(['outlet_id', 'company_code']);
            foreach ($records as $r) $companyByOutlet[(string)$r->outlet_id] = strtoupper((string)$r->company_code);
        }
        $unmapped = [];
        foreach ($payload['items'] ?? [] as &$item) {
            $id = (string)($item['outlet_id'] ?? '');
            $item['company_code'] = $companyByOutlet[$id] ?? null;
            if ($item['company_code'] === null) $unmapped[] = $id;
        }
        unset($item);
        $ambiguousSplitVoid = collect($adjustments)->contains(fn ($item) => !empty($item['ambiguous_split_void']));
        $hasUnidentified = false;
        foreach ($payload['filter_options']['payment_method_columns'] ?? [] as $c) {
            if (($c['label'] ?? '') === 'Metode tidak dikenal') $hasUnidentified = true;
        }
        $payload['meta']['i16_reconciliation'] = self::reconciliation(
            $unadjustedGrandTotal, $voidTotal, $actual, count($unmapped), $hasUnidentified, $ambiguousSplitVoid
        );
        return $payload;
    }
}
