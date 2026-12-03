<?php

namespace App\Services\Cogs\V10;

use App\Models\Cogs\V10\GlobalRecipe;
use App\Models\Cogs\V10\GlobalRecipeVersion;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ERP V10 I02: master recipe global, independent of outlets/products/modifiers.
 * All writes are confined to cogs_v10_global_recipe_*; legacy recipe/sale/stock/GL untouched.
 */
class GlobalRecipeService
{
    public function __construct(private readonly RecipeUomResolver $uoms)
    {
    }

    public function index(array $filters): array
    {
        $q = GlobalRecipe::query()->with('latestVersion')->orderBy('name')->orderBy('id');
        if (! ($filters['include_archived'] ?? false)) {
            $q->where('is_archived', false);
        }
        if (trim((string) ($filters['q'] ?? '')) !== '') {
            $term = '%'.addcslashes(trim((string) $filters['q']), '%_\\').'%';
            $q->where(fn ($scope) => $scope->where('name', 'like', $term)->orWhere('recipe_code', 'like', $term));
        }
        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $q->whereHas('latestVersion', fn ($scope) => $scope->where('status', $filters['status']));
        }
        $page = $q->paginate((int) ($filters['per_page'] ?? 25));
        return $this->page($page, fn (GlobalRecipe $r) => $this->serializeMaster($r, false));
    }

    public function show(string $id, ?string $versionId = null): array
    {
        $recipe = GlobalRecipe::query()->findOrFail($id);
        $versions = $recipe->versions()->get(['id', 'recipe_id', 'version_no', 'status', 'effective_from', 'effective_to', 'name', 'lock_version', 'snapshot_hash', 'published_at']);
        $version = $versionId
            ? $recipe->versions()->whereKey($versionId)->firstOrFail()
            : $recipe->versions()->orderByDesc('version_no')->first();
        $version?->load(['items.sku', 'items.inputUom', 'items.baseUom']);
        return [...$this->serializeMaster($recipe, false),
            'versions' => $versions->map(fn ($v) => [
                'id' => (string) $v->id, 'version_no' => (int) $v->version_no,
                'name' => (string) $v->name, 'status' => (string) $v->status,
                'effective_from' => $v->effective_from?->format('Y-m-d'),
                'effective_to' => $v->effective_to?->format('Y-m-d'),
                'lock_version' => (int) $v->lock_version,
                'snapshot_hash' => $v->snapshot_hash,
                'published_at' => $v->published_at?->toISOString(),
            ])->all(),
            'selected_version' => $version ? $this->serializeVersion($version) : null,
        ];
    }

    public function create(array $data, string $actorId): array
    {
        return DB::transaction(function () use ($data, $actorId): array {
            $id = (string) Str::ulid();
            $recipe = new GlobalRecipe([
                'recipe_code' => 'RCP-'.$id,
                'name' => trim((string) $data['name']), 'is_archived' => false,
                'created_by_user_id' => $actorId, 'updated_by_user_id' => $actorId,
            ]);
            $recipe->id = $id;
            $recipe->save();
            $version = $recipe->versions()->create([
                'version_no' => 1, 'name' => trim((string) $data['name']),
                'status' => 'draft', 'effective_from' => $data['effective_from'] ?? null,
                'effective_to' => $data['effective_to'] ?? null,
                'yield_quantity' => $this->positiveYield($data['yield_quantity'] ?? '1'),
                'notes' => $this->optionalText($data['notes'] ?? null),
                'created_by_user_id' => $actorId, 'updated_by_user_id' => $actorId,
            ]);
            $this->writeItems($version, $data['items']);
            return $this->show((string) $recipe->id);
        }, 3);
    }

    public function updateDraft(string $id, string $versionId, array $data, string $actorId): array
    {
        return DB::transaction(function () use ($id, $versionId, $data, $actorId): array {
            $recipe = GlobalRecipe::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $version = $recipe->versions()->whereKey($versionId)->lockForUpdate()->firstOrFail();
            $this->assertWritable($recipe, $version);
            $this->assertLock($version, (int) $data['lock_version']);
            $version->fill([
                'name' => trim((string) $data['name']),
                'yield_quantity' => $this->positiveYield($data['yield_quantity'] ?? '1'),
                'notes' => $this->optionalText($data['notes'] ?? null),
                'effective_from' => $data['effective_from'] ?? null,
                'effective_to' => $data['effective_to'] ?? null,
                'lock_version' => (int) $version->lock_version + 1,
                'updated_by_user_id' => $actorId,
            ])->save();
            $this->writeItems($version, $data['items']);
            $recipe->fill(['name' => $version->name, 'updated_by_user_id' => $actorId])->save();
            return $this->show((string) $recipe->id, (string) $version->id);
        }, 3);
    }

    public function cloneVersion(string $id, string $sourceVersionId, string $actorId): array
    {
        return DB::transaction(function () use ($id, $sourceVersionId, $actorId): array {
            $recipe = GlobalRecipe::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->assertNotArchived($recipe);
            $source = $recipe->versions()->whereKey($sourceVersionId)->firstOrFail();
            if ($source->status !== 'published') {
                throw ValidationException::withMessages(['version_id' => ['Clone hanya dari versi published.']]);
            }
            if ($recipe->versions()->where('status', 'draft')->exists()) {
                throw ValidationException::withMessages(['recipe' => ['Selesaikan draft yang sudah ada sebelum clone baru.']]);
            }
            $number = ((int) $recipe->versions()->max('version_no')) + 1;
            $next = $recipe->versions()->create([
                'version_no' => $number, 'name' => $source->name,
                'status' => 'draft', 'effective_from' => null, 'effective_to' => null,
                'yield_quantity' => (string) $source->yield_quantity, 'notes' => $source->notes,
                'created_by_user_id' => $actorId, 'updated_by_user_id' => $actorId,
            ]);
            $items = $source->items()->orderBy('sort_order')->get()->map(fn ($row) => [
                'sku_id' => (string) $row->sku_id,
                'input_uom_id' => (string) $row->input_uom_id,
                'quantity' => (string) $row->input_quantity,
                'waste_percentage' => (string) $row->waste_percentage,
                'notes' => $row->notes,
            ])->all();
            // A clone intentionally resolves TODAY's conversion rules; published source remains frozen.
            $this->writeItems($next, $items);
            return $this->show((string) $recipe->id, (string) $next->id);
        }, 3);
    }

    public function publish(string $id, string $versionId, array $data, string $actorId): array
    {
        return DB::transaction(function () use ($id, $versionId, $data, $actorId): array {
            $recipe = GlobalRecipe::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $version = $recipe->versions()->whereKey($versionId)->lockForUpdate()->firstOrFail();
            $this->assertWritable($recipe, $version);
            $this->assertLock($version, (int) $data['lock_version']);
            $start = (string) $data['effective_from'];
            $end = $data['effective_to'] ?? null;
            if ($end !== null && $end < $start) {
                throw ValidationException::withMessages(['effective_to' => ['Tanggal akhir harus setelah tanggal mulai.']]);
            }
            $last = $recipe->versions()->where('status', 'published')->orderByDesc('effective_from')->first();
            if ($last && $start <= $last->effective_from->format('Y-m-d')) {
                throw ValidationException::withMessages(['effective_from' => ['Versi baru harus dimulai setelah effective_from published terbaru agar sejarah tidak ditulis ulang.']]);
            }
            if ($version->items()->count() < 1) {
                throw ValidationException::withMessages(['items' => ['Recipe tidak boleh dipublish tanpa bahan.']]);
            }
            $version->load('items');
            $snapshot = [
                'recipe_id' => (string) $recipe->id, 'recipe_code' => (string) $recipe->recipe_code,
                'version_id' => (string) $version->id, 'version_no' => (int) $version->version_no,
                'name' => (string) $version->name, 'yield_quantity' => (string) $version->yield_quantity,
                'notes' => $version->notes,
                'effective_from' => $start, 'effective_to' => $end,
                'items' => $version->items->map(fn ($item) => [
                    'sku_id' => (string) $item->sku_id,
                    'input_quantity' => (string) $item->input_quantity,
                    'input_uom_id' => (string) $item->input_uom_id,
                    'base_uom_id' => (string) $item->base_uom_id,
                    'base_quantity' => (string) $item->base_quantity,
                    'consumption_base_quantity' => (string) $item->consumption_base_quantity,
                    'waste_percentage' => (string) $item->waste_percentage,
                    'conversion_snapshot' => $item->conversion_snapshot,
                ])->all(),
            ];
            $hash = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $version->fill([
                'status' => 'published', 'effective_from' => $start, 'effective_to' => $end,
                'snapshot_hash' => $hash, 'published_at' => now(),
                'published_by_user_id' => $actorId, 'updated_by_user_id' => $actorId,
                'lock_version' => (int) $version->lock_version + 1,
            ])->save();
            $recipe->forceFill(['name' => $version->name, 'updated_by_user_id' => $actorId])->save();
            return $this->show((string) $recipe->id, (string) $version->id);
        }, 3);
    }

    public function archive(string $id, string $actorId): array
    {
        return DB::transaction(function () use ($id, $actorId): array {
            $recipe = GlobalRecipe::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if (! $recipe->is_archived) {
                $recipe->forceFill(['is_archived' => true, 'updated_by_user_id' => $actorId])->save();
            }
            // Archived masters are unavailable for NEW mapping; published versions are not mutated.
            return $this->show((string) $recipe->id);
        }, 3);
    }

    /** Historical effective-date selector; archived master does not erase historical version. */
    public function effectiveVersion(string $id, string $date): ?GlobalRecipeVersion
    {
        return GlobalRecipeVersion::query()->where('recipe_id', $id)->where('status', 'published')
            ->whereDate('effective_from', '<=', $date)
            ->where(fn ($scope) => $scope->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date))
            ->orderByDesc('effective_from')->orderByDesc('version_no')->first();
    }

    private function writeItems(GlobalRecipeVersion $version, array $items): void
    {
        if (count($items) !== count(array_unique(array_map(fn ($item) => (string) $item['sku_id'], $items)))) {
            throw ValidationException::withMessages(['items' => ['SKU duplikat dalam satu recipe: gabungkan ke satu baris.']]);
        }
        $rows = [];
        foreach ($items as $i => $item) {
            $normalized = $this->uoms->resolve(
                (string) $item['sku_id'], (string) $item['input_uom_id'],
                (string) $item['quantity'], (string) ($item['waste_percentage'] ?? '0')
            );
            $rows[] = [...$normalized, 'sort_order' => $i, 'notes' => $this->optionalText($item['notes'] ?? null)];
        }
        // Only draft rows reach here. In a transaction so any missing SKU/UOM rolls everything back.
        $version->items()->delete();
        foreach ($rows as $row) {
            $version->items()->create($row);
        }
    }

    private function assertNotArchived(GlobalRecipe $recipe): void
    {
        if ($recipe->is_archived) {
            throw ValidationException::withMessages(['recipe' => ['Recipe archived: tidak dapat diedit/dipublish/clone.']]);
        }
    }

    private function assertWritable(GlobalRecipe $recipe, GlobalRecipeVersion $version): void
    {
        $this->assertNotArchived($recipe);
        if ($version->status !== 'draft') {
            throw ValidationException::withMessages(['version_id' => ['Versi published immutable; gunakan Clone Version.']]);
        }
    }

    private function assertLock(GlobalRecipeVersion $version, int $expected): void
    {
        if ((int) $version->lock_version !== $expected) {
            throw ValidationException::withMessages(['lock_version' => ['Draft sudah berubah oleh pengguna lain. Refresh data.']]);
        }
    }

    private function positiveYield(mixed $input): string
    {
        try {
            $value = ExactDecimal::normalize((string) $input, 8);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['yield_quantity' => [$e->getMessage()]]);
        }
        if (! ExactDecimal::greaterThanZero($value)) {
            throw ValidationException::withMessages(['yield_quantity' => ['Yield quantity harus lebih besar dari 0.']]);
        }
        return $value;
    }

    private function optionalText(?string $input): ?string
    {
        $value = trim((string) $input);
        return $value === '' ? null : $value;
    }

    private function serializeMaster(GlobalRecipe $recipe, bool $withItems): array
    {
        $latest = $recipe->relationLoaded('latestVersion') ? $recipe->latestVersion : $recipe->latestVersion()->first();
        return [
            'id' => (string) $recipe->id, 'recipe_code' => (string) $recipe->recipe_code,
            'name' => (string) $recipe->name, 'is_archived' => (bool) $recipe->is_archived,
            'latest_version_id' => $latest ? (string) $latest->id : null,
            'latest_version_no' => $latest ? (int) $latest->version_no : null,
            'latest_status' => $latest?->status,
            'created_at' => $recipe->created_at?->toISOString(),
            'updated_at' => $recipe->updated_at?->toISOString(),
        ];
    }

    private function serializeVersion(GlobalRecipeVersion $version): array
    {
        return [
            'id' => (string) $version->id, 'recipe_id' => (string) $version->recipe_id,
            'version_no' => (int) $version->version_no, 'name' => (string) $version->name,
            'status' => (string) $version->status,
            'effective_from' => $version->effective_from?->format('Y-m-d'),
            'effective_to' => $version->effective_to?->format('Y-m-d'),
            'yield_quantity' => (string) $version->yield_quantity,
            'notes' => $version->notes, 'lock_version' => (int) $version->lock_version,
            'snapshot_hash' => $version->snapshot_hash,
            'published_at' => $version->published_at?->toISOString(),
            'items' => $version->items->map(fn ($i) => [
                'id' => (string) $i->id, 'sku_id' => (string) $i->sku_id,
                'sku_code' => $i->sku?->sku_code, 'sku_name' => $i->sku?->name,
                'input_uom_id' => (string) $i->input_uom_id,
                'input_uom_code' => $i->inputUom?->code,
                'base_uom_id' => (string) $i->base_uom_id,
                'base_uom_code' => $i->baseUom?->code,
                'quantity' => (string) $i->input_quantity,
                'conversion_factor' => (string) $i->conversion_factor,
                'base_quantity' => (string) $i->base_quantity,
                'consumption_base_quantity' => (string) $i->consumption_base_quantity,
                'waste_percentage' => (string) $i->waste_percentage,
                'conversion_snapshot' => $i->conversion_snapshot,
                'notes' => $i->notes, 'sort_order' => (int) $i->sort_order,
            ])->all(),
        ];
    }

    private function page(LengthAwarePaginator $page, callable $transform): array
    {
        return [
            'items' => $page->getCollection()->map($transform)->all(),
            'pagination' => [
                'total' => $page->total(), 'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(), 'per_page' => $page->perPage(),
            ],
        ];
    }
}
