<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only projection of existing modifier assignments onto the sellable
 * product catalog. Never clones a modifier from another outlet.
 */
final class PosModifierCatalogService
{
    public function schemaReady(): bool
    {
        foreach ([
            'pos_modifiers' => ['id', 'outlet_id', 'name', 'is_active', 'deleted_at', 'sort_order'],
            'pos_modifier_assignments' => ['modifier_id', 'assignable_type', 'assignable_id'],
            'pos_modifier_notes' => ['id', 'modifier_id', 'note', 'sort_order'],
            'products' => ['id', 'category_id', 'name', 'is_active', 'deleted_at'],
            'categories' => ['id', 'deleted_at'],
            'outlet_product' => ['outlet_id', 'product_id', 'is_active'],
        ] as $table => $columns) {
            if (!Schema::hasTable($table) || !Schema::hasColumns($table, $columns)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Same eligibility as ProductService POS listing, plus an existing category
     * for category assignment. A deleted category never activates a modifier.
     */
    public function eligibleProducts(string $outletId, ?array $ids = null): Collection
    {
        if (trim($outletId) === '' || $ids === []) {
            return collect();
        }

        $query = DB::table('products as p')
            ->join('outlet_product as op', 'op.product_id', '=', 'p.id')
            ->leftJoin('categories as c', function ($join) {
                $join->on('c.id', '=', 'p.category_id')->whereNull('c.deleted_at');
            })
            ->where('op.outlet_id', $outletId)
            ->where('op.is_active', true)
            ->where('p.is_active', true)
            ->whereNull('p.deleted_at');

        if ($ids !== null) {
            $query->whereIn('p.id', $ids);
        }
        return $query->select(['p.id', 'p.name', 'c.id as category_id'])
            ->distinct()->orderBy('p.id')->get();
    }

    /**
     * Maps product_id to the existing APK shape; reads only one outlet's rows.
     * One modifier ID assigned by both category and product appears once.
     */
    public function project(string $outletId, Collection $eligible): array
    {
        if (trim($outletId) === '' || $eligible->isEmpty()) {
            return [];
        }

        $productIds = $eligible->pluck('id')->map(fn ($id) => (string) $id)->unique()->values()->all();
        $categoryIds = $eligible->pluck('category_id')->filter()->map(fn ($id) => (string) $id)->unique()->values()->all();

        $rows = DB::table('pos_modifier_assignments as a')
            ->join('pos_modifiers as m', 'm.id', '=', 'a.modifier_id')
            ->leftJoin('pos_modifier_notes as n', 'n.modifier_id', '=', 'm.id')
            ->where('m.outlet_id', $outletId)
            ->where('m.is_active', true)
            ->whereNull('m.deleted_at')
            ->where(function ($query) use ($productIds, $categoryIds) {
                $query->where(function ($q) use ($productIds) {
                    $q->where('a.assignable_type', 'product')->whereIn('a.assignable_id', $productIds);
                });
                if ($categoryIds !== []) {
                    $query->orWhere(function ($q) use ($categoryIds) {
                        $q->where('a.assignable_type', 'category')->whereIn('a.assignable_id', $categoryIds);
                    });
                }
            })
            ->orderBy('m.sort_order')->orderBy('m.name')->orderBy('m.id')
            ->orderBy('n.sort_order')->orderBy('n.id')
            ->select([
                'a.assignable_type', 'a.assignable_id', 'm.id as modifier_id',
                'm.name as modifier_name', 'n.note',
            ])->get();

        $modifiers = [];
        $productMap = [];
        $categoryMap = [];
        foreach ($rows as $row) {
            $mid = (string) $row->modifier_id;
            $aid = (string) $row->assignable_id;
            $modifiers[$mid] ??= ['id' => $mid, 'name' => (string) $row->modifier_name, 'notes' => []];
            $note = trim((string) ($row->note ?? ''));
            if ($note !== '' && !in_array($note, $modifiers[$mid]['notes'], true)) {
                $modifiers[$mid]['notes'][] = $note;
            }
            if ($row->assignable_type === 'product') {
                $productMap[$aid][$mid] = true;
            } elseif ($row->assignable_type === 'category') {
                $categoryMap[$aid][$mid] = true;
            }
        }

        $payload = [];
        // Modifiers preserve their database sort rank across assignment types.
        foreach ($eligible as $product) {
            $pid = (string) $product->id;
            $cid = (string) ($product->category_id ?? '');
            $selected = ($productMap[$pid] ?? []) + ($categoryMap[$cid] ?? []);
            $groups = array_values(array_intersect_key($modifiers, $selected));
            $notes = [];
            foreach ($groups as $group) {
                foreach ($group['notes'] as $note) {
                    if (!in_array($note, $notes, true)) {
                        $notes[] = $note;
                    }
                }
            }
            $payload[$pid] = ['modifiers' => $groups, 'modifier_notes' => $notes];
        }
        return $payload;
    }

    public function attach(iterable $products, string $outletId): string
    {
        $items = collect($products)->filter()->values();
        // Explicitly emit empty arrays for POS (prevents stale modifier data
        // in clients that replace product records after online refresh).
        foreach ($items as $product) {
            $product->setAttribute('modifiers', []);
            $product->setAttribute('modifier_notes', []);
        }
        if (!$this->schemaReady()) {
            // Older deployments without modifier schema must still sell products.
            return 'SCHEMA_NOT_READY';
        }
        if ($items->isEmpty()) {
            return 'READY';
        }
        if (trim($outletId) === '') {
            return 'OUTLET_REQUIRED';
        }

        $ids = $items->pluck('id')->filter()->map(fn ($id) => (string) $id)->unique()->values()->all();
        $eligible = $this->eligibleProducts($outletId, $ids);
        $payload = $this->project($outletId, $eligible);

        foreach ($items as $product) {
            $row = $payload[(string) $product->id] ?? null;
            if ($row !== null) {
                $product->setAttribute('modifiers', $row['modifiers']);
                $product->setAttribute('modifier_notes', $row['modifier_notes']);
            }
        }
        return 'READY';
    }
}
