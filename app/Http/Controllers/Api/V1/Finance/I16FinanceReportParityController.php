<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpRaV1\I16FinanceReportParityService;
use App\Support\{BackofficeOutletScope, FinanceOutletFilter, OutletScope};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\{DB, Schema};

/** Existing Finance permissions are untouched; new menu is Matrix AND web-Spatie. */
final class I16FinanceReportParityController extends Controller
{
    public function __construct(private readonly I16FinanceReportParityService $service) {}

    private function authorizeReport(Request $request, string $company): array
    {
        $user = $request->user();
        $token = strtolower((string) ($user?->currentAccessToken()?->name ?? ''));
        if (!$user || !(bool) $user->is_active || $token === 'pos' || str_starts_with($token, 'pos:')
            || !$user->hasPermissionTo('finance.report_coa_parity.view', 'web')) {
            throw new AuthorizationException('Akses audit CoA Finance belum diberikan.');
        }
        foreach (['access_portals', 'access_menus', 'user_access_assignments',
            'access_role_menu_permissions', 'access_role_portal_permissions',
            'finance_outlet_company_mappings'] as $table) {
            if (!Schema::hasTable($table)) throw new AuthorizationException('Access Matrix belum siap.');
        }
        $portal = DB::table('access_portals')->where('code', 'finance')
            ->where('is_active', true)->first(['id']);
        $menu = $portal ? DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', 'finance-i16-coa-parity')->where('is_active', true)->first() : null;
        if (!$menu || (string) $menu->permission_view !== 'finance.report_coa_parity.view') {
            throw new AuthorizationException('Audit CoA belum terdaftar di Access Matrix.');
        }
        $assignments = DB::table('user_access_assignments')->where('user_id', $user->getKey())
            ->limit(2)->get(['access_role_id', 'access_level_id']);
        if ($assignments->count() !== 1) throw new AuthorizationException('Assignment Matrix tidak unik.');
        $assignment = $assignments->first();
        $role = (string) $assignment->access_role_id;
        $level = $assignment->access_level_id === null ? null : (string) $assignment->access_level_id;
        foreach ([['access_role_portal_permissions', 'portal_id', (string) $portal->id],
            ['access_role_menu_permissions', 'menu_id', (string) $menu->id]] as [$table, $field, $id]) {
            $rows = DB::table($table)->where('access_role_id', $role)->where($field, $id)
                ->where(static function ($q) use ($level): void {
                    $q->whereNull('access_level_id');
                    if ($level !== null) $q->orWhere('access_level_id', $level);
                })->limit(3)->get(['access_level_id', 'can_view']);
            if ($rows->count() > 2) throw new AuthorizationException('Grant Matrix ambigu.');
            $exact = $level !== null ? $rows->filter(static fn ($r) => (string) ($r->access_level_id ?? '') === $level) : collect();
            $generic = $rows->filter(static fn ($r) => $r->access_level_id === null);
            $grant = $exact->count() === 1 ? $exact->first() : ($exact->isEmpty() && $generic->count() === 1 ? $generic->first() : null);
            if (!$grant || !(bool) $grant->can_view) throw new AuthorizationException('Matrix menolak audit Finance.');
        }
        $scope = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        $allowed = array_values(array_unique(array_map('strval', $scope['outlet_ids'] ?? [])));
        $corporate = (bool) $request->attributes->get('outlet_scope_can_adjust', false)
            && !OutletScope::isLocked($request);
        if (!$corporate) throw new AuthorizationException('Audit parity per PT memerlukan corporate scope berizin.');
        $all = DB::table('finance_outlet_company_mappings')->where('company_code', $company)
            ->where('is_active', true)->distinct()->pluck('outlet_id')
            ->map(static fn ($id): string => (string) $id)->all();
        if (array_diff($all, $allowed)) {
            throw new AuthorizationException('Akses outlet PT tidak lengkap; audit per PT tidak boleh parsial.');
        }
        return [$all, true];
    }

    public function audit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'date_from' => 'required|date_format:Y-m-d',
            'date_to' => 'required|date_format:Y-m-d|after_or_equal:date_from',
            'marking' => 'nullable|in:ALL,MARKING,UNMARKING',
        ]);
        [$allowed, $corporate] = $this->authorizeReport($request, $data['company_code']);
        $result = $this->service->audit($data['company_code'], $data['date_from'],
            $data['date_to'], $data['marking'] ?? 'UNMARKING', $allowed, $corporate);
        return response()->json(['success' => true, 'data' => $result])
            ->header('Cache-Control', 'private, no-store');
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'date_from' => 'required|date_format:Y-m-d',
            'date_to' => 'required|date_format:Y-m-d|after_or_equal:date_from',
            'marking' => 'nullable|in:ALL,MARKING,UNMARKING',
        ]);
    }

    public function preview(Request $request, string $report): JsonResponse
    {
        if (!in_array($report, ['profit-loss','balance-sheet','cash-flow'], true)) abort(404);
        $data = $this->filters($request);
        [$allowed, $corporate] = $this->authorizeReport($request, $data['company_code']);
        $result = $this->service->preview($data['company_code'], $report,
            $data['date_from'], $data['date_to'], $data['marking'] ?? 'UNMARKING',
            $allowed, $corporate);
        return response()->json(['success' => true, 'data' => $result])
            ->header('Cache-Control', 'private, no-store');
    }

    public function ledger(Request $request): JsonResponse
    {
        $data = $this->filters($request) + $request->validate([
            'company_coa_id' => 'required|ulid',
        ]);
        [$allowed, $corporate] = $this->authorizeReport($request, $data['company_code']);
        $result = $this->service->ledger($data['company_code'], $data['company_coa_id'],
            $data['date_from'], $data['date_to'], $data['marking'] ?? 'UNMARKING',
            $allowed, $corporate);
        return response()->json(['success' => true, 'data' => $result])
            ->header('Cache-Control', 'private, no-store');
    }
}
