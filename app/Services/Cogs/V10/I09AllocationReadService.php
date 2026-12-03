<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Read-only HPP variance allocator. Uses I08 anchored source + original,
 * immutable consumption SKU lines. No recipe re-evaluation, stock update or GL.
 * Fails closed if source/recipient ledgers do not exactly reconcile.
 */
final class I09AllocationReadService
{
    private const MAX_SOURCE_LINES = 12000;

    public function __construct(private readonly I08VarianceReadService $variance) {}

    public function assertReady(): void
    {
        $this->variance->assertReady();
        foreach (['cogs_sale_consumption_items', 'cogs_sale_consumptions', 'sale_items', 'sales',
            'access_portals', 'access_menus'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException('I09 prerequisite missing: '.$table);
        }
    }

    public function outlets(?string $lockedId): array { return $this->variance->outlets($lockedId); }
    public function opnames(string $outletId, string $from, string $to): array { return $this->variance->opnames($outletId, $from, $to); }

    /** @return array<string,mixed> */
    public function preview(string $outletId, string $opnameId, int $page = 1, int $perPage = 30): array
    {
        $this->assertReady();
        $v = $this->variance->preview($outletId, $opnameId);
        [$end, $start] = $this->variance->anchored($outletId, $opnameId);
        $blockers = $v['warnings'];
        $opening = $start?->submitted_at
            ? CarbonImmutable::parse((string) $start->submitted_at, config('app.timezone', 'Asia/Jakarta')) : null;
        $closing = CarbonImmutable::parse((string) $end->submitted_at, config('app.timezone', 'Asia/Jakarta'));
        $lowerDate = $start?->opname_date?->toDateString();
        $closingDate = $end->opname_date->toDateString();
        $query = DB::table('cogs_sale_consumption_items as ci')
            ->join('cogs_sale_consumptions as c', 'c.id', '=', 'ci.consumption_id')
            ->leftJoin('sale_items as si', 'si.id', '=', 'c.sale_item_id')
            ->leftJoin('sales as s', 's.id', '=', 'c.sale_id')
            ->where('c.outlet_id', $outletId)->where('c.business_date', '<=', $closingDate)
            ->when($lowerDate !== null, fn ($q) => $q->where('c.business_date', '>=', $lowerDate))
            ->where(static function ($q): void {
                $q->where(static function ($q): void {
                    $q->where('c.movement_type', 'sale_consumption')
                        ->whereIn('c.status', ['posted', 'reversed']);
                })->orWhere(static function ($q): void {
                    $q->where('c.movement_type', 'sale_consumption_reversal')->where('c.status', 'posted');
                });
            })->orderBy('ci.id')
            ->limit(self::MAX_SOURCE_LINES + 1);
        $source = $query->get([
            'ci.id as line_id', 'ci.sku_id', 'ci.movement_quantity', 'ci.quantity_base',
            'ci.total_cost as line_cost', 'ci.sku_code_snapshot', 'ci.sku_name_snapshot',
            'c.id as consumption_id', 'c.sale_item_id', 'c.sale_id', 'c.recipe_id',
            'c.product_id', 'c.product_variant_id', 'c.metadata', 'c.movement_type',
            'c.status as consumption_status', 'c.business_date', 'c.processed_at',
            'c.created_at as consumption_created_at', 'c.sold_quantity',
            's.created_at as sale_created_at', 's.status as sale_status', 's.deleted_at as sale_deleted_at',
            's.outlet_id as sale_outlet_id',
            'si.outlet_id as item_outlet_id', 'si.voided_at', 'si.qty as sale_item_qty',
            'si.product_name', 'si.variant_name', 'si.note as sale_item_note',
        ]);
        if ($source->count() > self::MAX_SOURCE_LINES) $blockers[] = 'SOURCE_LINES_LIMIT_EXCEEDED';

        $allLines = []; $net = []; $recipients = []; $recipientKeys = []; $postedBySaleItem = [];
        // Legacy addon labels are only descriptive evidence, never translated to V10 modifier IDs.
        $legacyAddons = [];
        $addonSaleItemIds = $source->filter(static fn ($row) => $row->movement_type === 'sale_consumption' && $row->consumption_status === 'posted')
            ->pluck('sale_item_id')->filter()->unique()->values();
        if ($addonSaleItemIds->isNotEmpty() && Schema::hasTable('sale_item_addons')) {
            foreach ($addonSaleItemIds->chunk(500) as $ids) {
                foreach (DB::table('sale_item_addons')->whereIn('sale_item_id', $ids->all())
                    ->get(['sale_item_id', 'addon_name', 'qty_per_item']) as $addon) {
                    $legacyAddons[(string) $addon->sale_item_id][] = [
                        'name' => (string) $addon->addon_name, 'qty_per_item' => (int) $addon->qty_per_item,
                    ];
                }
            }
        }
        foreach ($source as $r) {
            $business = substr((string) $r->business_date, 0, 10);
            // Must match CanonicalStockVarianceLedgerService::consumptionEventAt.
            $timestamp = (string) $r->movement_type === 'sale_consumption_reversal'
                ? ($r->processed_at ?: $r->consumption_created_at)
                : ($r->sale_created_at ?: $r->processed_at ?: $r->consumption_created_at);
            $eventAt = self::eventAt($timestamp, $business);
            if (($opening && ! $eventAt->greaterThan($opening)) || $eventAt->greaterThan($closing)) continue;
            $sku = (string) $r->sku_id;
            $qty = I08VarianceMath::normalize((string) $r->movement_quantity);
            $net[$sku] = I08VarianceMath::add($net[$sku] ?? '0', $qty);
            $allLines[] = [$r->line_id, $r->consumption_id, $sku, $qty,
                (string) $r->consumption_status, (string) $r->movement_type, $business, $eventAt->format('Y-m-d H:i:s')];
            if ($r->movement_type !== 'sale_consumption' || $r->consumption_status !== 'posted') continue;
            if (! str_starts_with($qty, '-') || $qty === I08VarianceMath::ZERO) {
                $blockers[] = 'NONNEGATIVE_POSTED_CONSUMPTION'; continue;
            }
            $id = (string) $r->line_id;
            if (isset($recipientKeys[$id])) { $blockers[] = 'DUPLICATE_LEDGER_LINE'; continue; }
            $recipientKeys[$id] = true;
            $saleItemKey = (string) $r->sale_item_id;
            if (isset($postedBySaleItem[$saleItemKey]) && $postedBySaleItem[$saleItemKey] !== (string) $r->consumption_id) {
                $blockers[] = 'DUPLICATE_POSTED_CONSUMPTION_FOR_ITEM'; continue;
            }
            $postedBySaleItem[$saleItemKey] = (string) $r->consumption_id;
            if ((string) $r->sale_status !== \App\Support\SaleStatuses::PAID
                || $r->sale_deleted_at !== null || $r->voided_at !== null
                || (string) $r->sale_outlet_id !== $outletId || (string) $r->item_outlet_id !== $outletId
                || (int) $r->sale_item_qty < 1 || ! $r->sale_item_id) {
                $blockers[] = 'POSTED_CONSUMPTION_SALE_NOT_ELIGIBLE'; continue;
            }
            try {
                $cost = ExactDecimal::normalize((string) $r->line_cost, 2);
                $used = I08VarianceMath::absolute($qty);
                if (! ExactDecimal::greaterThanZero($cost)) {
                    $blockers[] = 'ZERO_HISTORICAL_HPP_COST'; continue;
                }
                if (! ExactDecimal::greaterThanZero(I08VarianceMath::absolute((string) $r->quantity_base))
                    || str_starts_with(I08VarianceMath::normalize((string) $r->quantity_base), '-')) {
                    $blockers[] = 'INVALID_POSTED_BASE_QUANTITY'; continue;
                }
                $meta = is_string($r->metadata) ? json_decode($r->metadata, true) : (array) $r->metadata;
                if (! is_array($meta)) { $blockers[] = 'INVALID_RECIPE_METADATA'; continue; }
                $recipe = self::recipeIdentity($meta, (string) ($r->recipe_id ?? ''));
                if ($recipe === null) { $blockers[] = 'RECIPE_IDENTITY_MISSING'; continue; }
                $modifier = I07ItemSoldGrouping::modifier($meta,
                    $legacyAddons[(string) $r->sale_item_id] ?? [], (string) ($r->sale_item_note ?? ''));
                $recipients[$id] = [
                    'line_id' => $id, 'sale_item_id' => (string) $r->sale_item_id,
                    'consumption_id' => (string) $r->consumption_id,
                    'sale_id' => (string) $r->sale_id, 'sku_id' => $sku,
                    'sku_code' => (string) $r->sku_code_snapshot,
                    'product_id' => (string) $r->product_id,
                    'variant_id' => (string) $r->product_variant_id,
                    'product_name' => (string) $r->product_name,
                    'variant_name' => (string) $r->variant_name,
                    'modifier' => $modifier['label'], 'modifier_evidence' => $modifier['evidence'],
                    'recipe_identity' => $recipe, 'sold_qty' => (int) $r->sale_item_qty,
                    'original_quantity_base' => I08VarianceMath::normalize((string) $r->quantity_base),
                    'movement_weight_base' => $used, 'original_cost' => $cost,
                    'allocated_shortage_base' => I08VarianceMath::ZERO,
                    'allocated_variance_value' => '0.00',
                ];
            } catch (\Throwable $e) {
                $blockers[] = 'INVALID_LEDGER_DECIMAL';
            }
        }
        usort($allLines, static fn ($a, $b) => strcmp((string) $a[0], (string) $b[0]));
        $fingerprint = hash('sha256', json_encode([
            'algorithm' => 'erp-v10-i09-largest-remainder-v1',
            'variance' => $v['source_fingerprint'], 'timeline' => $allLines,
            'recipients' => $recipients,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $items = []; $skuPreview = [];
        foreach ($v['items'] as $skuItem) {
            $sku = (string) $skuItem['sku_id'];
            $expected = I08VarianceMath::normalize((string) $skuItem['net_sold_consumption_qty']);
            $actualNet = $net[$sku] ?? I08VarianceMath::ZERO;
            if ($expected !== $actualNet) $blockers[] = 'LEDGER_MOVEMENT_MISMATCH:'.$sku;
            $shortage = ExactDecimal::normalize((string) $skuItem['residual_shortage_qty'], 8);
            $value = ExactDecimal::normalize((string) $skuItem['residual_variance_value'], 2);
            $weights = [];
            foreach ($recipients as $id => $recipient) {
                if ($recipient['sku_id'] === $sku) $weights[$id] = $recipient['movement_weight_base'];
            }
            if (ExactDecimal::greaterThanZero($shortage) && ! $weights) $blockers[] = 'UNALLOCATABLE_NO_SOLD_RECIPE:'.$sku;
            $skuPreview[$sku] = [
                'sku_id' => $sku, 'sku_code' => $skuItem['sku_code'],
                'sku_name' => $skuItem['sku_name'], 'base_uom' => $skuItem['base_uom'],
                'residual_shortage_qty' => $shortage, 'residual_variance_value' => $value,
                'gross_shortage_qty' => $skuItem['gross_shortage_qty'],
                'spoil_qty' => $skuItem['spoil_qty'],
                'recipient_line_count' => count($weights),
                'allocated_shortage_qty' => '0.00000000', 'allocated_variance_value' => '0.00',
            ];
        }
        foreach ($net as $sku => $quantity) {
            if (! isset($skuPreview[$sku]) && $quantity !== I08VarianceMath::ZERO) {
                $blockers[] = 'SOLD_SKU_NOT_IN_OPNAME:'.$sku;
            }
        }
        foreach ($recipients as $recipient) {
            if (! isset($skuPreview[$recipient['sku_id']])) {
                $blockers[] = 'SOLD_SKU_NOT_IN_OPNAME:'.$recipient['sku_id'];
            }
        }
        // Reject every partial allocation: all source controls must pass first.
        $blockers = array_values(array_unique($blockers)); sort($blockers, SORT_STRING);
        if ($blockers) return self::blocked($v, $fingerprint, $blockers, array_values($skuPreview), count($recipients));

        foreach ($skuPreview as $sku => &$s) {
            $weights = [];
            foreach ($recipients as $id => $recipient) {
                if ($recipient['sku_id'] === $sku) $weights[$id] = $recipient['movement_weight_base'];
            }
            $quantitySplits = I09ProportionalAllocator::split($s['residual_shortage_qty'], $weights, 8);
            $valueSplits = I09ProportionalAllocator::split($s['residual_variance_value'], $weights, 2);
            foreach ($weights as $id => $_weight) {
                $recipients[$id]['allocated_shortage_base'] = $quantitySplits[$id];
                $recipients[$id]['allocated_variance_value'] = $valueSplits[$id];
                $s['allocated_shortage_qty'] = ExactDecimal::add($s['allocated_shortage_qty'], $quantitySplits[$id], 8);
                $s['allocated_variance_value'] = ExactDecimal::add($s['allocated_variance_value'], $valueSplits[$id], 2);
            }
            if ($s['allocated_shortage_qty'] !== $s['residual_shortage_qty']
                || $s['allocated_variance_value'] !== $s['residual_variance_value']) {
                throw new \LogicException('I09 allocation invariant failed for SKU '.$sku);
            }
        }
        unset($s);
        $groups = []; $perItem = [];
        foreach ($recipients as $r) {
            $key = implode('|', [$r['product_id'], $r['variant_id'], $r['modifier'], $r['recipe_identity']]);
            $groupId = hash('sha256', $key);
            if (! isset($groups[$groupId])) $groups[$groupId] = [
                'key' => $groupId, 'product_id' => $r['product_id'],
                'variant_id' => $r['variant_id'], 'product_name' => $r['product_name'],
                'variant_name' => $r['variant_name'], 'modifier' => $r['modifier'],
                'modifier_evidence' => $r['modifier_evidence'], 'recipe_identity' => $r['recipe_identity'],
                'sold_quantity' => 0, 'original_hpp_value' => '0.00',
                'allocated_variance_value' => '0.00', 'adjusted_hpp_value' => '0.00',
                'sku_allocations' => [], 'item_lines' => 0,
            ];
            $itemId = (string) $r['sale_item_id'];
            if (! isset($perItem[$itemId])) $perItem[$itemId] = [
                'sale_item_id' => $itemId, 'sale_id' => $r['sale_id'],
                'sold_qty' => $r['sold_qty'], 'group_key' => $groupId,
                'product_name' => $r['product_name'], 'variant_name' => $r['variant_name'],
                'modifier' => $r['modifier'], 'recipe_identity' => $r['recipe_identity'],
                'original_hpp_value' => '0.00', 'allocated_variance_value' => '0.00',
                'adjusted_hpp_value' => '0.00', 'sku_allocations' => [],
            ];
            if ($perItem[$itemId]['group_key'] !== $groupId || $perItem[$itemId]['sold_qty'] !== $r['sold_qty']) {
                throw new \LogicException('Same sale_item has conflicting recipe snapshot.');
            }
            if (! isset($groups[$groupId]['sku_allocations'][$r['sku_id']])) {
                $groups[$groupId]['sku_allocations'][$r['sku_id']] = [
                    'sku_id' => $r['sku_id'], 'sku_code' => $r['sku_code'],
                    'original_qty_base' => I08VarianceMath::ZERO, 'variance_qty_base' => I08VarianceMath::ZERO,
                    'adjusted_qty_base' => I08VarianceMath::ZERO, 'variance_value' => '0.00',
                ];
            }
            $slot = &$groups[$groupId]['sku_allocations'][$r['sku_id']];
            $slot['original_qty_base'] = I08VarianceMath::add($slot['original_qty_base'], $r['original_quantity_base']);
            $slot['variance_qty_base'] = I08VarianceMath::add($slot['variance_qty_base'], $r['allocated_shortage_base']);
            $slot['adjusted_qty_base'] = I08VarianceMath::add($slot['original_qty_base'], $slot['variance_qty_base']);
            $slot['variance_value'] = ExactDecimal::add($slot['variance_value'], $r['allocated_variance_value'], 2);
            unset($slot);
            foreach (['original_hpp_value' => 'original_cost', 'allocated_variance_value' => 'allocated_variance_value'] as $target => $sourceKey) {
                $groups[$groupId][$target] = ExactDecimal::add($groups[$groupId][$target], $r[$sourceKey], 2);
                $perItem[$itemId][$target] = ExactDecimal::add($perItem[$itemId][$target], $r[$sourceKey], 2);
            }
            $perItem[$itemId]['sku_allocations'][] = [
                'sku_id' => $r['sku_id'], 'sku_code' => $r['sku_code'],
                'original_qty_base' => $r['original_quantity_base'],
                'variance_qty_base' => $r['allocated_shortage_base'],
                'original_value' => $r['original_cost'], 'variance_value' => $r['allocated_variance_value'],
            ];
        }
        foreach ($groups as &$g) {
            $g['sku_allocations'] = array_values($g['sku_allocations']);
            usort($g['sku_allocations'], static fn ($a, $b) => strcmp($a['sku_code'].'|'.$a['sku_id'], $b['sku_code'].'|'.$b['sku_id']));
            $g['adjusted_hpp_value'] = ExactDecimal::add($g['original_hpp_value'], $g['allocated_variance_value'], 2);
        }
        unset($g);
        foreach ($perItem as &$r) {
            $r['adjusted_hpp_value'] = ExactDecimal::add($r['original_hpp_value'], $r['allocated_variance_value'], 2);
            $r['average_hpp_per_unit'] = I06Quantity::perSold($r['adjusted_hpp_value'], (string) $r['sold_qty']);
            $groups[$r['group_key']]['sold_quantity'] += $r['sold_qty'];
            $groups[$r['group_key']]['item_lines']++;
        }
        unset($r);
        foreach ($groups as &$g) {
            $g['average_hpp_per_unit'] = I06Quantity::perSold($g['adjusted_hpp_value'], (string) $g['sold_quantity']);
        }
        unset($g);
        $groups = array_values($groups);
        usort($groups, static fn ($a, $b) => strcmp($a['product_name'].'|'.$a['variant_name'].'|'.$a['recipe_identity'].'|'.$a['key'], $b['product_name'].'|'.$b['variant_name'].'|'.$b['recipe_identity'].'|'.$b['key']));
        $perItem = array_values($perItem);
        usort($perItem, static fn ($a, $b) => strcmp($a['sale_item_id'], $b['sale_item_id']));
        $summary = ['original_hpp_value' => '0.00', 'allocated_variance_value' => '0.00',
            'adjusted_hpp_value' => '0.00', 'sold_units' => 0, 'sale_item_lines' => count($perItem)];
        foreach ($groups as $g) {
            $summary['original_hpp_value'] = ExactDecimal::add($summary['original_hpp_value'], $g['original_hpp_value'], 2);
            $summary['allocated_variance_value'] = ExactDecimal::add($summary['allocated_variance_value'], $g['allocated_variance_value'], 2);
            $summary['adjusted_hpp_value'] = ExactDecimal::add($summary['adjusted_hpp_value'], $g['adjusted_hpp_value'], 2);
            $summary['sold_units'] += $g['sold_quantity'];
        }
        if ($summary['allocated_variance_value'] !== $v['totals']['residual_variance_value']) {
            throw new \LogicException('I09 monetary conservation invariant failed.');
        }
        return [
            'engine' => 'erp-v10-i09-preview-v1', 'read_only' => true, 'ready_for_allocation' => true,
            'source_fingerprint' => $v['source_fingerprint'], 'allocation_fingerprint' => $fingerprint,
            'outlet_id' => $outletId, 'stock_opname_id' => $opnameId,
            'opening_date' => $v['opening_date'], 'closing_date' => $closingDate,
            'blockers' => [], 'summary' => $summary,
            'sku_summary' => array_values($skuPreview), 'recipe_groups' => $groups,
            'item_details' => array_slice($perItem, ($page - 1) * $perPage, $perPage),
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => count($perItem),
                'last_page' => max(1, (int) ceil(count($perItem) / $perPage))],
            'notes' => ['Preview only, no journal or physical stock movement.',
                'Allocation weight uses posted movement quantity (ledger scale), not re-evaluated recipes.',
                'Variance valued at I08 canonical unit cost; base HPP remains immutable posted historical cost.'],
        ];
    }

    private static function recipeIdentity(array $metadata, string $legacyRecipeId): ?string
    {
        if (($metadata['engine'] ?? '') === 'erp-v10-i06') {
            $ids = [];
            foreach ((array) ($metadata['components'] ?? []) as $component) {
                if (! is_array($component) || empty($component['recipe_version_id'])) return null;
                $ids[] = (string) $component['recipe_version_id'];
            }
            if (! $ids) return null;
            sort($ids, SORT_STRING);
            return 'v10:'.implode('+', $ids);
        }
        return $legacyRecipeId !== '' ? 'legacy:'.$legacyRecipeId : null;
    }

    private static function eventAt(mixed $value, string $businessDate): CarbonImmutable
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '' || strlen($raw) === 10) {
            $date = $raw === '' ? $businessDate : $raw;
            return CarbonImmutable::parse($date.' 00:00:00', 'Asia/Jakarta')->setTimezone(config('app.timezone', 'UTC'));
        }
        return CarbonImmutable::parse($raw, config('app.timezone', 'UTC'));
    }

    private static function blocked(array $v, string $fingerprint, array $blockers, array $sku, int $candidateCount): array
    {
        return [
            'engine' => 'erp-v10-i09-preview-v1', 'read_only' => true, 'ready_for_allocation' => false,
            'source_fingerprint' => $v['source_fingerprint'], 'allocation_fingerprint' => $fingerprint,
            'outlet_id' => $v['outlet_id'], 'stock_opname_id' => $v['stock_opname_id'],
            'opening_date' => $v['opening_date'], 'closing_date' => $v['closing_date'],
            'blockers' => $blockers, 'candidate_lines' => $candidateCount,
            'variance_totals' => $v['totals'], 'sku_summary' => $sku,
            'summary' => null, 'recipe_groups' => [], 'item_details' => [],
            'pagination' => ['page' => 1, 'per_page' => 30, 'total' => 0, 'last_page' => 1],
            'notes' => ['Fail-closed: no partial allocation displayed; fix source and reload.'],
        ];
    }
}
