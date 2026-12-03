<?php

namespace App\Services\Cogs\V10;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Resolve only directed active conversion paths, SKU-specific rules before global ones. */
class RecipeUomResolver
{
    public function resolve(string $skuId, string $inputUomId, string|int $inputQuantity, string|int $wastePercentage = '0'): array
    {
        $sku = DB::table('stk_skus')->where('id', $skuId)->whereNull('deleted_at')->where('is_active', true)->first();
        if (! $sku || ! $sku->base_uom_id) {
            throw ValidationException::withMessages(['sku_id' => ['SKU tidak aktif atau base UOM belum tersedia.']]);
        }
        $baseId = (string) $sku->base_uom_id;
        $validUoms = DB::table('stk_uoms')->whereIn('id', array_unique([$inputUomId, $baseId]))
            ->whereNull('deleted_at')->where('is_active', true)->pluck('id')->map(fn ($id) => (string) $id)->all();
        if (count($validUoms) !== count(array_unique([$inputUomId, $baseId]))) {
            throw ValidationException::withMessages(['input_uom_id' => ['Input/base UOM tidak aktif atau sudah dihapus.']]);
        }
        try {
            $quantity = ExactDecimal::normalize((string) $inputQuantity, 8);
            $waste = ExactDecimal::normalize((string) $wastePercentage, 4);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['quantity' => [$e->getMessage()]]);
        }
        if (! ExactDecimal::greaterThanZero($quantity)) {
            throw ValidationException::withMessages(['quantity' => ['Qty harus lebih besar dari 0.']]);
        }
        if (ExactDecimal::compare($waste, '100', 4) > 0) {
            throw ValidationException::withMessages(['waste_percentage' => ['Waste tidak boleh melebihi 100%.']]);
        }
        $path = $this->path($skuId, $inputUomId, $baseId);
        if ($path === null) {
            throw ValidationException::withMessages(['input_uom_id' => ['Jalur konversi UOM aktif menuju base UOM SKU tidak ditemukan.']]);
        }
        try {
            $factor = '1.000000000000';
            foreach ($path['edges'] as $edge) {
                $factor = ExactDecimal::multiply($factor, (string) $edge['factor'], 12);
            }
            $baseQty = ExactDecimal::multiply($quantity, $factor, 8);
            $wasteMultiplier = ExactDecimal::add('1', ExactDecimal::multiply($waste, '0.01', 8), 8);
            $consumption = ExactDecimal::multiply($baseQty, $wasteMultiplier, 8);
            $storedFactor = ExactDecimal::normalize($factor, 8);
            if (! ExactDecimal::greaterThanZero($baseQty) || ! ExactDecimal::greaterThanZero($consumption)) {
                throw new \InvalidArgumentException('Konversi menghasilkan qty 0 pada presisi 8 digit.');
            }
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['quantity' => [$e->getMessage()]]);
        }
        return [
            'sku_id' => $skuId, 'input_uom_id' => $inputUomId, 'base_uom_id' => $baseId,
            'input_quantity' => $quantity, 'conversion_factor' => $storedFactor,
            'base_quantity' => $baseQty, 'waste_percentage' => $waste,
            'consumption_base_quantity' => $consumption,
            'conversion_snapshot' => [
                'resolver' => 'erp-v10-i02-directed-sku-first',
                'sku_id' => $skuId, 'from_uom_id' => $inputUomId, 'to_uom_id' => $baseId,
                'uom_ids' => $path['uom_ids'], 'edges' => $path['edges'],
                'factor_precise_12dp' => $factor, 'calculated_at' => now()->toISOString(),
            ],
        ];
    }

    private function path(string $skuId, string $from, string $to): ?array
    {
        if ($from === $to) {
            return ['uom_ids' => [$from], 'edges' => []];
        }
        $activeUoms = array_fill_keys(DB::table('stk_uoms')->whereNull('deleted_at')->where('is_active', true)
            ->pluck('id')->map(fn ($id) => (string) $id)->all(), true);
        $rows = DB::table('stk_uom_conversions')->where('is_active', true)
            ->where(function ($q) use ($skuId): void { $q->where('sku_id', $skuId)->orWhereNull('sku_id'); })
            ->get(['id', 'sku_id', 'from_uom_id', 'to_uom_id', 'conversion_factor']);
        $adj = [];
        foreach ($rows as $row) {
            if (! isset($activeUoms[(string) $row->from_uom_id], $activeUoms[(string) $row->to_uom_id])) {
                continue;
            }
            if (! ExactDecimal::greaterThanZero((string) $row->conversion_factor)) {
                continue;
            }
            $adj[(string) $row->from_uom_id][] = [
                'id' => (string) $row->id, 'from_uom_id' => (string) $row->from_uom_id,
                'to_uom_id' => (string) $row->to_uom_id, 'factor' => (string) $row->conversion_factor,
                'specific' => (string) ($row->sku_id ?? '') === $skuId ? 1 : 0,
            ];
        }
        foreach ($adj as &$edges) {
            usort($edges, static fn (array $a, array $b) =>
                ($b['specific'] <=> $a['specific']) ?: strcmp($a['id'], $b['id']));
        }
        unset($edges);
        $queue = [['uom_ids' => [$from], 'edges' => []]];
        $visited = [$from => true];
        while ($queue) {
            $current = array_shift($queue);
            $last = end($current['uom_ids']);
            foreach ($adj[$last] ?? [] as $edge) {
                $next = $edge['to_uom_id'];
                $item = ['uom_ids' => [...$current['uom_ids'], $next], 'edges' => [...$current['edges'], $edge]];
                if ($next === $to) {
                    return $item;
                }
                if (! isset($visited[$next])) {
                    $visited[$next] = true;
                    $queue[] = $item;
                }
            }
        }
        return null;
    }
}
