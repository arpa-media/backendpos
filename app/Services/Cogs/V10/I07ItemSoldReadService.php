<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use App\Support\SaleStatuses;
use App\Support\TransactionDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Read-only: sale_items + PAID sales are the source for sold qty;
 * immutable posted cogs_sale_consumption_items are the source for SKU usage.
 * Missing, reversed and exception consumption never become fake zero-valued SKU usage.
 */
final class I07ItemSoldReadService
{
    public function outlets(?string $lockedId): array
    {
        return DB::table('outlets')->where('is_active', true)
            ->whereRaw('LOWER(COALESCE(type, ?)) = ?', ['outlet', 'outlet'])
            ->when($lockedId !== null, fn (Builder $q) => $q->where('id', $lockedId))
            ->orderBy('name')->get(['id', 'name', 'timezone'])
            ->map(static fn ($row) => ['id' => (string) $row->id, 'name' => (string) $row->name,
                'timezone' => TransactionDate::normalizeTimezone((string) ($row->timezone ?? ''), TransactionDate::appTimezone())])->all();
    }

    public function assertReady(): void
    {
        foreach (['sales', 'sale_items', 'cogs_sale_consumptions', 'cogs_sale_consumption_items',
            'cogs_v10_i06_outlet_rollouts', 'cogs_v10_i06_sale_item_selections'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException('I07 needs I06 migration: '.$table);
        }
    }

    /** Source of truth for sales numbers (including sales that failed COGS posting). */
    public function byProduct(string $outletId, string $day, string $timezone, int $page, int $perPage, string $search): array
    {
        $source = DB::table('sale_items as si')->join('sales as s', 's.id', '=', 'si.sale_id')
            ->where('s.outlet_id', $outletId)->where('si.outlet_id', $outletId)
            ->where('s.status', SaleStatuses::PAID)->whereNull('s.deleted_at')
            ->whereNull('si.voided_at')->where('si.qty', '>', 0);
        TransactionDate::applyExactBusinessDateScope($source, 's.created_at', $day, $day, $timezone, 's.sale_number');
        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $source->where(static function (Builder $q) use ($like): void {
                $q->where('si.product_name', 'like', $like)->orWhere('si.variant_name', 'like', $like);
            });
        }
        $source->select('si.id', 'si.sale_id', 'si.product_id', 'si.variant_id',
            'si.product_name', 'si.variant_name', 'si.note', 'si.qty');
        $grouped = []; $totals = ['sold_quantity' => 0, 'sale_item_lines' => 0, 'posted_qty' => 0,
            'exception_qty' => 0, 'unprocessed_qty' => 0, 'posted_cogs_value' => 0.0];
        $uniqueSales = [];
        $source->chunkById(350, function ($rows) use ($outletId, $day, &$grouped, &$totals, &$uniqueSales): void {
            $ids = $rows->pluck('id')->all();
            $events = DB::table('cogs_sale_consumptions')->where('outlet_id', $outletId)
                ->whereIn('sale_item_id', $ids)
                ->whereIn('movement_type', ['sale_consumption', 'exception'])
                ->get(['sale_item_id', 'movement_type', 'status', 'business_date', 'total_cost', 'metadata', 'exception_code'])
                ->groupBy('sale_item_id');
            $addons = DB::table('sale_item_addons')->whereIn('sale_item_id', $ids)
                ->get(['sale_item_id', 'addon_name', 'qty_per_item'])->groupBy('sale_item_id');
            foreach ($rows as $item) {
                $qty = (int) $item->qty;
                $uniqueSales[(string) $item->sale_id] = true;
                $status = I07ItemSoldGrouping::coverage($events->get($item->id, collect())->all(), $day);
                $legacy = $addons->get($item->id, collect())->map(static fn ($a) => [
                    'name' => (string) ($a->addon_name ?? ''), 'qty_per_item' => (int) ($a->qty_per_item ?? 1),
                ])->all();
                $modifier = I07ItemSoldGrouping::modifier($status['metadata'], $legacy, (string) ($item->note ?? ''));
                $key = hash('sha256', implode('|', [(string) $item->product_id, (string) $item->variant_id, $modifier['key']]));
                if (! isset($grouped[$key])) $grouped[$key] = [
                    'product_id' => (string) $item->product_id,
                    'variant_id' => (string) $item->variant_id,
                    'product_name' => (string) $item->product_name,
                    'variant_name' => (string) $item->variant_name,
                    'modifier' => $modifier['label'], 'modifier_evidence' => $modifier['evidence'],
                    'sold_quantity' => 0, 'sale_item_lines' => 0, 'posted_qty' => 0,
                    'exception_qty' => 0, 'unprocessed_qty' => 0, 'posted_cogs_value' => 0.0,
                    'exception_codes' => [],
                ];
                $g = &$grouped[$key];
                $g['sold_quantity'] += $qty;
                $g['sale_item_lines']++;
                $totals['sold_quantity'] += $qty;
                $totals['sale_item_lines']++;
                if ($status['status'] === 'posted') {
                    $g['posted_qty'] += $qty; $totals['posted_qty'] += $qty;
                    $cost = (float) $status['cost'];
                    $g['posted_cogs_value'] += $cost;
                    $totals['posted_cogs_value'] += $cost;
                } elseif (in_array($status['status'], ['exception', 'date_mismatch', 'reversed'], true)) {
                    $g['exception_qty'] += $qty; $totals['exception_qty'] += $qty;
                    $code = $status['exception_code'] ?? 'REVERSED';
                    $g['exception_codes'][$code] = true;
                } else {
                    $g['unprocessed_qty'] += $qty; $totals['unprocessed_qty'] += $qty;
                }
                unset($g);
            }
        }, 'si.id', 'id');
        $values = array_values($grouped);
        usort($values, static fn ($a, $b) => ($b['sold_quantity'] <=> $a['sold_quantity'])
            ?: strcmp($a['product_name'].'|'.$a['variant_name'].'|'.$a['modifier'], $b['product_name'].'|'.$b['variant_name'].'|'.$b['modifier']));
        $totalGroups = count($values);
        $pageRows = array_slice($values, ($page - 1) * $perPage, $perPage);
        foreach ($pageRows as &$g) {
            $g['posted_cogs_value'] = number_format($g['posted_cogs_value'], 2, '.', '');
            $g['exception_codes'] = array_keys($g['exception_codes']);
        } unset($g);
        return [
            'period' => ['business_date' => $day, 'timezone' => $timezone],
            'summary' => array_merge($totals, ['transactions' => count($uniqueSales),
                'posted_cogs_value' => number_format($totals['posted_cogs_value'], 2, '.', ''),
                'coverage_complete' => $totals['sold_quantity'] === $totals['posted_qty']]),
            'items' => $pageRows,
            'pagination' => ['current_page' => $page, 'per_page' => $perPage,
                'total' => $totalGroups, 'last_page' => max(1, (int) ceil($totalGroups / $perPage))],
            'source' => 'canonical_paid_sales_with_cogs_coverage',
        ];
    }

