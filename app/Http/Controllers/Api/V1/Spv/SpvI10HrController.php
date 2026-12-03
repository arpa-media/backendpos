<?php

namespace App\Http\Controllers\Api\V1\Spv;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Backoffice\V17NavigationContextResolver;
use App\Services\HumanResource\HrAttendanceReportService;
use App\Services\HumanResource\HrPunishmentService;
use App\Services\UserManagementService;
use App\Services\Warehouse\HousemadeSpvScopeService;
use App\Support\OutletScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** I10 isolated SPV HR gateway. Never proxy unrestricted HR edit/delete or approval routes. */
final class SpvI10HrController extends Controller
{
    private const MENUS = [
        'schedule' => 'spv-i10-schedule',
        'late' => 'spv-i10-late',
        'punishment' => 'spv-i10-punishment',
    ];
    private const HOUSEMADE_MENUS = [
        'schedule' => 'housemade-spv-s06-schedule',
        'late' => 'housemade-spv-s06-late',
    ];

    public function __construct(
        private readonly UserManagementService $users,
        private readonly V17NavigationContextResolver $navigation,
        private readonly HrAttendanceReportService $lateReports,
        private readonly HrPunishmentService $punishments,
    ) {}

    private function isHousemade(Request $request): bool
    {
        return $request->is('api/v1/warehouse/spv/i10/*');
    }

    private function menuCode(Request $request, string $menu): string
    {
        $catalog = $this->isHousemade($request) ? self::HOUSEMADE_MENUS : self::MENUS;
        if (! isset($catalog[$menu])) abort(404);
        return $catalog[$menu];
    }

    private function menuPortal(Request $request): string
    {
        return $this->isHousemade($request) ? 'warehouse-operations' : 'spv';
    }

    private function authorizeMenu(Request $request, string $menu, bool $create = false): void
    {
        $menuCode = $this->menuCode($request, $menu);
        $portalCode = $this->menuPortal($request);
        $user = $request->user();
        if (!$user || strtoupper((string)($user->currentAccessToken()?->name ?? '')) === 'POS') {
            throw new AccessDeniedHttpException('Login Backoffice diperlukan.');
        }
        $snapshot = $this->users->currentSessionSnapshot($user);
        $access = (array)($snapshot['access'] ?? []);
        $portal = collect($access['portals'] ?? [])->first(fn($p) => ($p['code'] ?? '') === $portalCode);
        $entry = collect($access['menus'] ?? [])->first(fn($m) =>
            ($m['code'] ?? '') === $menuCode && ($m['portal_code'] ?? '') === $portalCode
        );
        if (empty($portal['can_view']) || empty($entry['can_view']) || ($create && empty($entry['can_create']))) {
            throw new AccessDeniedHttpException('Access Matrix SPV tidak mengizinkan tindakan ini.');
        }
    }

    /** Bind every request to server-authorized company/outlet. Client outlet or company is never an authority. */
    private function scope(Request $request): array
    {
        if ($this->isHousemade($request)) {
            // APB assignment is resolved independently of the TKJ admin scope.
            return app(HousemadeSpvScopeService::class)->resolve($request);
        }
        $user = $request->user();
        $companies = $this->navigation->resolveCompanyScope($user);
        $allowed = collect($companies['outlet_ids_by_company'] ?? [])
            ->only(['BKJB', 'MDMF'])->flatMap(fn($ids) => (array)$ids)
            ->map(fn($id) => (string)$id)->filter()->unique()->values()->all();
        $snapshot = $this->users->currentSessionSnapshot($user);
        $role = strtoupper((string)data_get($snapshot, 'access.role.code', ''));
        $privileged = $user->hasAnyRole(['admin', 'administrator', 'executive']) || in_array($role, ['ADMIN','EXECUTIVE'], true);
        $bound = trim((string)(OutletScope::id($request) ?: ($user->outlet_id ?? '')));
        $locked = OutletScope::isLocked($request) || !$privileged;
        if ($locked) {
            if ($bound === '' && count($allowed) === 1) $bound = $allowed[0];
            $allowed = $bound !== '' && in_array($bound, $allowed, true) ? [$bound] : [];
        }
        if ($allowed === []) throw new AccessDeniedHttpException('Outlet SPV belum terotorisasi.');
        $outlets = DB::table('outlets')->whereIn('id', $allowed)
            ->where(fn($q) => $q->whereNull('type')->orWhereRaw('LOWER(type) = ?', ['outlet']))
            ->orderBy('name')->get(['id', 'name', 'code', 'timezone']);
        $ids = $outlets->pluck('id')->map(fn($id) => (string)$id)->all();
        $requested = trim((string)$request->input('outlet_id', ''));
        if ($requested !== '' && !in_array($requested, $ids, true)) {
            throw new AccessDeniedHttpException('Outlet di luar scope SPV.');
        }
        if ($ids === []) throw new AccessDeniedHttpException('Outlet SPV tidak tersedia.');
        $selected = $requested !== '' ? $requested : $ids[0];
        return [
            'outlets' => $outlets->map(fn($o) => ['id'=>(string)$o->id,'name'=>(string)$o->name,'code'=>(string)($o->code ?? '')])->values()->all(),
            'selected' => $selected,
            'locked' => $locked,
        ];
    }

