<?php

namespace App\Http\Controllers\Api\V1\Spv;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Backoffice\V17NavigationContextResolver;
use App\Services\ReportService;
use App\Services\UserManagementService;
use App\Support\CashierReportRuntimeCache;
use App\Support\OutletScope;
use App\Support\TransactionDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** I12 SPV read-only reports. No proxies to unrestricted legacy report endpoints. */
final class SpvI12Controller extends Controller
{
    private const MENUS = [
        'cashier' => 'spv-i12-cashier-report',
        'overhandle' => 'spv-i12-overhandle',
        'petty-cash' => 'spv-i12-petty-cash',
        'kpi-squad' => 'spv-i12-kpi-squad',
    ];

    public function __construct(
        private readonly UserManagementService $users,
        private readonly V17NavigationContextResolver $navigation,
        private readonly ReportService $reports,
        private readonly CashierReportRuntimeCache $cashierCache,
    ) {}

    private function assertMenu(Request $request, string $menu): void
    {
        if (!isset(self::MENUS[$menu])) abort(404);
        $user = $request->user();
        if (!$user || strtoupper((string) ($user->currentAccessToken()?->name ?? '')) === 'POS') {
            throw new AccessDeniedHttpException('Login Backoffice diperlukan.');
        }
        $snapshot = $this->users->currentSessionSnapshot($user);
        $access = (array) ($snapshot['access'] ?? []);
        $portal = collect($access['portals'] ?? [])->first(fn ($p) => ($p['code'] ?? '') === 'spv');
        $entry = collect($access['menus'] ?? [])->first(fn ($m) =>
            ($m['code'] ?? '') === self::MENUS[$menu] && ($m['portal_code'] ?? '') === 'spv'
        );
        if (empty($portal['can_view']) || empty($entry['can_view'])) {
            throw new AccessDeniedHttpException('Access Matrix SPV tidak mengizinkan laporan ini.');
        }
    }

    /** Server-authoritative PT/outlet selection (same contract as I11). */
    private function outletContext(Request $request): array
    {
        $user = $request->user();
        $companies = $this->navigation->resolveCompanyScope($user);
        $allowed = collect($companies['outlet_ids_by_company'] ?? [])
            ->only(['BKJB', 'MDMF'])->flatMap(fn ($ids) => (array) $ids)
            ->map(fn ($id) => (string) $id)->filter()->unique()->values()->all();
        $snapshot = $this->users->currentSessionSnapshot($user);
        $role = strtoupper((string) data_get($snapshot, 'access.role.code', ''));
        $privileged = $user->hasAnyRole(['admin','administrator','executive']) || in_array($role, ['ADMIN', 'EXECUTIVE'], true);
        // Executive should have the same open-all TKJ overview as Admin after
        // Access Matrix verification, even without an HR outlet assignment.
        if ($privileged && Schema::hasTable('finance_outlet_company_mappings')) {
            $mappedQuery = DB::table('finance_outlet_company_mappings as m')
                ->join('outlets as o', 'o.id', '=', 'm.outlet_id')
                ->where('m.is_active', true)->whereIn('m.company_code', ['BKJB','MDMF']);
            if (Schema::hasColumn('outlets', 'is_active')) $mappedQuery->where('o.is_active', true);
            $mapped = $mappedQuery->pluck('m.outlet_id')->map(fn ($id) => (string) $id)->all();
            $allowed = array_values(array_unique(array_merge($allowed, $mapped)));
        }
        $bound = trim((string) (OutletScope::id($request) ?: ($user->outlet_id ?? '')));
        $locked = OutletScope::isLocked($request) || !$privileged;
        if ($locked) {
            if ($bound === '' && count($allowed) === 1) $bound = $allowed[0];
            $allowed = $bound !== '' && in_array($bound, $allowed, true) ? [$bound] : [];
        }
        if ($allowed === []) throw new AccessDeniedHttpException('Outlet SPV belum terotorisasi pada PT/HR.');
        $outlets = DB::table('outlets')->whereIn('id', $allowed)
            ->where(fn ($q) => $q->whereNull('type')->orWhereRaw('LOWER(type) = ?', ['outlet']))
            ->orderBy('name')->get(['id', 'name', 'timezone']);
        if ($outlets->isEmpty()) throw new AccessDeniedHttpException('Outlet SPV tidak tersedia.');
        $validIds = $outlets->pluck('id')->map(fn ($id) => (string) $id)->all();
        $requested = trim((string) $request->query('outlet_id', ''));
        if ($requested !== '' && !in_array($requested, $validIds, true)) {
            throw new AccessDeniedHttpException('Outlet berada di luar scope SPV yang diotorisasi.');
        }
        $selected = $requested !== '' ? $requested : $validIds[0];
        $current = $outlets->first(fn ($row) => (string) $row->id === $selected);
        return [
            'outlets' => $outlets->map(fn ($row) => ['id'=>(string) $row->id, 'name'=>(string) $row->name])->values()->all(),
            'selected' => $selected,
            'locked' => $locked,
            'timezone' => TransactionDate::normalizeTimezone((string) ($current->timezone ?? ''), TransactionDate::appTimezone()),
        ];
    }