    /** Strictly posted, un-reversed ingredient snapshot; never derive SKU from today's recipe. */
    public function bySku(string $outletId, string $day, string $timezone, int $page, int $perPage, string $search): array
    {
        $query = DB::table('cogs_sale_consumption_items as ci')
            ->join('cogs_sale_consumptions as c', 'c.id', '=', 'ci.consumption_id')
            ->join('sale_items as si', 'si.id', '=', 'c.sale_item_id')
            ->join('sales as s', 's.id', '=', 'si.sale_id')
            ->where('c.outlet_id', $outletId)->where('s.outlet_id', $outletId)
            ->where('si.outlet_id', $outletId)->whereColumn('c.sale_id', 's.id')
            ->where('c.business_date', $day)
            ->where('c.movement_type', 'sale_consumption')->where('c.status', 'posted')
            ->where('s.status', SaleStatuses::PAID)->whereNull('s.deleted_at')
            ->whereNull('si.voided_at');
        TransactionDate::applyExactBusinessDateScope($query, 's.created_at', $day, $day, $timezone, 's.sale_number');
        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(static function (Builder $q) use ($like): void {
                $q->where('ci.sku_code_snapshot', 'like', $like)
                    ->orWhere('ci.sku_name_snapshot', 'like', $like);
            });
        }
        $total = (clone $query)->selectRaw('COALESCE(SUM(ci.quantity_base), 0) AS qty')
            ->selectRaw('COALESCE(SUM(ci.total_cost), 0) AS value')
            ->selectRaw('COUNT(DISTINCT c.sale_item_id) AS posted_item_lines')->first();
        $group = (clone $query)->select([
            'ci.sku_id', 'ci.sku_code_snapshot', 'ci.sku_name_snapshot',
            'ci.base_uom_code_snapshot', 'ci.base_uom_symbol_snapshot',
        ])->selectRaw('COALESCE(SUM(ci.quantity_base), 0) AS quantity_base')
            ->selectRaw('COALESCE(SUM(ci.total_cost), 0) AS total_cost')
            ->selectRaw('COUNT(DISTINCT c.sale_id) AS transaction_count')
            ->selectRaw('COUNT(DISTINCT c.sale_item_id) AS sale_item_count')
            ->groupBy('ci.sku_id', 'ci.sku_code_snapshot', 'ci.sku_name_snapshot',
                'ci.base_uom_code_snapshot', 'ci.base_uom_symbol_snapshot');
        $paginator = $group->orderBy('ci.sku_code_snapshot')->orderBy('ci.sku_id')
            ->paginate($perPage, ['*'], 'page', $page);
        return [
            'period' => ['business_date' => $day],
            'summary' => ['posted_ingredient_quantity_mixed_uom' => null,
                'posted_cogs_value' => number_format((float) ($total->value ?? 0), 2, '.', ''),
                'posted_item_lines' => (int) ($total->posted_item_lines ?? 0),
                'note' => 'SKU quantity must not be summed across different UOM; only the monetary total is comparable.'],
            'items' => collect($paginator->items())->map(static fn ($r) => [
                'sku_id' => (string) $r->sku_id,
                'sku_code' => (string) $r->sku_code_snapshot,
                'sku_name' => (string) $r->sku_name_snapshot,
                'base_uom_code' => (string) $r->base_uom_code_snapshot,
                'base_uom_symbol' => (string) $r->base_uom_symbol_snapshot,
                'quantity_base' => (string) $r->quantity_base,
                'total_cost' => (string) $r->total_cost,
                'transaction_count' => (int) $r->transaction_count,
                'sale_item_count' => (int) $r->sale_item_count,
            ])->all(),
            'pagination' => ['current_page' => $paginator->currentPage(), 'per_page' => $paginator->perPage(),
                'total' => $paginator->total(), 'last_page' => $paginator->lastPage()],
            'source' => 'posted_cogs_sale_consumption_item_snapshots_only',
        ];
    }

    public function exceptions(string $outletId, string $day, int $limit): array
    {
        return DB::table('cogs_sale_consumptions as c')
            ->where('c.outlet_id', $outletId)->where('c.business_date', $day)
            ->where('c.movement_type', 'exception')->where('c.status', 'open')
            ->orderByDesc('c.processed_at')->limit($limit)
            ->get(['c.id', 'c.sale_number_snapshot', 'c.product_name_snapshot', 'c.variant_name_snapshot',
                'c.sold_quantity', 'c.exception_code', 'c.exception_message'])
            ->map(static fn ($r) => [
                'id' => (string) $r->id, 'sale_number' => (string) ($r->sale_number_snapshot ?? ''),
                'product' => (string) ($r->product_name_snapshot ?? ''),
                'variant' => (string) ($r->variant_name_snapshot ?? ''),
                'sold_quantity' => (string) $r->sold_quantity, 'code' => (string) ($r->exception_code ?? ''),
                'message' => (string) ($r->exception_message ?? ''),
            ])->all();
    }
}
