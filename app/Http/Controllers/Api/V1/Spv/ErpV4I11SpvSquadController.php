<?php

namespace App\Http\Controllers\Api\V1\Spv;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Backoffice\V17NavigationContextResolver;
use App\Services\UserManagementService;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * ERP UPDATE V4 I11: isolated SPV Data Squad gateway.
 * Read-only SPV gateway: no create/update/delete and no HR credentials or payroll.
 * New Squad and Personalia assignments remain managed by HR.
 */
final class ErpV4I11SpvSquadController extends Controller
{
    private const MATRIX_CODE = 'spv-v4-i11-data-squad';

    public function __construct(
        private readonly UserManagementService $users,
        private readonly V17NavigationContextResolver $navigation,
    ) {}

    private function menuAccess(Request $request): array
    {
        $user = $request->user();
        if (! $user || strtoupper((string) ($user->currentAccessToken()?->name ?? '')) === 'POS') {
            throw new AccessDeniedHttpException('Login Backoffice diperlukan.');
        }
        $snapshot = $this->users->currentSessionSnapshot($user);
        $access = (array) ($snapshot['access'] ?? []);
        $portal = collect($access['portals'] ?? [])
            ->first(fn ($item) => ($item['code'] ?? '') === 'spv');
        $menu = collect($access['menus'] ?? [])->first(fn ($item) =>
            ($item['code'] ?? '') === self::MATRIX_CODE && ($item['portal_code'] ?? '') === 'spv'
        );
        if (empty($portal['can_view']) || empty($menu['can_view'])) {
            throw new AccessDeniedHttpException('Access Matrix SPV tidak mengizinkan tindakan ini.');
        }
        return ['can_create' => false, 'snapshot' => $snapshot];
    }

    /** Outlet identity is resolved from the authenticated session, never trusted from the request. */
    private function scope(Request $request): array
    {
        $user = $request->user();
        $companyScope = $this->navigation->resolveCompanyScope($user);
        $allowed = collect($companyScope['outlet_ids_by_company'] ?? [])
            ->only(['BKJB', 'MDMF'])->flatMap(fn ($ids) => (array) $ids)
            ->map(fn ($id) => (string) $id)->filter()->unique()->values()->all();
        $snapshot = $this->users->currentSessionSnapshot($user);
        $role = strtoupper((string) data_get($snapshot, 'access.role.code', ''));
        $privileged = $user->hasAnyRole(['admin', 'administrator', 'executive'])
            || in_array($role, ['ADMIN', 'EXECUTIVE'], true);
        $bound = trim((string) (OutletScope::id($request) ?: ($user->outlet_id ?? '')));
        $locked = OutletScope::isLocked($request) || ! $privileged;
        if ($locked) {
            if ($bound === '' && count($allowed) === 1) $bound = $allowed[0];
            $allowed = $bound !== '' && in_array($bound, $allowed, true) ? [$bound] : [];
        }
        if ($allowed === []) throw new AccessDeniedHttpException('Outlet SPV belum terotorisasi.');
        $outlets = DB::table('outlets')->whereIn('id', $allowed)
            ->where(fn ($q) => $q->whereNull('type')->orWhereRaw('LOWER(type) = ?', ['outlet']))
            ->orderBy('name')->get(['id', 'name', 'code']);
        $ids = $outlets->pluck('id')->map(fn ($id) => (string) $id)->all();
        $requested = trim((string) $request->input('outlet_id', ''));
        if ($requested !== '' && ! in_array($requested, $ids, true)) {
            throw new AccessDeniedHttpException('Outlet di luar scope SPV.');
        }
        if ($ids === []) throw new AccessDeniedHttpException('Outlet SPV tidak ditemukan.');
        return [
            'outlets' => $outlets->map(fn ($o) => [
                'id' => (string) $o->id, 'name' => (string) $o->name,
                'code' => (string) ($o->code ?? ''),
            ])->values()->all(),
            'selected' => $requested !== '' ? $requested : $ids[0],
            'locked' => $locked,
        ];
    }