    public function context(Request $request, string $menu)
    {
        $this->assertMenu($request, $menu);
        return ApiResponse::ok($this->outletContext($request));
    }

    /** ERP-V5-I04: reusable view-only portal/menu/outlet authority for SPV request history. */
    public function viewContext(Request $request, string $menu): array
    {
        $this->assertMenu($request, $menu);
        return $this->outletContext($request);
    }

    /** I09: grant create only when both existing SPV view and explicit Access Matrix Create are true. */
    public function inputContext(Request $request, string $menu): array
    {
        if (!in_array($menu, ['overhandle', 'petty-cash'], true)) abort(404);
        $this->assertMenu($request, $menu);
        $snapshot = $this->users->currentSessionSnapshot($request->user());
        $entry = collect(data_get($snapshot, 'access.menus', []))->first(fn($m) =>
            ($m['code'] ?? '') === self::MENUS[$menu] && ($m['portal_code'] ?? '') === 'spv'
        );
        if (empty($entry['can_create'])) {
            throw new AccessDeniedHttpException('Izin Create menu SPV belum diaktifkan pada Access Matrix.');
        }
        return $this->outletContext($request);
    }

    private function dates(Request $request, array $scope, int $limitDays, bool $single = false): array
    {
        $values = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $today = TransactionDate::businessTodayDateString($scope['timezone']);
        $from = CarbonImmutable::createFromFormat('Y-m-d', $values['date'] ?? $values['date_from'] ?? $today, $scope['timezone'])->startOfDay();
        $to = $single ? $from : CarbonImmutable::createFromFormat('Y-m-d', $values['date_to'] ?? $from->toDateString(), $scope['timezone'])->startOfDay();
        if ($from->greaterThan($to) || $from->diffInDays($to) > $limitDays) {
            throw ValidationException::withMessages(['date_to' => ["Periode maksimal {$limitDays} hari dan tanggal akhir tidak boleh lebih awal."]]);
        }
        return [$from->toDateString(), $to->toDateString()];
    }

    public function cashier(Request $request)
    {
        $this->assertMenu($request, 'cashier');
        $scope = $this->outletContext($request);
        [$from, $to] = $this->dates($request, $scope, 7);
        $params = [
            'date_from'=>$from, 'date_to'=>$to, 'scope_outlet_ids'=>[$scope['selected']],
            'scope_timezone'=>$scope['timezone'], 'outlet_filter'=>$scope['selected'],
            'outlet_scope_name'=>collect($scope['outlets'])->firstWhere('id', $scope['selected'])['name'] ?? '',
        ];
        $result = $this->cashierCache->remember('spv-i12-cashiers', $params, $scope['selected'],
            (string) $request->user()->getAuthIdentifier(),
            fn () => $this->reports->cashierReportCashiers($params, $scope['selected']));
        return ApiResponse::ok(['scope'=>$scope, 'report'=>$result]);
    }

    public function cashierDetail(Request $request, string $cashierId)
    {
        $this->assertMenu($request, 'cashier');
        if (strlen($cashierId) > 80) abort(422, 'Cashier ID tidak valid.');
        $scope = $this->outletContext($request);
        [$from, $to] = $this->dates($request, $scope, 7);
        $params = [
            'date_from'=>$from,'date_to'=>$to,'scope_outlet_ids'=>[$scope['selected']],
            'scope_timezone'=>$scope['timezone'],'outlet_filter'=>$scope['selected'],
            'cashier_id'=>$cashierId,
        ];
        $result = $this->cashierCache->remember('spv-i12-detail', $params, $scope['selected'],
            (string) $request->user()->getAuthIdentifier(),
            fn () => $this->reports->cashierReport($params, $scope['selected']));
        // Keep report contract; note: detail endpoint is only invoked after explicit click.
        return ApiResponse::ok(['scope'=>$scope, 'report'=>$result]);
    }

