<?php

namespace App\Http\Controllers\Api\V1\Spv;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Http\Resources\Api\V1\Dashboard\DashboardSummaryResource;
use App\Services\Backoffice\V17NavigationContextResolver;
use App\Services\DashboardService;
use App\Services\UserManagementService;
use App\Support\OutletScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** SPV I11: review-only APIs; no product/variant mutation routes. */
final class SpvI11Controller extends Controller
{
    public function __construct(
        private readonly UserManagementService $users,
        private readonly V17NavigationContextResolver $navigation,
        private readonly DashboardService $dashboard,
    ) {}

    private function assertMatrix(Request $request, string $menuCode): void
    {
        $snapshot = $this->users->currentSessionSnapshot($request->user());
        $access = (array) ($snapshot['access'] ?? []);
        $portal = collect($access['portals'] ?? [])->first(fn ($p) => ($p['code'] ?? '') === 'spv');
        $menu = collect($access['menus'] ?? [])->first(fn ($m) => ($m['code'] ?? '') === $menuCode && ($m['portal_code'] ?? '') === 'spv');
        if (empty($portal['can_view']) || empty($menu['can_view'])) {
            throw new AccessDeniedHttpException('Access Matrix SPV tidak memberikan akses untuk menu ini.');
        }
        // POS-only token must not be able to open a Backoffice SPV endpoint.
        if (strtoupper((string) ($request->user()->currentAccessToken()?->name ?? '')) === 'POS') {
            throw new AccessDeniedHttpException('Login Backoffice diperlukan.');
        }
    }

    /** Never trust arbitrary outlet_id, header X-Outlet-Id or client PT selection. */
    private function outletContext(Request $request): array
    {
        $user = $request->user();
        $scope = $this->navigation->resolveCompanyScope($user);
        $allowed = collect($scope['outlet_ids_by_company'] ?? [])
            ->only(['BKJB', 'MDMF'])
            ->flatMap(fn ($ids) => (array) $ids)->map(fn ($id) => (string) $id)
            ->filter()->unique()->values()->all();

        $snapshot = $this->users->currentSessionSnapshot($user);
        $role = strtoupper((string) data_get($snapshot, 'access.role.code', ''));
        $privileged = $user->hasRole('admin') || in_array($role, ['ADMIN', 'EXECUTIVE'], true);

        $bound = trim((string) (OutletScope::id($request) ?: ($user->outlet_id ?? '')));
        if (OutletScope::isLocked($request) || ! $privileged) {
            // For an ordinary user the outlet is fixed by server assignment, not UI.
            // If multiple HR assignments exist without an explicit current outlet,
            // do not guess which one is valid: fail closed.
            if ($bound === '' && count($allowed) === 1) $bound = $allowed[0];
            $allowed = $bound !== '' && in_array($bound, $allowed, true) ? [$bound] : [];
        }
        if ($allowed === []) throw new AccessDeniedHttpException('Outlet SPV belum terotorisasi pada mapping PT/HR.');

        $outlets = DB::table('outlets')->whereIn('id', $allowed)
            ->where(function ($q) { $q->whereNull('type')->orWhereRaw('LOWER(type) = ?', ['outlet']); })
            ->orderBy('name')->get(['id', 'name']);
        $validIds = $outlets->pluck('id')->map(fn ($id) => (string) $id)->all();
        $requested = trim((string) $request->query('outlet_id', ''));
        if ($requested !== '' && !in_array($requested, $validIds, true)) {
            throw new AccessDeniedHttpException('Outlet berada di luar scope SPV yang diotorisasi.');
        }
        if ($validIds === []) throw new AccessDeniedHttpException('Outlet SPV tidak tersedia.');
        if (!$privileged && $requested !== '' && $requested !== $validIds[0]) {
            throw new AccessDeniedHttpException('Scope outlet SPV terkunci.');
        }
        return [
            'outlets' => $outlets->map(fn ($o) => ['id'=>(string)$o->id, 'name'=>(string)$o->name])->values()->all(),
            'selected' => $requested !== '' ? $requested : $validIds[0],
            'locked' => !$privileged || OutletScope::isLocked($request),
        ];
    }

    public function context(Request $request)
    {
        $this->assertMatrix($request, 'spv-i11-dashboard');
        return ApiResponse::ok($this->outletContext($request));
    }

