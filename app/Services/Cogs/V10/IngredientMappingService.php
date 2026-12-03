<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use App\Models\Cogs\V10\IngredientMapping;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

/**
 * I04: authoring and read-only resolver for global Recipe mapping.
 * NOT wired into the existing POS SaleConsumptionService (planned I06).
 */
final class IngredientMappingService
{
    private const TABLE = 'cogs_v10_ingredient_mappings';
    private const AUDIT = 'cogs_v10_ingredient_mapping_audits';

    public function outlets(?string $lockedOutletId = null): array
    {
        return DB::table('outlets')->where('is_active', true)
            ->when($lockedOutletId, fn ($q) => $q->where('id', $lockedOutletId))
            ->whereRaw('LOWER(COALESCE(type, ?)) = ?', ['outlet', 'outlet'])
            ->orderBy('name')->get(['id', 'code', 'name', 'timezone'])->all();
    }

    public function products(string $outletId, string $query, int $perPage): array
    {
        $this->activeOutlet($outletId);
        $rows = DB::table('products as p')
            ->join('outlet_product as op', 'op.product_id', '=', 'p.id')
            ->where('op.outlet_id', $outletId)->where('op.is_active', true)
            ->where('p.is_active', true)->whereNull('p.deleted_at');
        if ($query !== '') {
            $like = '%'.addcslashes($query, '%_\\').'%';
            $rows->where('p.name', 'like', $like);
        }
        $page = $rows->orderBy('p.name')->orderBy('p.id')->paginate($perPage, ['p.id', 'p.name', 'p.category_id']);
        return ['items' => $page->items(), 'pagination' => $this->pagination($page)];
    }

    public function variants(string $outletId, string $productId): array
    {
        $this->activeProduct($outletId, $productId);
        return DB::table('product_variants')->where('outlet_id', $outletId)
            ->where('product_id', $productId)->where('is_active', true)
            ->whereNull('deleted_at')->orderBy('name')->orderBy('id')
            ->get(['id', 'name', 'sku', 'product_id', 'outlet_id'])->all();
    }