    public function overhandle(Request $request)
    {
        $this->assertMenu($request, 'overhandle');
        $scope = $this->outletContext($request);
        [$from, $to] = $this->dates($request, $scope, 31);
        if (!Schema::hasTable('finance_overhandle_reports')) {
            return ApiResponse::ok(['scope'=>$scope, 'items'=>[], 'message'=>'Tabel Overhandle belum tersedia.']);
        }
        $rows = DB::table('finance_overhandle_reports')
            ->where('outlet_id', $scope['selected'])->whereBetween('business_date', [$from, $to])
            ->orderByDesc('business_date')->orderBy('shift_type')
            ->get(['id','business_date','shift_type','snapshot_time','tkj_pos_total','actual_total','difference_total','note','updated_at']);
        $payments = $rows->isNotEmpty() && Schema::hasTable('finance_overhandle_report_payments')
            ? DB::table('finance_overhandle_report_payments')->whereIn('report_id', $rows->pluck('id'))
                ->orderBy('sort_order')->get(['report_id','payment_method_name','tkj_pos_amount','actual_amount','difference_amount','note'])->groupBy('report_id')
            : collect();
        return ApiResponse::ok(['scope'=>$scope, 'items'=>$rows->map(fn ($r) => [
            'id'=>$r->id,'date'=>(string)$r->business_date,'shift_type'=>$r->shift_type,
            'snapshot_time'=>$r->snapshot_time,'tkj_pos_total'=>(float)$r->tkj_pos_total,
            'actual_total'=>(float)$r->actual_total,'difference_total'=>(float)$r->difference_total,
            'note'=>$r->note,'updated_at'=>$r->updated_at,
            'payment_methods'=>collect($payments->get($r->id, collect()))->map(fn ($p) => [
                'name'=>$p->payment_method_name,'tkj_pos'=>(float)$p->tkj_pos_amount,
                'actual'=>(float)$p->actual_amount,'difference'=>(float)$p->difference_amount,'note'=>$p->note,
            ])->all(),
        ])->values()->all()]);
    }

    public function pettyCash(Request $request)
    {
        $this->assertMenu($request, 'petty-cash');
        $scope = $this->outletContext($request);
        [$from, $to] = $this->dates($request, $scope, 31);
        if (!Schema::hasTable('finance_expense_reports')) {
            return ApiResponse::ok(['scope'=>$scope, 'items'=>[], 'message'=>'Tabel Petty Cash belum tersedia.']);
        }
        $reports = DB::table('finance_expense_reports')->where('outlet_id', $scope['selected'])
            ->whereBetween('business_date', [$from, $to])->orderByDesc('business_date')
            ->get(['id','business_date','opening_balance','opening_source','note']);
        $rows = ($reports->isNotEmpty() && Schema::hasTable('finance_expense_report_items'))
            ? DB::table('finance_expense_report_items')->whereIn('report_id', $reports->pluck('id'))
                ->orderBy('entry_time')->get(['report_id','entry_time','description','coa_code','amount','marking','note'])
                ->groupBy('report_id') : collect();
        return ApiResponse::ok(['scope'=>$scope, 'items'=>$reports->map(function ($r) use ($rows) {
            $entries = collect($rows->get($r->id, collect()))->map(fn ($x) => [
                'time'=>(string)$x->entry_time,'description'=>$x->description,'coa_code'=>$x->coa_code,
                'amount'=>(float)$x->amount,'marking'=>$x->marking,'note'=>$x->note,
            ])->values();
            return ['date'=>(string)$r->business_date,'opening_balance'=>(float)$r->opening_balance,
                'opening_source'=>$r->opening_source,'note'=>$r->note,
                'total_expense'=>(float)$entries->sum('amount'),
                'closing_balance'=>(float)$r->opening_balance - (float)$entries->sum('amount'),
                'entries'=>$entries->all()];
        })->values()->all()]);
    }

    public function kpiSquad(Request $request)
    {
        $this->assertMenu($request, 'kpi-squad');
        $scope = $this->outletContext($request);
        [$from, $to] = $this->dates($request, $scope, 31);
        if (!Schema::hasTable('HR_kpi_daily_reviews')) {
            return ApiResponse::ok(['scope'=>$scope,'items'=>[], 'message'=>'Tabel KPI Squad belum tersedia.']);
        }
        $reviews = DB::table('HR_kpi_daily_reviews')
            ->where('outlet_id', $scope['selected'])->whereBetween('review_date', [$from, $to])
            ->orderByDesc('review_date')->get(['id','review_date','status','revision','notes','locked_at']);
        $entries = ($reviews->isNotEmpty() && Schema::hasTable('HR_kpi_daily_entries'))
            ? DB::table('HR_kpi_daily_entries')->whereIn('review_id', $reviews->pluck('id'))
                ->orderBy('name_snapshot')->get(['review_id','nisj_snapshot','name_snapshot','division_snapshot','raw_score','max_score','normalized_percent'])->groupBy('review_id')
            : collect();
        return ApiResponse::ok(['scope'=>$scope, 'items'=>$reviews->map(fn ($r) => [
            'date'=>(string)$r->review_date,'status'=>$r->status,'revision'=>$r->revision,
            'notes'=>$r->notes,'locked_at'=>$r->locked_at,
            'entries'=>collect($entries->get($r->id, collect()))->map(fn ($e) => [
                'nisj'=>$e->nisj_snapshot,'name'=>$e->name_snapshot,'division'=>$e->division_snapshot,
                'score'=>(float)$e->raw_score,'max_score'=>(float)$e->max_score,
                'percent'=>(float)$e->normalized_percent,
            ])->values()->all(),
        ])->values()->all()]);
    }
}