    public function dashboard(Request $request)
    {
        $this->assertMatrix($request, 'spv-i11-dashboard');
        $scope = $this->outletContext($request);
        $values = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);
        $from = CarbonImmutable::parse($values['date_from'] ?? now()->toDateString());
        $to = CarbonImmutable::parse($values['date_to'] ?? $from->toDateString());
        if ($from->diffInDays($to) > 31) {
            throw ValidationException::withMessages(['date_to' => ['Maksimal periode dashboard SPV adalah 31 hari.']]);
        }
        $id = $scope['selected'];
        $filters = [
            'date_from' => $from->toDateString(), 'date_to' => $to->toDateString(),
            'status' => 'PAID', 'recent_limit' => 5, 'breakdown_per_page' => 5,
            'scope_outlet_ids' => [$id], 'scope_label' => 'SPV Outlet',
            'outlet_filter' => $id, // DashboardService resolves this outlet's own timezone.
        ];
        return ApiResponse::ok([
            'scope' => $scope,
            'summary' => (new DashboardSummaryResource($this->dashboard->summary($id, $filters)))->resolve($request),
        ]);
    }

    public function products(Request $request)
    {
        $this->assertMatrix($request, 'spv-i11-product-outlet');
        $scope = $this->outletContext($request);
        $args = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $id = $scope['selected'];
        $search = trim((string) ($args['q'] ?? ''));
        $query = DB::table('products as p')
            ->join('outlet_product as op', function ($join) use ($id) {
                $join->on('op.product_id', '=', 'p.id')->where('op.outlet_id', $id)->where('op.is_active', true);
            })
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.is_active', true)->whereNull('p.deleted_at');
        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $query->where(function ($q) use ($escaped) {
                $q->where('p.name', 'like', '%'.$escaped.'%')
                    ->orWhere('c.name', 'like', '%'.$escaped.'%')
                    ->orWhereExists(function ($sq) use ($escaped) {
                        $sq->selectRaw('1')->from('product_variants as sv')
                            ->whereColumn('sv.product_id', 'p.id')
                            ->where('sv.sku', 'like', '%'.$escaped.'%');
                    });
            });
        }
        $paginator = $query->orderBy('p.name')->orderBy('p.id')
            ->select(['p.id', 'p.name', 'c.name as category_name', 'p.category_id'])
            ->paginate(15, ['*'], 'page', (int)($args['page'] ?? 1));
        $items = collect($paginator->items());
        $ids = $items->pluck('id')->all();
        $variantRows = $ids === [] ? collect() : DB::table('product_variants as v')
            ->whereIn('v.product_id', $ids)->where('v.outlet_id', $id)
            ->where('v.is_active', true)->whereNull('v.deleted_at')
            ->orderBy('v.name')->get(['v.id', 'v.product_id', 'v.name', 'v.sku']);
        $variantIds = $variantRows->pluck('id')->all();
        $prices = $variantIds === [] ? collect() : DB::table('product_variant_prices')
            ->where('outlet_id', $id)->whereIn('variant_id', $variantIds)
            ->orderBy('channel')->get(['variant_id', 'channel', 'price'])->groupBy('variant_id');
        $categoryIds = $items->pluck('category_id')->filter()->unique()->all();
        $modifiers = $ids === [] ? collect() : DB::table('pos_modifier_assignments as a')
            ->join('pos_modifiers as m', 'm.id', '=', 'a.modifier_id')
            ->leftJoin('pos_modifier_notes as n', 'n.modifier_id', '=', 'm.id')
            ->where('m.outlet_id', $id)->where('m.is_active', true)->whereNull('m.deleted_at')
            ->where(function ($q) use ($ids, $categoryIds) {
                $q->where(function ($sub) use ($ids) {
                    $sub->where('a.assignable_type', 'product')->whereIn('a.assignable_id', $ids);
                });
                if ($categoryIds !== []) {
                    $q->orWhere(function ($sub) use ($categoryIds) {
                        $sub->where('a.assignable_type', 'category')->whereIn('a.assignable_id', $categoryIds);
                    });
                }
            })
            ->orderBy('m.sort_order')->orderBy('n.sort_order')
            ->get(['a.assignable_type', 'a.assignable_id', 'm.id', 'm.name', 'n.note']);
        $result = $items->map(function ($item) use ($variantRows, $prices, $modifiers) {
            $mods = $modifiers->filter(fn ($m) =>
                ($m->assignable_type === 'product' && (string)$m->assignable_id === (string)$item->id)
                || ($m->assignable_type === 'category' && (string)$m->assignable_id === (string)$item->category_id)
            )->groupBy('id')->map(fn ($entries) => [
                'name' => (string)$entries->first()->name,
                'notes' => $entries->pluck('note')->filter()->unique()->values()->all(),
            ])->values()->all();
            return [
                'id' => (string)$item->id, 'name' => (string)$item->name,
                'category' => (string)($item->category_name ?? 'Tanpa Kategori'),
                'variants' => $variantRows->where('product_id', $item->id)->map(fn ($v) => [
                    'id' => (string)$v->id, 'name' => (string)$v->name, 'sku' => (string)$v->sku,
                    'modifiers' => $mods, // POS assignments are per product/category, hence shared across active variants.
                    'prices' => ($prices->get($v->id) ?? collect())->map(fn ($p) => [
                        'channel'=>(string)$p->channel, 'price'=>(int)$p->price,
                    ])->values()->all(),
                ])->values()->all(),
                'modifiers' => $mods,
            ];
        });
        return ApiResponse::ok([
            'scope' => $scope, 'items' => $result,
            'pagination' => [
                'page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(), 'per_page' => $paginator->perPage(),
            ],
        ]);
    }
}