    private function checkEmployee(string $employeeId, string $outletId, string $date): void
    {
        $valid = DB::table('assignments as a')
            ->join('employees as e', 'e.id', '=', 'a.employee_id')
            ->where('a.employee_id', $employeeId)->where('a.outlet_id', $outletId)
            ->where(fn($q) => $q->whereNull('a.start_date')->orWhereDate('a.start_date', '<=', $date))
            ->where(fn($q) => $q->whereNull('a.end_date')->orWhereDate('a.end_date', '>=', $date))
            ->where(fn($q) => $q->whereNull('a.status')->orWhereNotIn('a.status', ['inactive','cancelled']))
            ->whereExists(function($q) {
                $q->selectRaw('1')->from('HR_squads as hs')->whereNull('hs.deleted_at')
                    ->whereRaw("LOWER(TRIM(COALESCE(hs.status, 'active'))) = 'active'")
                    ->whereRaw("TRIM(COALESCE(e.nisj, '')) <> '' AND LOWER(TRIM(hs.nisj)) = LOWER(TRIM(e.nisj))");
            })->exists();
        if (!$valid) throw ValidationException::withMessages(['employee_id' => ['Squad tidak aktif atau tidak memiliki penugasan pada outlet/tanggal tersebut.']]);
    }

    private function employees(string $outletId, string $date): array
    {
        return DB::table('assignments as a')->join('employees as e','e.id','=','a.employee_id')
            ->where('a.outlet_id', $outletId)
            ->where(fn($q) => $q->whereNull('a.start_date')->orWhereDate('a.start_date', '<=', $date))
            ->where(fn($q) => $q->whereNull('a.end_date')->orWhereDate('a.end_date', '>=', $date))
            ->where(fn($q) => $q->whereNull('a.status')->orWhereNotIn('a.status',['inactive','cancelled']))
            ->orderBy('e.full_name')->limit(500)->get(['e.id', 'e.nisj', 'e.full_name'])
            ->unique('id')->map(fn($e) => ['id'=>(string)$e->id,'nisj'=>(string)$e->nisj,'name'=>(string)$e->full_name])->values()->all();
    }

    public function context(Request $request, string $menu)
    {
        $this->authorizeMenu($request, $menu);
        $scope = $this->scope($request);
        $snapshot = $this->users->currentSessionSnapshot($request->user());
        $menuCode = $this->menuCode($request, $menu);
        $portalCode = $this->menuPortal($request);
        $entry = collect(data_get($snapshot, 'access.menus', []))->first(fn($m) => ($m['code'] ?? '') === $menuCode && ($m['portal_code'] ?? '') === $portalCode);
        $id = $scope['selected'];
        $scope['can_create'] = $menu !== 'late' && !empty($entry['can_create']);
        // ERP-V5-I05: expose the same action flags the backend enforces for calendar mapping.
        if ($menu === 'schedule') {
            $scope['can_edit'] = !empty($entry['can_edit']);
            $scope['can_delete'] = !empty($entry['can_delete']);
        }
        if ($menu === 'schedule') {
            $scope['shifts'] = DB::table('HR_shifts')->where('outlet_id',$id)->whereNull('deleted_at')
                ->where('is_active',true)->orderBy('start_time')->get(['id','name','start_time','end_time'])->all();
        }
        if ($menu !== 'late') {
            $scope['employees'] = $this->employees($id, now('Asia/Makassar')->toDateString());
        }
        return ApiResponse::ok($scope);
    }