    public function modifiers(string $outletId, string $productId, string $variantId): array
    {
        $product = $this->activeTarget($outletId, $productId, $variantId);
        $mods = DB::table('pos_modifiers')->where('outlet_id', $outletId)
            ->where('is_active', true)->whereNull('deleted_at')
            ->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'sort_order']);
        if ($mods->isEmpty()) return [];
        $groups = DB::table('pos_modifier_assignments')->whereIn('modifier_id', $mods->pluck('id'))
            ->get(['modifier_id', 'assignable_type', 'assignable_id'])->groupBy('modifier_id');
        $notes = DB::table('pos_modifier_notes')->whereIn('modifier_id', $mods->pluck('id'))
            ->orderBy('sort_order')->orderBy('id')->get(['id', 'modifier_id', 'note', 'sort_order'])->groupBy('modifier_id');
        $filtered = [];
        foreach ($mods as $mod) {
            $assigned = $groups->get($mod->id, collect());
            if ($assigned->isNotEmpty() && ! $assigned->contains(fn ($a) =>
                ($a->assignable_type === 'product' && (string) $a->assignable_id === $productId)
                || ($a->assignable_type === 'category' && (string) $a->assignable_id === (string) $product->category_id))) {
                continue;
            }
            $filtered[] = [
                'id' => (string) $mod->id, 'name' => (string) $mod->name,
                'notes' => ($notes->get($mod->id, collect()))->map(fn ($n) =>
                    ['id' => (string) $n->id, 'note' => (string) $n->note])->values()->all(),
            ];
        }
        return $filtered;
    }

    public function publishedRecipes(string $outletId, string $query, string $date, int $perPage): array
    {
        $this->activeOutlet($outletId);
        $rows = DB::table('cogs_v10_global_recipe_versions as v')
            ->join('cogs_v10_global_recipes as r', 'r.id', '=', 'v.recipe_id')
            ->where('r.is_archived', false)->where('v.status', 'published')
            ->whereDate('v.effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('v.effective_to')->orWhereDate('v.effective_to', '>=', $date));
        if ($query !== '') {
            $like = '%'.addcslashes($query, '%_\\').'%';
            $rows->where(fn ($q) => $q->where('r.name', 'like', $like)->orWhere('r.recipe_code', 'like', $like));
        }
        $page = $rows->orderBy('r.name')->orderByDesc('v.version_no')
            ->paginate($perPage, ['r.id as recipe_id', 'r.recipe_code', 'r.name as recipe_name',
                'v.id as recipe_version_id', 'v.version_no', 'v.effective_from', 'v.effective_to',
                'v.yield_quantity', 'v.snapshot_hash']);
        return ['items' => $page->items(), 'pagination' => $this->pagination($page)];
    }

    public function listMappings(string $outletId, string $productId, string $variantId, ?string $date): array
    {
        $this->activeTarget($outletId, $productId, $variantId);
        $rows = DB::table(self::TABLE.' as m')
            ->join('cogs_v10_global_recipes as r', 'r.id', '=', 'm.recipe_id')
            ->join('cogs_v10_global_recipe_versions as v', 'v.id', '=', 'm.recipe_version_id')
            ->where('m.outlet_id', $outletId)->where('m.product_id', $productId)
            ->where('m.variant_id', $variantId);
        if ($date !== null) {
            $rows->whereDate('m.effective_from', '<=', $date)
                ->where(fn ($q) => $q->whereNull('m.effective_to')->orWhereDate('m.effective_to', '>=', $date));
        }
        return $rows->orderBy('m.effective_from', 'desc')->orderBy('m.id', 'desc')
            ->limit(300)->get(['m.*', 'r.name as recipe_name', 'r.recipe_code', 'v.version_no', 'v.snapshot_hash'])
            ->all();
    }

    public function create(array $data, string $actor): array
    {
        return DB::transaction(function () use ($data, $actor): array {
            $outletId = (string) $data['outlet_id'];
            $productId = (string) $data['product_id'];
            $variantId = (string) $data['variant_id'];
            $modifier = $data['modifier_id'] ?? null;
            $note = $data['modifier_note_id'] ?? null;
            $start = (string) $data['effective_from'];
            $end = $data['effective_to'] ?? null;
            $type = (string) $data['mapping_type'];
            // Serialize all writes for one outlet/product; prevents two concurrent overlapping intervals.
            $this->activeProduct($outletId, $productId, true);
            $this->activeTarget($outletId, $productId, $variantId);
            $this->validModifier($outletId, $productId, $variantId, $modifier, $note);
            if ($modifier === null && $type !== 'full') {
                throw ValidationException::withMessages(['mapping_type' => ['Base variant must have mapping_type=full.']]);
            }
            if ($start < $this->businessToday($outletId)) {
                throw ValidationException::withMessages(['effective_from' => ['Backdated mapping prohibited. Historical sales must not be rewritten.']]);
            }
            if ($end !== null && $end < $start) {
                throw ValidationException::withMessages(['effective_to' => ['End date precedes start date.']]);
            }
            $recipe = DB::table('cogs_v10_global_recipes')->where('id', $data['recipe_id'])
                ->where('is_archived', false)->first();
            $version = DB::table('cogs_v10_global_recipe_versions')
                ->where('id', $data['recipe_version_id'])->where('recipe_id', $data['recipe_id'])
                ->where('status', 'published')->first();
            if (! $recipe || ! $version || ! $version->snapshot_hash) {
                throw ValidationException::withMessages(['recipe_version_id' => ['Choose a published, non-archived global Recipe version.']]);
            }
            if ((string) $version->effective_from > $start || ($version->effective_to === null ? false : ($end === null || $end > (string) $version->effective_to))) {
                throw ValidationException::withMessages(['effective_from' => ['Mapping interval must stay within the published Recipe version effective interval.']]);
            }
            $slot = IngredientMappingSelectionPolicy::slotHash($outletId, $productId, $variantId, $modifier, $note);
            $replace = $data['replace_mapping_id'] ?? null;
            $previous = null;
            if ($replace) {
                $previous = IngredientMapping::query()->whereKey($replace)->lockForUpdate()->first();
                if (! $previous || $previous->slot_hash !== $slot || $previous->effective_from->format('Y-m-d') >= $start
                    || ($previous->effective_to !== null && $previous->effective_to->format('Y-m-d') < $start)) {
                    throw ValidationException::withMessages(['replace_mapping_id' => ['Can only supersede an active mapping on the same slot with a later effective date.']]);
                }
            }
            $overlap = DB::table(self::TABLE)->where('slot_hash', $slot)
                ->when($replace, fn ($q) => $q->where('id', '<>', $replace))
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $start))
                ->when($end !== null, fn ($q) => $q->where('effective_from', '<=', $end))
                ->exists();
            if ($overlap) {
                throw ValidationException::withMessages(['effective_from' => ['Mapping on this variant/modifier already exists for an overlapping period.']]);
            }
            if ($previous) {
                $before = $this->rawSnapshot($previous);
                $previous->effective_to = CarbonImmutable::parse($start)->subDay()->format('Y-m-d');
                $previous->lock_version++;
                $previous->updated_by_user_id = $actor;
                $previous->save();
                $this->audit((string) $previous->id, 'superseded', $before, $this->rawSnapshot($previous), $actor);
            }
            $mapping = IngredientMapping::query()->create([
                'outlet_id' => $outletId, 'product_id' => $productId, 'variant_id' => $variantId,
                'modifier_id' => $modifier, 'modifier_note_id' => $note, 'slot_hash' => $slot,
                'recipe_id' => $recipe->id, 'recipe_version_id' => $version->id,
                'mapping_type' => $type, 'effective_from' => $start, 'effective_to' => $end,
                'lock_version' => 0, 'created_by_user_id' => $actor, 'updated_by_user_id' => $actor,
            ]);
            $this->audit((string) $mapping->id, 'created', null, $this->rawSnapshot($mapping), $actor);
            return $this->rawSnapshot($mapping);
        }, 3);
    }

    public function close(string $mappingId, string $outletId, string $endDate, int $lockVersion, string $actor): array
    {
        return DB::transaction(function () use ($mappingId, $outletId, $endDate, $lockVersion, $actor): array {
            $mapping = IngredientMapping::query()->whereKey($mappingId)->where('outlet_id', $outletId)->firstOrFail();
            $this->activeProduct($outletId, (string) $mapping->product_id, true);
            $mapping = IngredientMapping::query()->whereKey($mappingId)->lockForUpdate()->firstOrFail();
            if ($mapping->lock_version !== $lockVersion) {
                throw ValidationException::withMessages(['lock_version' => ['Mapping changed concurrently; reload before closing.']]);
            }
            $from = $mapping->effective_from->format('Y-m-d');
            $currentEnd = $mapping->effective_to?->format('Y-m-d');
            if ($endDate < $from || $endDate < $this->businessToday($outletId)
                || ($currentEnd !== null && $endDate > $currentEnd)) {
                throw ValidationException::withMessages(['effective_to' => ['Only shorten an interval; never alter historical coverage or extend an existing interval.']]);
            }
            if ($endDate === $currentEnd) return $this->rawSnapshot($mapping);
            $before = $this->rawSnapshot($mapping);
            $mapping->effective_to = $endDate;
            $mapping->lock_version++;
            $mapping->updated_by_user_id = $actor;
            $mapping->save();
            $this->audit($mappingId, 'closed', $before, $this->rawSnapshot($mapping), $actor);
            return $this->rawSnapshot($mapping);
        }, 3);
    }

    /** Read-only resolver. Selection IDs MUST be captured by POS, not guessed from label text. */
    public function resolve(string $outletId, string $productId, string $variantId, string $date, array $selections): array
    {
        $this->activeTarget($outletId, $productId, $variantId);
        $base = $this->findEffective($outletId, $productId, $variantId, null, null, $date);
        $modifiers = [];
        $seen = [];
        foreach ($selections as $selection) {
            $modifier = (string) $selection['modifier_id'];
            $note = $selection['modifier_note_id'] ?? null;
            $key = $modifier.'|'.($note ?? '');
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(['modifier_selections' => ['Duplicate modifier selection.']]);
            }
            $seen[$key] = true;
            $this->validModifier($outletId, $productId, $variantId, $modifier, $note);
            $resolved = $note === null ? null : $this->findEffective($outletId, $productId, $variantId, $modifier, $note, $date);
            $resolved ??= $this->findEffective($outletId, $productId, $variantId, $modifier, null, $date);
            if ($resolved === null) {
                // An unconfigured modifier inherits the base (not duplicated) without guessing a recipe.
                continue;
            }
            $modifiers[] = $resolved;
        }
        try {
            $composed = IngredientMappingSelectionPolicy::compose($base ?? [], $modifiers);
        } catch (\DomainException $e) {
            throw ValidationException::withMessages(['mapping' => [$e->getMessage()]]);
        }
        return [
            'outlet_id' => $outletId, 'product_id' => $productId, 'variant_id' => $variantId,
            'business_date' => $date,
            'components' => array_map(static fn (array $part) => [
                'role' => $part['role'], 'mapping_id' => $part['mapping']['id'],
                'recipe_id' => $part['mapping']['recipe_id'], 'recipe_version_id' => $part['mapping']['recipe_version_id'],
                'recipe_snapshot_hash' => $part['mapping']['recipe_snapshot_hash'],
                'mapping_type' => $part['mapping']['mapping_type'],
            ], $composed),
            'source' => 'v10_ingredient_mapping_i04',
            'not_used_for_legacy_pos_sales_yet' => true,
        ];
    }

    private function findEffective(string $outletId, string $productId, string $variantId, ?string $modifier, ?string $note, string $date): ?array
    {
        $slot = IngredientMappingSelectionPolicy::slotHash($outletId, $productId, $variantId, $modifier, $note);
        $row = DB::table(self::TABLE.' as m')
            ->join('cogs_v10_global_recipe_versions as v', 'v.id', '=', 'm.recipe_version_id')
            ->where('m.slot_hash', $slot)->where('v.status', 'published')->whereNotNull('v.snapshot_hash')
            ->whereDate('m.effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('m.effective_to')->orWhereDate('m.effective_to', '>=', $date))
            ->whereDate('v.effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('v.effective_to')->orWhereDate('v.effective_to', '>=', $date))
            ->orderByDesc('m.effective_from')->first(['m.id', 'm.recipe_id', 'm.recipe_version_id', 'm.mapping_type', 'v.snapshot_hash as recipe_snapshot_hash']);
        return $row ? (array) $row : null;
    }

    private function activeOutlet(string $outletId): object
    {
        $row = DB::table('outlets')->where('id', $outletId)->where('is_active', true)->first();
        if (! $row) throw ValidationException::withMessages(['outlet_id' => ['Outlet not active or not found.']]);
        return $row;
    }

    private function activeProduct(string $outletId, string $productId, bool $lock = false): object
    {
        $this->activeOutlet($outletId);
        $pivot = DB::table('outlet_product')->where('outlet_id', $outletId)->where('product_id', $productId);
        if ($lock) $pivot->lockForUpdate();
        if (! ($pivot->first()?->is_active)) {
            throw ValidationException::withMessages(['product_id' => ['Product not active in the selected outlet (outlet_product).']]);
        }
        $product = DB::table('products')->where('id', $productId)->where('is_active', true)->whereNull('deleted_at')->first();
        if (! $product) throw ValidationException::withMessages(['product_id' => ['Product is inactive or deleted.']]);
        return $product;
    }

    private function activeTarget(string $outletId, string $productId, string $variantId): object
    {
        $product = $this->activeProduct($outletId, $productId);
        $variant = DB::table('product_variants')->where('id', $variantId)->where('outlet_id', $outletId)
            ->where('product_id', $productId)->where('is_active', true)->whereNull('deleted_at')->first();
        if (! $variant) throw ValidationException::withMessages(['variant_id' => ['Variant not active in selected outlet/product.']]);
        return $product;
    }

    private function validModifier(string $outletId, string $productId, string $variantId, ?string $modifierId, ?string $noteId): void
    {
        if ($modifierId === null) {
            if ($noteId !== null) throw ValidationException::withMessages(['modifier_note_id' => ['Modifier note requires modifier.']]);
            return;
        }
        $product = $this->activeTarget($outletId, $productId, $variantId);
        $mod = DB::table('pos_modifiers')->where('id', $modifierId)->where('outlet_id', $outletId)
            ->where('is_active', true)->whereNull('deleted_at')->first();
        if (! $mod) throw ValidationException::withMessages(['modifier_id' => ['Modifier not active in outlet.']]);
        $assigned = DB::table('pos_modifier_assignments')->where('modifier_id', $modifierId)->get();
        if ($assigned->isNotEmpty() && ! $assigned->contains(fn ($a) =>
            ($a->assignable_type === 'product' && (string) $a->assignable_id === $productId)
            || ($a->assignable_type === 'category' && (string) $a->assignable_id === (string) $product->category_id))) {
            throw ValidationException::withMessages(['modifier_id' => ['Modifier is not assigned to this product/category.']]);
        }
        if ($noteId !== null && ! DB::table('pos_modifier_notes')->where('modifier_id', $modifierId)->where('id', $noteId)->exists()) {
            throw ValidationException::withMessages(['modifier_note_id' => ['Modifier option does not belong to selected modifier.']]);
        }
    }

    private function businessToday(string $outletId): string
    {
        $timezone = (string) ($this->activeOutlet($outletId)->timezone ?: config('app.timezone', 'Asia/Makassar'));
        if (! in_array($timezone, timezone_identifiers_list(), true)) {
            throw ValidationException::withMessages(['outlet_id' => ['Outlet timezone is invalid.']]);
        }
        return CarbonImmutable::now($timezone)->format('Y-m-d');
    }

    private function rawSnapshot(IngredientMapping $row): array
    {
        return [
            'id' => (string) $row->id, 'outlet_id' => (string) $row->outlet_id,
            'product_id' => (string) $row->product_id, 'variant_id' => (string) $row->variant_id,
            'modifier_id' => $row->modifier_id ? (string) $row->modifier_id : null,
            'modifier_note_id' => $row->modifier_note_id ? (string) $row->modifier_note_id : null,
            'recipe_id' => (string) $row->recipe_id, 'recipe_version_id' => (string) $row->recipe_version_id,
            'mapping_type' => (string) $row->mapping_type,
            'effective_from' => $row->effective_from->format('Y-m-d'),
            'effective_to' => $row->effective_to?->format('Y-m-d'),
            'lock_version' => (int) $row->lock_version,
        ];
    }

    private function audit(string $mappingId, string $action, ?array $before, array $after, string $actor): void
    {
        DB::table(self::AUDIT)->insert([
            'id' => (string) Str::ulid(), 'mapping_id' => $mappingId, 'action' => $action,
            'before_data' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_data' => json_encode($after, JSON_THROW_ON_ERROR),
            'actor_user_id' => $actor, 'created_at' => now(),
        ]);
    }

    private function pagination(object $page): array
    {
        return [
            'total' => $page->total(), 'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(), 'per_page' => $page->perPage(),
        ];
    }
}
