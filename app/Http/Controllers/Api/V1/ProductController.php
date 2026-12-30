<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Product\ListProductRequest;
use App\Http\Requests\Api\V1\Product\StoreProductRequest;
use App\Http\Requests\Api\V1\Product\UpdateProductRequest;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Http\Resources\Api\V1\Product\ProductResource;
use App\Models\Outlet;
use App\Models\Product;
use App\Services\ProductService;
use App\Services\PosModifierCatalogService;
use App\Services\PosModifierOutletScope;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;

class ProductController extends Controller
{
    public function __construct(private readonly ProductService $service)
    {
    }

    private function resolveOutletId(Request $request): ?string
    {
        $scopeOutletId = OutletScope::id($request);
        $isLocked = OutletScope::isLocked($request);

        // Product backoffice pages use their own page-level outlet scope. Admin users can
        // also have a global outlet header attached by the API interceptor. To avoid saving
        // variants/prices into the stale global header outlet, honor an explicit outlet_id
        // from query/body first for non-locked users. Locked outlet users (SPV/cashier) must
        // keep using the server-resolved outlet scope and cannot override it from payload.
        if (!$isLocked) {
            $candidate = $request->input('outlet_id') ?? $request->query('outlet_id');
            if (is_string($candidate) && trim($candidate) !== '') {
                $candidate = trim($candidate);
                return Outlet::query()->whereKey($candidate)->exists() ? $candidate : null;
            }
        }

        if ($scopeOutletId) return $scopeOutletId;

        return null;
    }


    /**
     * POS listings carry modifier data by default; the normal master-product
     * listing, login and checkout payloads remain unchanged.
     */
    private function attachModifierNotesForPos(iterable $products, string $outletId): string
    {
        return app(PosModifierCatalogService::class)->attach($products, $outletId);
    }


    public function categoryOptions(Request $request)
    {
        $outletId = $this->resolveOutletId($request);
        if (!$outletId) {
            return ApiResponse::error('Please select an outlet', 'OUTLET_REQUIRED', 422);
        }

        $items = DB::table('categories')
            ->join('products', 'products.category_id', '=', 'categories.id')
            ->join('outlet_product', 'outlet_product.product_id', '=', 'products.id')
            ->where('outlet_product.outlet_id', (string) $outletId)
            ->where('outlet_product.is_active', true)
            ->where('products.is_active', true)
            ->whereNull('products.deleted_at')
            ->whereNull('categories.deleted_at')
            ->select([
                'categories.id',
                'categories.name',
                'categories.slug',
                'categories.sort_order',
                DB::raw('COUNT(DISTINCT products.id) as product_count'),
            ])
            ->groupBy('categories.id', 'categories.name', 'categories.slug', 'categories.sort_order')
            ->orderBy('categories.sort_order')
            ->orderBy('categories.name')
            ->get()
            ->map(fn ($row) => [
                'id' => (string) $row->id,
                'name' => (string) $row->name,
                'slug' => (string) ($row->slug ?? ''),
                'product_count' => (int) $row->product_count,
            ])
            ->values();

        return ApiResponse::ok(['items' => $items], 'OK');
    }

    public function index(ListProductRequest $request)
    {
        $filters = $request->validated();
        $forPos = (bool) ($filters['for_pos'] ?? false);

        $outletId = $forPos
            ? app(PosModifierOutletScope::class)->resolve($request)
            : $this->resolveOutletId($request);
        if ($forPos && !$outletId) {
            return ApiResponse::error('Please select an outlet', 'OUTLET_REQUIRED', 422);
        }

        $paginator = $this->service->paginateForOutlet((string) ($outletId ?? ''), $filters);
        $products = $paginator->items();

        // Existing APK source sends 1; older for_pos requests without the flag
        // now receive the same fields. Explicit 0 remains a supported opt-out.
        $modifierStatus = 'NOT_REQUESTED';
        if ($forPos && $request->boolean('include_modifiers', true)) {
            $modifierStatus = $this->attachModifierNotesForPos($products, (string) $outletId);
        }

        $response = ApiResponse::ok([
            'items' => ProductResource::collection($products),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ], 'OK');

        if ($forPos) {
            $response->withHeaders([
                'X-POS-Resolved-Outlet-Id' => (string) $outletId,
                'X-POS-Modifier-Status' => $modifierStatus,
                'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
            ]);
        }
        return $response;
    }

    public function store(StoreProductRequest $request)
    {
        $outletId = $this->resolveOutletId($request);
        if (!$outletId) {
            return ApiResponse::error('Please select an outlet', 'OUTLET_REQUIRED', 422);
        }

        $data = $request->validated();

        if ($request->hasFile('image')) {
            $data['image_path'] = $request->file('image')->store('products/'.(string) $outletId, 'public');
        }

        $product = $this->service->create((string) $outletId, $data);

        return ApiResponse::ok(new ProductResource($product), 'Product created', 201);
    }

    public function show(Request $request, string $id)
    {
        $outletId = $this->resolveOutletId($request);
        if (!$outletId) {
            return ApiResponse::error('Please select an outlet', 'OUTLET_REQUIRED', 422);
        }

        $product = Product::query()
            ->whereKey($id)
            ->with([
                'outlets',
                'variants' => function ($q) use ($outletId) {
                    $q->where('outlet_id', $outletId)
                      ->with(['prices' => function ($p) use ($outletId) {
                          $p->where('outlet_id', $outletId);
                      }]);
                },
            ])
            ->first();

        if (!$product) {
            return ApiResponse::error('Product not found', 'NOT_FOUND', 404);
        }

        return ApiResponse::ok(new ProductResource($product), 'OK');
    }

    public function update(UpdateProductRequest $request, string $id)
    {
        $outletId = $this->resolveOutletId($request);
        if (!$outletId) {
            return ApiResponse::error('Please select an outlet', 'OUTLET_REQUIRED', 422);
        }

        $data = $request->validated();
        $current = Product::query()->find($id);
        if (!$current) {
            return ApiResponse::error('Product not found', 'NOT_FOUND', 404);
        }

        if ($request->hasFile('image')) {
            if (!empty($current->image_path)) {
                Storage::disk('public')->delete($current->image_path);
            }
            $data['image_path'] = $request->file('image')->store('products/'.(string) $outletId, 'public');
        }

        $product = $this->service->update((string) $outletId, $current, $data);

        return ApiResponse::ok(new ProductResource($product), 'Product updated');
    }

    public function destroy(Request $request, string $id)
    {
        $outletId = $this->resolveOutletId($request);
        if (!$outletId) {
            return ApiResponse::error('Please select an outlet', 'OUTLET_REQUIRED', 422);
        }

        $product = Product::query()->find($id);
        if (!$product) {
            return ApiResponse::error('Product not found', 'NOT_FOUND', 404);
        }

        $this->service->delete($product);

        return ApiResponse::ok(null, 'Product deleted');
    }

    public function setOutletActive(Request $request, string $id)
    {
        $outletId = $this->resolveOutletId($request);
        if (!$outletId) {
            return ApiResponse::error('Please select an outlet', 'OUTLET_REQUIRED', 422);
        }

        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $product = Product::query()->find($id);
        if (!$product) {
            return ApiResponse::error('Product not found', 'NOT_FOUND', 404);
        }

        $product = $this->service->setActiveForOutlet((string) $outletId, $product, (bool) $validated['is_active']);

        return ApiResponse::ok(new ProductResource($product), 'Product outlet status updated');
    }
}