    /** ERP-V5-I05: calendar uses the SAME HR_shift_schedules data as HR Mapping Schedule.
     * SPV is authorized via the existing SPV access menu and server-locked outlet scope.
     * Never proxy to the more privileged HR schedule controller. */
    private function i05ScheduleRights(Request $request): array
    {
        $this->authorizeMenu($request, 'schedule');
        $snapshot = $this->users->currentSessionSnapshot($request->user());
        $menuCode = $this->menuCode($request, 'schedule');
        $portalCode = $this->menuPortal($request);
        $menu = collect(data_get($snapshot, 'access.menus', []))->first(fn ($m) =>
            ($m['code'] ?? '') === $menuCode && ($m['portal_code'] ?? '') === $portalCode
        );
        return [
            'create' => !empty($menu['can_create']),
            'update' => !empty($menu['can_edit']),
            'delete' => !empty($menu['can_delete']),
        ];
    }

    /** Keep the same Data Squad identity logic as HR Mapping Schedule (NISJ or user_id). */
    private function i05CheckEmployee(string $employeeId, string $outletId, string $date): void
    {
        if (!Schema::hasTable('HR_squads')) {
            throw ValidationException::withMessages(['employee_id' => ['Data Squad belum tersedia.']]);
        }
        $hasUserId = Schema::hasColumn('HR_squads', 'user_id');
        $valid = DB::table('assignments as a')->join('employees as e', 'e.id', '=', 'a.employee_id')
            ->where('a.employee_id', $employeeId)->where('a.outlet_id', $outletId)
            ->where(fn ($q) => $q->whereNull('a.start_date')->orWhereDate('a.start_date', '<=', $date))
            ->where(fn ($q) => $q->whereNull('a.end_date')->orWhereDate('a.end_date', '>=', $date))
            ->where(fn ($q) => $q->whereNull('a.status')->orWhereNotIn('a.status', ['inactive', 'cancelled']))
            ->whereExists(function ($sq) use ($hasUserId) {
                $sq->selectRaw('1')->from('HR_squads as hs')->whereNull('hs.deleted_at')
                    ->whereRaw("LOWER(TRIM(COALESCE(hs.status, 'active'))) = 'active'")
                    ->where(function ($link) use ($hasUserId) {
                        if ($hasUserId) {
                            $link->where(fn ($byUser) => $byUser->whereNotNull('e.user_id')->whereColumn('hs.user_id', 'e.user_id'));
                        }
                        $method = $hasUserId ? 'orWhereRaw' : 'whereRaw';
                        $link->{$method}("TRIM(COALESCE(e.nisj, '')) <> '' AND LOWER(TRIM(hs.nisj)) = LOWER(TRIM(e.nisj))");
                    });
            })->exists();
        if (!$valid) {
            throw ValidationException::withMessages(['employee_id' => ['Squad bukan pegawai Active di outlet pada tanggal ini.']]);
        }
    }

