<?php

namespace App\Http\Controllers\Api\V1\Cogs\V10;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Cogs\V10\GlobalRecipeService;
use App\Services\Cogs\V10\RecipeMatrixGate;
use App\Services\Cogs\V10\RecipeUomResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** New API namespace, no changes to /api/v1/cogs/ingredient-recipes or Android endpoints. */
class GlobalRecipeController extends Controller
{
    private const DECIMAL_RULE = 'regex:/^(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,8})?$/D';

    public function __construct(
        private readonly GlobalRecipeService $recipes,
        private readonly RecipeMatrixGate $matrix,
        private readonly RecipeUomResolver $uoms,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $this->matrix->assert($request, 'view');
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'in:all,draft,published'],
            'include_archived' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        return ApiResponse::ok($this->recipes->index($filters));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->matrix->assert($request, 'view');
        $query = $request->validate(['version_id' => ['nullable', 'string', 'size:26']]);
        return ApiResponse::ok($this->recipes->show($id, $query['version_id'] ?? null));
    }

    public function store(Request $request): JsonResponse
    {
        $this->matrix->assert($request, 'create');
        return ApiResponse::ok($this->recipes->create($request->validate($this->draftRules()), (string) $request->user()->id), 'Global recipe draft created.', 201);
    }

    public function updateDraft(Request $request, string $id, string $versionId): JsonResponse
    {
        $this->matrix->assert($request, 'edit');
        $data = $request->validate([...$this->draftRules(), 'lock_version' => ['required', 'integer', 'min:0']]);
        return ApiResponse::ok($this->recipes->updateDraft($id, $versionId, $data, (string) $request->user()->id), 'Recipe draft updated.');
    }

    public function cloneVersion(Request $request, string $id, string $versionId): JsonResponse
    {
        $this->matrix->assert($request, 'create');
        return ApiResponse::ok($this->recipes->cloneVersion($id, $versionId, (string) $request->user()->id), 'Draft cloned from published version.', 201);
    }

    public function publish(Request $request, string $id, string $versionId): JsonResponse
    {
        $this->matrix->assert($request, 'edit');
        $data = $request->validate([
            'lock_version' => ['required', 'integer', 'min:0'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
        ]);
        return ApiResponse::ok($this->recipes->publish($id, $versionId, $data, (string) $request->user()->id), 'Recipe version published (immutable).');
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        $this->matrix->assert($request, 'delete');
        return ApiResponse::ok($this->recipes->archive($id, (string) $request->user()->id), 'Recipe archived; historical versions preserved.');
    }

    public function catalogs(Request $request): JsonResponse
    {
        $this->matrix->assert($request, 'view');
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $query = DB::table('stk_skus')->whereNull('deleted_at')->where('is_active', true);
        if (trim((string) ($data['q'] ?? '')) !== '') {
            $term = '%'.addcslashes(trim((string) $data['q']), '%_\\').'%';
            $query->where(fn ($q) => $q->where('sku_code', 'like', $term)->orWhere('name', 'like', $term));
        }
        $page = $query->orderBy('name')->orderBy('id')->paginate((int) ($data['per_page'] ?? 30), ['id', 'sku_code', 'name', 'base_uom_id']);
        $uoms = DB::table('stk_uoms')->whereNull('deleted_at')->where('is_active', true)
            ->orderBy('name')->limit(500)->get(['id', 'code', 'name', 'symbol', 'decimal_places']);
        return ApiResponse::ok([
            'skus' => $page->items(), 'uoms' => $uoms,
            'pagination' => ['total' => $page->total(), 'per_page' => $page->perPage(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
            'uom_limit' => 500, 'info' => 'SKU list is paginated. Use uom-preview to validate conversion path per SKU.',
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $this->matrix->assert($request, 'view');
        $data = $request->validate([
            'sku_id' => ['required', 'string', 'size:26'],
            'input_uom_id' => ['required', 'string', 'size:26'],
            'quantity' => ['required', self::DECIMAL_RULE],
            'waste_percentage' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,4'],
        ]);
        return ApiResponse::ok($this->uoms->resolve($data['sku_id'], $data['input_uom_id'], (string) $data['quantity'], (string) ($data['waste_percentage'] ?? '0')));
    }

    public function legacyReferences(Request $request): JsonResponse
    {
        $this->matrix->assert($request, 'view');
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        // Explicitly read-only: legacy recipes remain product/variant-specific, never auto-imported as global.
        $query = DB::table('cogs_recipes as cr')->leftJoin('products as p', 'p.id', '=', 'cr.product_id')
            ->whereNull('cr.deleted_at')
            ->select('cr.id', 'cr.product_id', 'p.name as product_name', 'cr.variant_key', 'cr.variant_name', 'cr.version_no', 'cr.status', 'cr.effective_from', 'cr.effective_to', 'cr.yield_quantity');
        if (trim((string) ($data['q'] ?? '')) !== '') {
            $term = '%'.addcslashes(trim((string) $data['q']), '%_\\').'%';
            $query->where(fn ($q) => $q->where('p.name', 'like', $term)->orWhere('cr.variant_name', 'like', $term));
        }
        $page = $query->orderByDesc('cr.created_at')->paginate((int) ($data['per_page'] ?? 25));
        return ApiResponse::ok([
            'items' => $page->items(), 'pagination' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
            'origin' => 'legacy_product_variant_recipe', 'read_only' => true,
            'warning' => 'Existing cogs_recipes is not global. No migration/import or old sales recalculation is performed.',
        ]);
    }

    private function draftRules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:180'],
            'yield_quantity' => ['nullable', self::DECIMAL_RULE, 'not_in:0,0.0,0.00000000'],
            'effective_from' => ['nullable', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'notes' => ['nullable', 'string', 'max:3000'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.sku_id' => ['required', 'string', 'size:26'],
            'items.*.input_uom_id' => ['required', 'string', 'size:26'],
            'items.*.quantity' => ['required', self::DECIMAL_RULE],
            'items.*.waste_percentage' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,4'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