    /**
     * Older HR_squads.assignment can contain outlet ID, code, display name or hr_outlet_id.
     * Resolve only aliases unique across ALL outlets, to avoid cross-outlet disclosure.
     */
    private function uniqueReferences(string $outletId): array
    {
        $cols = ['id', 'name', 'code'];
        if (Schema::hasColumn('outlets', 'hr_outlet_id')) $cols[] = 'hr_outlet_id';
        $all = DB::table('outlets')->get($cols);
        $owners = [];
        foreach ($all as $outlet) {
            foreach ([$outlet->id, $outlet->code, $outlet->name, $outlet->hr_outlet_id ?? null] as $alias) {
                $key = mb_strtolower(trim((string) $alias));
                if ($key !== '') $owners[$key][(string) $outlet->id] = true;
            }
        }
        $aliases = [];
        foreach ($owners as $alias => $ids) {
            if (count($ids) === 1 && isset($ids[$outletId])) $aliases[] = $alias;
        }
        return $aliases;
    }

    private function scopedSquads(string $outletId)
    {
        $references = $this->uniqueReferences($outletId);
        $query = DB::table('HR_squads')->whereNull('deleted_at');
        if ($references === []) return $query->whereRaw('1 = 0');
        $placeholders = implode(',', array_fill(0, count($references), '?'));
        return $query->whereRaw("LOWER(TRIM(`assignment`)) IN ({$placeholders})", $references);
    }

    private function present(object $row, array $outlet): array
    {
        return [
            'id' => (int) $row->id,
            'nisj' => (string) ($row->nisj ?? ''),
            'full_name' => (string) ($row->full_name ?? ''),
            'nickname' => (string) ($row->nickname ?? ''),
            'position_name' => (string) ($row->position_name ?? ''),
            'employee_type' => (string) ($row->employee_type ?? ''),
            'status' => (string) ($row->status ?? ''),
            'outlet' => $outlet,
        ];
    }

    private function selectedOutlet(array $scope): array
    {
        return collect($scope['outlets'])->firstWhere('id', $scope['selected']);
    }

    public function context(Request $request)
    {
        $access = $this->menuAccess($request);
        $scope = $this->scope($request);
        $scope['can_create'] = $access['can_create'];
        return ApiResponse::ok($scope);
    }

    public function index(Request $request)
    {
        $this->menuAccess($request);
        $scope = $this->scope($request);
        $filter = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'status' => ['nullable', 'in:active,inactive,all'],
        ]);
        $query = $this->scopedSquads($scope['selected']);
        $status = $filter['status'] ?? 'active';
        if ($status !== 'all') $query->where('status', $status);
        $search = trim((string) ($filter['search'] ?? ''));
        if ($search !== '') {
            $safe = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $query->where(fn ($q) => $q->where('full_name', 'like', "%{$safe}%")
                ->orWhere('nisj', 'like', "%{$safe}%")
                ->orWhere('position_name', 'like', "%{$safe}%"));
        }
        $page = $query->orderBy('full_name')->orderBy('id')->paginate(25, [
            'id', 'nisj', 'full_name', 'nickname', 'position_name',
            'employee_type', 'status',
        ], 'page', (int) ($filter['page'] ?? 1));
        $outlet = $this->selectedOutlet($scope);
        return ApiResponse::ok([
            'scope' => $scope,
            'items' => collect($page->items())->map(fn ($row) => $this->present($row, $outlet))->values()->all(),
            'pagination' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => 25],
        ]);
    }

    public function show(Request $request, string $id)
    {
        $this->menuAccess($request);
        $scope = $this->scope($request);
        if (! ctype_digit($id)) abort(404);
        $row = $this->scopedSquads($scope['selected'])->where('id', (int) $id)
            ->first(['id', 'nisj', 'full_name', 'nickname', 'position_name', 'employee_type', 'status']);
        if (! $row) abort(404); // Do not reveal whether another outlet owns this Squad.
        return ApiResponse::ok($this->present($row, $this->selectedOutlet($scope)));
    }

    /**
     * I09 hard-deny: retained intentionally as a stable legacy API endpoint.
     * Authorization is independent from a stale Access Matrix Create grant.
     * No validation or database transaction can run for a POST from SPV.
     */
    public function store(Request $request)
    {
        throw new AccessDeniedHttpException('Tambah Squad dinonaktifkan di SPV. Silakan kelola Squad melalui HR.');
    }
}