    public function i05MappingMonth(Request $request)
    {
        $this->i05ScheduleRights($request);
        $scope = $this->scope($request);
        $filters = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $month = CarbonImmutable::createFromFormat('!Y-m-d', $filters['month'].'-01');
        $start = $month->startOfMonth()->toDateString();
        $end = $month->endOfMonth()->toDateString();
        $outletId = $scope['selected'];
        $search = trim((string) ($filters['search'] ?? ''));

        $query = DB::table('assignments as a')->join('employees as e', 'e.id', '=', 'a.employee_id')
            ->where('a.outlet_id', $outletId)
            ->where(fn ($q) => $q->whereNull('a.start_date')->orWhereDate('a.start_date', '<=', $end))
            ->where(fn ($q) => $q->whereNull('a.end_date')->orWhereDate('a.end_date', '>=', $start))
            ->where(fn ($q) => $q->whereNull('a.status')->orWhereNotIn('a.status', ['inactive', 'cancelled']))
            ->when($search !== '', fn ($q) => $q->where(fn ($sub) => $sub
                ->where('e.full_name', 'like', "%{$search}%")
                ->orWhere('e.nisj', 'like', "%{$search}%")
                ->orWhere('a.role_title', 'like', "%{$search}%")))
            ->orderBy('e.full_name')->orderByDesc('a.is_primary');
        if (!Schema::hasTable('HR_squads')) {
            $query->whereRaw('1=0');
        } else {
            $hasUserId = Schema::hasColumn('HR_squads', 'user_id');
            $query->whereExists(function ($sq) use ($hasUserId) {
                $sq->selectRaw('1')->from('HR_squads as hs')->whereNull('hs.deleted_at')
                    ->whereRaw("LOWER(TRIM(COALESCE(hs.status, 'active'))) = 'active'")
                    ->where(function ($link) use ($hasUserId) {
                        if ($hasUserId) {
                            $link->where(fn ($byUser) => $byUser->whereNotNull('e.user_id')->whereColumn('hs.user_id', 'e.user_id'));
                        }
                        $method = $hasUserId ? 'orWhereRaw' : 'whereRaw';
                        $link->{$method}("TRIM(COALESCE(e.nisj, '')) <> '' AND LOWER(TRIM(hs.nisj)) = LOWER(TRIM(e.nisj))");
                    });
            });
        }
        $groups = $query->get([
            'a.employee_id', 'a.role_title', 'a.start_date', 'a.end_date', 'a.is_primary',
            'e.full_name', 'e.nisj',
        ])->groupBy(fn ($row) => (string) $row->employee_id);
        $scheduleRows = $groups->isEmpty() ? collect() : DB::table('HR_shift_schedules')
            ->where('outlet_id', $outletId)
            ->whereIn('employee_id', $groups->keys()->all())
            ->whereBetween('work_date', [$start, $end])
            ->orderBy('work_date')->get();
        $byEmployee = $scheduleRows->groupBy(fn ($row) => (string) $row->employee_id);
        $employees = $groups->map(function ($rows, $employeeId) use ($byEmployee) {
            $primary = $rows->first();
            $periods = $rows->map(fn ($row) => [
                'start_date' => $row->start_date ? (string) $row->start_date : null,
                'end_date' => $row->end_date ? (string) $row->end_date : null,
            ])->values()->all();
            $schedules = ($byEmployee[(string) $employeeId] ?? collect())->map(fn ($row) => [
                'id' => (string) $row->id,
                'work_date' => (string) $row->work_date,
                'schedule_type' => (string) $row->schedule_type,
                'shift_id' => $row->shift_id ? (string) $row->shift_id : null,
                'shift_name' => $row->schedule_type === 'off' ? 'OFF' : (string) ($row->shift_name_snapshot ?? 'Shift'),
                'start_time' => $row->start_time_snapshot ? substr((string) $row->start_time_snapshot, 0, 5) : null,
                'end_time' => $row->end_time_snapshot ? substr((string) $row->end_time_snapshot, 0, 5) : null,
                'notes' => $row->notes,
            ])->values()->all();
            return [
                'employee_id' => (string) $employeeId,
                'full_name' => (string) $primary->full_name,
                'nisj' => (string) ($primary->nisj ?? ''),
                'role_title' => (string) ($primary->role_title ?? ''),
                'assignment_start_date' => $primary->start_date ? (string) $primary->start_date : null,
                'assignment_end_date' => $primary->end_date ? (string) $primary->end_date : null,
                'assignment_periods' => $periods,
                'schedules' => $schedules,
            ];
        })->values()->all();
        return ApiResponse::ok([
            'outlet_id' => $outletId, 'month' => $filters['month'], 'employees' => $employees,
            'stats' => [
                'employees' => count($employees),
                'mapped' => $scheduleRows->count(),
                'shift' => $scheduleRows->where('schedule_type', 'shift')->count(),
                'off' => $scheduleRows->where('schedule_type', 'off')->count(),
            ],
        ]);
    }

