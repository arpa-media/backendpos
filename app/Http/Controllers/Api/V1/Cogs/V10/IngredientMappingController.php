<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Cogs\V10;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Cogs\V10\IngredientMappingService;
use App\Services\Cogs\V10\IngredientMatrixGate;
use App\Support\OutletScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** I04-only backend: I05 provides the full Ingredient workspace; I06 consumes mapping in POS sales. */
final class IngredientMappingController extends Controller
{
    private const ID_RULE = ['required', 'string', 'size:26', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/Di'];

    public function __construct(
        private readonly IngredientMappingService $service,
        private readonly IngredientMatrixGate $gate,
    ) {}

    public function outlets(Request $request): JsonResponse
    {
        $this->gate->assert($request, 'view');
        // Never let an unscoped user enumerate other outlets.
        if (OutletScope::mode($request) === 'NONE' || (! OutletScope::isAll($request) && ! OutletScope::id($request)) || (OutletScope::isLocked($request) && ! OutletScope::id($request))) {
            $this->gate->outlet($request, null);
        }
        $locked = OutletScope::isAll($request) && ! OutletScope::isLocked($request) ? null : OutletScope::id($request);
        return ApiResponse::ok(['items' => $this->service->outlets($locked)]);
    }

    public function products(Request $request): JsonResponse
    {
        $this->gate->assert($request, 'view');
        $data = $request->validate([
            'outlet_id' => self::ID_RULE, 'q' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $outlet = $this->gate->outlet($request, $data['outlet_id']);
        return ApiResponse::ok($this->service->products($outlet, trim((string) ($data['q'] ?? '')), (int) ($data['per_page'] ?? 30)));
    }

    public function variants(Request $request): JsonResponse
    {
        $this->gate->assert($request, 'view');
        $data = $request->validate(['outlet_id' => self::ID_RULE, 'product_id' => self::ID_RULE]);
        return ApiResponse::ok(['items' => $this->service->variants($this->gate->outlet($request, $data['outlet_id']), $data['product_id'])]);
    }

    public function modifiers(Request $request): JsonResponse
    {
        $this->gate->assert($request, 'view');
        $data = $request->validate(['outlet_id' => self::ID_RULE, 'product_id' => self::ID_RULE, 'variant_id' => self::ID_RULE]);
        return ApiResponse::ok(['items' => $this->service->modifiers($this->gate->outlet($request, $data['outlet_id']), $data['product_id'], $data['variant_id'])]);
    }

    public function publishedRecipes(Request $request): JsonResponse
    {
        $this->gate->assert($request, 'view');
        $data = $request->validate([
            'outlet_id' => self::ID_RULE,
            'date' => ['required', 'date_format:Y-m-d'],
            'q' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        return ApiResponse::ok($this->service->publishedRecipes(
            $this->gate->outlet($request, $data['outlet_id']), trim((string) ($data['q'] ?? '')),
            $data['date'], (int) ($data['per_page'] ?? 30),
        ));
    }

    public function index(Request $request): JsonResponse
    {
        $this->gate->assert($request, 'view');
        $data = $request->validate([
            'outlet_id' => self::ID_RULE, 'product_id' => self::ID_RULE,
            'variant_id' => self::ID_RULE, 'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        return ApiResponse::ok(['items' => $this->service->listMappings(
            $this->gate->outlet($request, $data['outlet_id']), $data['product_id'], $data['variant_id'], $data['date'] ?? null,
        )]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->gate->assert($request, 'create');
        $data = $request->validate([
            'outlet_id' => self::ID_RULE, 'product_id' => self::ID_RULE, 'variant_id' => self::ID_RULE,
            'modifier_id' => ['nullable', 'string', 'size:26'],
            'modifier_note_id' => ['nullable', 'string', 'size:26'],
            'recipe_id' => self::ID_RULE, 'recipe_version_id' => self::ID_RULE,
            'mapping_type' => ['required', 'in:full,additive'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'replace_mapping_id' => ['nullable', 'string', 'size:26'],
        ]);
        $data['outlet_id'] = $this->gate->outlet($request, $data['outlet_id']);
        return ApiResponse::ok($this->service->create($data, (string) $request->user()->id), 'Ingredient mapping created.', 201);
    }

    public function close(Request $request, string $id): JsonResponse
    {
        $this->gate->assert($request, 'edit');
        $data = $request->validate([
            'outlet_id' => self::ID_RULE, 'effective_to' => ['required', 'date_format:Y-m-d'],
            'lock_version' => ['required', 'integer', 'min:0'],
        ]);
        return ApiResponse::ok($this->service->close(
            $id, $this->gate->outlet($request, $data['outlet_id']),
            $data['effective_to'], (int) $data['lock_version'], (string) $request->user()->id,
        ), 'Ingredient mapping interval closed; history preserved.');
    }

    public function resolve(Request $request): JsonResponse
    {
        $this->gate->assert($request, 'view');
        $data = $request->validate([
            'outlet_id' => self::ID_RULE, 'product_id' => self::ID_RULE, 'variant_id' => self::ID_RULE,
            'date' => ['required', 'date_format:Y-m-d'],
            'modifier_selections' => ['sometimes', 'array', 'max:30'],
            'modifier_selections.*.modifier_id' => self::ID_RULE,
            'modifier_selections.*.modifier_note_id' => ['nullable', 'string', 'size:26'],
        ]);
        return ApiResponse::ok($this->service->resolve(
            $this->gate->outlet($request, $data['outlet_id']),
            $data['product_id'], $data['variant_id'], $data['date'], $data['modifier_selections'] ?? [],
        ));
    }
}