    public function i05MappingBulk(Request $request)
    {
        $rights = $this->i05ScheduleRights($request);
        if (!$rights['create'] && !$rights['update'] && !$rights['delete']) {
            throw new AccessDeniedHttpException('SPV tidak memiliki izin mengubah Mapping Schedule.');
        }
        $data = $request->validate([
            'outlet_id' => ['required', 'string', 'exists:outlets,id'],
            'employee_id' => ['required', 'string', 'exists:employees,id'],
            'items' => ['required', 'array', 'min:1', 'max:62'],
            'items.*.work_date' => ['required', 'date_format:Y-m-d', 'distinct'],
            'items.*.schedule_type' => ['required', Rule::in(['shift', 'off', 'unmapped'])],
            'items.*.shift_id' => ['nullable', 'string'],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $scope = $this->scope($request);
        $outletId = $scope['selected'];
        $employeeId = (string) $data['employee_id'];
        // Validate every date before entering the transaction. A transferred employee cannot
        // be remapped in another outlet even if the posted outlet_id is forged.
        foreach ($data['items'] as $item) {
            $this->i05CheckEmployee($employeeId, $outletId, $item['work_date']);
            if ($item['schedule_type'] === 'shift') {
                $valid = !empty($item['shift_id']) && DB::table('HR_shifts')
                    ->where('id', $item['shift_id'])->where('outlet_id', $outletId)
                    ->whereNull('deleted_at')->where('is_active', true)->exists();
                if (!$valid) throw ValidationException::withMessages(['items' => ['Shift tidak aktif atau bukan milik outlet SPV.']]);
            }
        }
        $outlet = DB::table('outlets')->where('id', $outletId)->first(['code', 'name', 'timezone']);
        $saved = DB::transaction(function () use ($data, $rights, $outletId, $employeeId, $outlet, $request) {
            $result = [];
            foreach ($data['items'] as $item) {
                $date = (string) $item['work_date'];
                $type = (string) $item['schedule_type'];
                $row = DB::table('HR_shift_schedules')->where('employee_id', $employeeId)
                    ->whereDate('work_date', $date)->lockForUpdate()->first();
                if ($row && (string) ($row->outlet_id ?? '') !== $outletId) {
                    throw ValidationException::withMessages(['items' => ["{$date}: Jadwal berada pada penugasan lain."]]);
                }
                $action = $type === 'unmapped' ? 'delete' : ($row ? 'update' : 'create');
                if ($type === 'unmapped' && !$row) {
                    // Unmapped -> Unmapped is a harmless no-op, but only inside an authorized write request.
                    $result[] = ['work_date' => $date, 'schedule_type' => 'unmapped'];
                    continue;
                }
                if (!$rights[$action]) throw new AccessDeniedHttpException("Izin {$action} Mapping Schedule tidak diberikan.");
                if ($type === 'unmapped') {
                    DB::table('HR_shift_schedules')->where('id', $row->id)->delete();
                    $result[] = ['work_date' => $date, 'schedule_type' => 'unmapped'];
                    continue;
                }
                $shift = $type === 'shift' ? DB::table('HR_shifts')
                    ->where('id', $item['shift_id'])->where('outlet_id', $outletId)
                    ->whereNull('deleted_at')->where('is_active', true)
                    ->first(['id', 'name', 'start_time', 'end_time']) : null;
                if ($type === 'shift' && !$shift) {
                    throw ValidationException::withMessages(['items' => ["{$date}: Shift sudah tidak aktif."]]);
                }
                $payload = [
                    'outlet_id' => $outletId,
                    'schedule_type' => $type,
                    'shift_id' => $shift?->id,
                    'outlet_code_snapshot' => (string) ($outlet->code ?? ''),
                    'outlet_name_snapshot' => (string) ($outlet->name ?? '-'),
                    'outlet_timezone_snapshot' => (string) ($outlet->timezone ?: 'Asia/Jakarta'),
                    'shift_name_snapshot' => $shift?->name,
                    'start_time_snapshot' => $shift?->start_time,
                    'end_time_snapshot' => $shift?->end_time,
                    'is_overnight_snapshot' => $shift ? strcmp((string) $shift->end_time, (string) $shift->start_time) <= 0 : false,
                    'assigned_by_user_id' => $request->user()->id,
                    'mapping_source' => 'manual',
                    'notes' => array_key_exists('notes', $item) ? (trim((string) ($item['notes'] ?? '')) ?: null) : ($row?->notes ?? null),
                    'updated_at' => now(),
                ];
                if ($row) {
                    DB::table('HR_shift_schedules')->where('id', $row->id)->update($payload);
                    $id = (string) $row->id;
                } else {
                    $id = (string) Str::ulid();
                    DB::table('HR_shift_schedules')->insert($payload + [
                        'id' => $id, 'employee_id' => $employeeId, 'work_date' => $date, 'created_at' => now(),
                    ]);
                }
                $result[] = ['id' => $id, 'work_date' => $date, 'schedule_type' => $type];
            }
            return $result;
        }, 3);
        return ApiResponse::ok(['items' => $saved, 'count' => count($saved)], 'Mapping Schedule SPV berhasil disimpan.');
    }

    /** Export the official HR Schedule workbook, but only for SPV scoped outlet. */
    public function i05MappingExport(Request $request, \App\Services\HumanResource\HrScheduleSpreadsheetService $spreadsheet)
    {
        $this->i05ScheduleRights($request);
        $filters = $request->validate([
            'outlet_id' => ['required', 'string', 'exists:outlets,id'],
            'month' => ['required', 'date_format:Y-m'],
        ]);
        $scope = $this->scope($request);
        return $spreadsheet->export($scope['selected'], $filters['month']);
    }

    /** Import via the SAME all-or-nothing HR workbook parser with SPV per-action rights. */
    public function i05MappingImport(Request $request, \App\Services\HumanResource\HrScheduleSpreadsheetService $spreadsheet)
    {
        $rights = $this->i05ScheduleRights($request);
        if (!$rights['create'] && !$rights['update'] && !$rights['delete']) {
            throw new AccessDeniedHttpException('SPV tidak memiliki izin import Mapping Schedule.');
        }
        $filters = $request->validate([
            'outlet_id' => ['required', 'string', 'exists:outlets,id'],
            'month' => ['required', 'date_format:Y-m'],
            'file' => ['required', 'file', 'mimes:xlsx', 'max:15360'],
        ]);
        $scope = $this->scope($request);
        $result = $spreadsheet->import(
            $request->file('file'), $scope['selected'], $filters['month'],
            $request->user()?->id ? (string) $request->user()->id : null,
            $rights['create'], $rights['update'], $rights['delete'],
        );
        if (!($result['success'] ?? false)) {
            return ApiResponse::error(
                'Import Schedule dibatalkan: satu atau lebih baris tidak valid. Tidak ada perubahan database.',
                'SPV_I05_IMPORT_INVALID', 422,
                ['rows' => $result['errors'] ?? []], $result,
            );
        }
        return ApiResponse::ok($result, 'Import Mapping Schedule SPV berhasil.');
    }

    public function i05MappingDelete(Request $request, string $id)
    {
        $rights = $this->i05ScheduleRights($request);
        if (!$rights['delete']) throw new AccessDeniedHttpException('Access Matrix SPV tidak mengizinkan Delete Jadwal.');
        $scope = $this->scope($request);
        $row = DB::table('HR_shift_schedules')->where('id', $id)->first(['id', 'outlet_id', 'employee_id', 'work_date']);
        if (!$row) return ApiResponse::error('Jadwal tidak ditemukan.', 'SPV_SCHEDULE_NOT_FOUND', 404);
        if ((string) $row->outlet_id !== $scope['selected']) {
            throw new AccessDeniedHttpException('Jadwal di luar outlet SPV.');
        }
        $this->i05CheckEmployee((string) $row->employee_id, $scope['selected'], (string) $row->work_date);
        DB::table('HR_shift_schedules')->where('id', $id)->where('outlet_id', $scope['selected'])->delete();
        return ApiResponse::ok(['id' => $id], 'Mapping Schedule dihapus menjadi Unmapped.');
    }

    public function schedules(Request $request)
    {
        $this->authorizeMenu($request, 'schedule');
        $scope = $this->scope($request);
        $filters = $request->validate(['month'=>['required','date_format:Y-m'], 'page'=>['nullable','integer','min:1']]);
        $month = CarbonImmutable::createFromFormat('Y-m-d', $filters['month'].'-01')->startOfDay();
        $rows = DB::table('HR_shift_schedules as s')
            ->join('employees as e','e.id','=','s.employee_id')
            ->where('s.outlet_id', $scope['selected'])
            ->whereBetween('s.work_date', [$month->startOfMonth()->toDateString(),$month->endOfMonth()->toDateString()])
            ->orderBy('s.work_date')->orderBy('e.full_name')
            ->select('s.id','s.employee_id','e.nisj','e.full_name','s.work_date','s.schedule_type','s.shift_name_snapshot','s.start_time_snapshot','s.end_time_snapshot','s.notes')
            ->paginate(25);
        return ApiResponse::ok(['scope'=>$scope,'items'=>$rows->items(),'pagination'=>['page'=>$rows->currentPage(),'last_page'=>$rows->lastPage(),'total'=>$rows->total()]]);
    }

    /** Insert only. Existing employee+date schedule cannot be overwritten or deleted by SPV. */
    public function createSchedule(Request $request)
    {
        $this->authorizeMenu($request, 'schedule', true);
        $scope = $this->scope($request);
        $data = $request->validate([
            'outlet_id'=>['required','string','exists:outlets,id'],
            'employee_id'=>['required','string','exists:employees,id'],
            'work_date'=>['required','date_format:Y-m-d'],
            'schedule_type'=>['required', Rule::in(['shift','off'])],
            'shift_id'=>['nullable','string','required_if:schedule_type,shift'],
            'notes'=>['nullable','string','max:1000'],
        ]);
        $id = $scope['selected'];
        $this->checkEmployee($data['employee_id'], $id, $data['work_date']);
        $shift = null;
        if ($data['schedule_type'] === 'shift') {
            $shift = DB::table('HR_shifts')->where('id',$data['shift_id'])->where('outlet_id',$id)
                ->whereNull('deleted_at')->where('is_active',true)->first(['id','name','start_time','end_time']);
            if (!$shift) throw ValidationException::withMessages(['shift_id'=>['Shift harus aktif dan berada di outlet SPV.']]);
        }
        $outlet = DB::table('outlets')->where('id',$id)->first(['code','name','timezone']);
        if (DB::table('HR_shift_schedules')->where('employee_id',$data['employee_id'])->where('work_date',$data['work_date'])->exists()) {
            throw ValidationException::withMessages(['work_date'=>['Jadwal sudah ada. SPV tidak memiliki akses Edit. Hubungi HR.']]);
        }
        $uid = (string)Str::ulid();
        try {
            DB::table('HR_shift_schedules')->insert([
                'id'=>$uid,'employee_id'=>$data['employee_id'],'outlet_id'=>$id,
                'work_date'=>$data['work_date'],'schedule_type'=>$data['schedule_type'],
                'shift_id'=>$shift?->id,
                'outlet_code_snapshot'=>(string)($outlet->code ?? ''),
                'outlet_name_snapshot'=>(string)($outlet->name ?? '-'),
                'outlet_timezone_snapshot'=>(string)($outlet->timezone ?: 'Asia/Jakarta'),
                'shift_name_snapshot'=>$shift?->name,
                'start_time_snapshot'=>$shift?->start_time,
                'end_time_snapshot'=>$shift?->end_time,
                'is_overnight_snapshot'=>$shift ? (strcmp((string)$shift->end_time,(string)$shift->start_time) <= 0) : false,
                'assigned_by_user_id'=>$request->user()->id,
                'mapping_source'=>'manual',
                'notes'=>trim((string)($data['notes'] ?? '')) ?: null,
                'created_at'=>now(), 'updated_at'=>now(),
            ]);
        } catch (QueryException $e) {
            if (in_array((string)$e->getCode(), ['23000','23505'], true)) {
                throw ValidationException::withMessages(['work_date'=>['Jadwal sudah dibuat oleh pengguna lain. Tidak diubah.']]);
            }
            throw $e;
        }
        return ApiResponse::ok(['id'=>$uid], 'Jadwal baru berhasil ditambahkan.', 201);
    }

    /** Use the HR late calculation, forcing outlet_id before evaluation and rechecking it in the response. */
    public function late(Request $request)
    {
        $this->authorizeMenu($request, 'late');
        $scope = $this->scope($request);
        $data = $request->validate([
            'from'=>['required','date_format:Y-m-d'],
            'to'=>['required','date_format:Y-m-d','after_or_equal:from'],
            'page'=>['nullable','integer','min:1'],
            'per_page'=>['nullable','integer',Rule::in([10,25,50,100])],
        ]);
        if (CarbonImmutable::parse($data['from'])->diffInDays(CarbonImmutable::parse($data['to'])) > 31) {
            throw ValidationException::withMessages(['to'=>['Maksimal 31 hari per request SPV.']]);
        }
        $request->query->set('outlet_id',$scope['selected']);
        $request->query->remove('company_code');
        $data = $this->lateReports->late($request);
        // Defensive output filtering: never leak a row for another outlet if the underlying service changes.
        $data['items'] = array_values(array_filter((array)($data['items'] ?? []), fn($r) => (string)($r['outlet_id'] ?? '') === $scope['selected']));
        return ApiResponse::ok(['scope'=>$scope,'report'=>$data]);
    }

    public function punishment(Request $request)
    {
        $this->authorizeMenu($request, 'punishment');
        $scope = $this->scope($request);
        $filters = $request->validate(['tab'=>['nullable',Rule::in(['violations','warnings'])], 'page'=>['nullable','integer','min:1']]);
        $outlet = $scope['selected'];
        $list = ['outlet_id'=>$outlet, 'page'=>$filters['page'] ?? 1,'per_page'=>25];
        $result = ($filters['tab'] ?? 'violations') === 'warnings'
            ? $this->punishments->warningLetters($request, $list)
            : $this->punishments->violations($request, $list);
        $result['items'] = array_values(array_filter((array)($result['items'] ?? []), fn($row) => (string)($row['outlet_id'] ?? '') === $outlet));
        return ApiResponse::ok(['scope'=>$scope,'result'=>$result]);
    }

    public function createViolation(Request $request)
    {
        $this->authorizeMenu($request, 'punishment', true);
        $scope = $this->scope($request);
        $data = $request->validate([
            'outlet_id'=>['required','string','exists:outlets,id'],
            'employee_id'=>['required','string','exists:employees,id'],
            'violation_date'=>['required','date_format:Y-m-d'],
            'violation_type'=>['required',Rule::in(['late','alpha','manual','kpi','grooming','conduct','other'])],
            'title'=>['required','string','max:200'],
            'description'=>['nullable','string','max:5000'],
            'severity'=>['nullable',Rule::in(['low','medium','high','critical'])],
            'late_minutes'=>['nullable','integer','min:0','max:1440'],
            // ERP-V5-I06: explicit one-step submit; default remains draft for legacy clients.
            'submit'=>['sometimes','boolean'],
        ]);
        $this->checkEmployee($data['employee_id'], $scope['selected'], $data['violation_date']);
        $data['outlet_id'] = $scope['selected'];
        // ERP-V5-I06: create and submit together, so HR receives the report immediately.
        // Existing clients without submit=true still receive their original draft.
        $submit = (bool) ($data['submit'] ?? false);
        $result = DB::transaction(function () use ($request, $data, $submit): array {
            $draft = $this->punishments->reportViolation($request, $data, $request->user());
            return $submit
                ? $this->punishments->submitViolation($request, (string) $draft['id'], $request->user())
                : $draft;
        }, 3);
        return ApiResponse::ok($result, $submit ? 'Laporan pelanggaran dikirim ke HR untuk ditinjau.' : 'Draft pelanggaran berhasil dibuat.', 201);
    }

    public function createWarning(Request $request)
    {
        $this->authorizeMenu($request, 'punishment', true);
        $scope = $this->scope($request);
        $data = $request->validate([
            'outlet_id'=>['required','string','exists:outlets,id'],
            'employee_id'=>['required','string','exists:employees,id'],
            'sp_level'=>['required','integer','min:1','max:3'],
            'issue_date'=>['required','date_format:Y-m-d'],
            'reason'=>['required','string','max:5000'],
            // ERP-V5-I06: optional submission to HR approval, never SPV approval.
            'submit'=>['sometimes','boolean'],
        ]);
        $this->checkEmployee($data['employee_id'], $scope['selected'], $data['issue_date']);
        $data['outlet_id'] = $scope['selected'];
        $data['effective_date'] = $data['issue_date'];
        // ERP-V5-I06: create + submit remains atomic; final approval stays exclusively with HR.
        $submit = (bool) ($data['submit'] ?? false);
        $result = DB::transaction(function () use ($request, $data, $submit): array {
            $draft = $this->punishments->createWarningLetter($request, $data, $request->user());
            return $submit
                ? $this->punishments->submitWarningLetter($request, (string) $draft['id'], $request->user())
                : $draft;
        }, 3);
        return ApiResponse::ok($result, $submit ? 'Pengajuan SP dikirim ke HR untuk ditinjau.' : 'Draft SP berhasil dibuat.', 201);
    }

    /** ERP-V5-I06: only the original reporter can submit their own draft from their outlet. */
    public function submitExistingViolation(Request $request, string $id)
    {
        return $this->submitExistingPunishment($request, 'violations', $id);
    }

    public function submitExistingWarning(Request $request, string $id)
    {
        return $this->submitExistingPunishment($request, 'warnings', $id);
    }

    private function submitExistingPunishment(Request $request, string $kind, string $id)
    {
        $this->authorizeMenu($request, 'punishment', true);
        $scope = $this->scope($request);
        $table = $kind === 'warnings' ? 'HR_warning_letters' : 'HR_violations';
        $result = DB::transaction(function () use ($request, $scope, $kind, $id, $table): array {
            $row = DB::table($table)->where('id', $id)->whereNull('deleted_at')
                ->lockForUpdate()->first(['id', 'outlet_id', 'created_by_user_id', 'status']);
            if (!$row || (string) $row->outlet_id !== (string) $scope['selected']) {
                abort(404); // ERP-V5-I06: do not disclose documents belonging to other outlets.
            }
            if ((string) ($row->created_by_user_id ?? '') !== (string) $request->user()->id) {
                throw new AccessDeniedHttpException('Hanya pembuat laporan yang dapat mengirim draft ini.');
            }
            if (!in_array((string) $row->status, ['draft', 'rejected'], true)) {
                throw ValidationException::withMessages(['status' => ['Hanya draft atau rejected yang dapat dikirim ulang.']]);
            }
            return $kind === 'warnings'
                ? $this->punishments->submitWarningLetter($request, $id, $request->user())
                : $this->punishments->submitViolation($request, $id, $request->user());
        }, 3);
        return ApiResponse::ok($result, 'Dokumen terkirim ke HR untuk ditinjau.');
    }
}
