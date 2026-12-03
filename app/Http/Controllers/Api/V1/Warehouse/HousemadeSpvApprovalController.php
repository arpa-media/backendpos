<?php

namespace App\Http\Controllers\Api\V1\Warehouse;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\HumanResource\HrAttendance;
use App\Services\HumanResource\HrAttendanceApprovalService;
use App\Services\HumanResource\HrAttendancePresentationService;
use App\Services\UserManagementService;
use App\Services\Warehouse\HousemadeSpvScopeService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Housemade SPV approval, scoped to an authorized Warehouse location. */
final class HousemadeSpvApprovalController extends Controller
{
    private const MENU = 'housemade-spv-s06-approval';
    private const TYPE = HrAttendanceApprovalService::TYPE_ABSENCE;

    public function __construct(
        private readonly UserManagementService $users,
        private readonly HousemadeSpvScopeService $scope,
        private readonly HrAttendanceApprovalService $approvals,
        private readonly HrAttendancePresentationService $presentation,
    ) {}

    private function boundary(Request $request, bool $approve = false): array
    {
        $user = $request->user();
        if (! $user) throw new AccessDeniedHttpException('Sesi Backoffice diperlukan.');
        $access = (array) ($this->users->currentSessionSnapshot($user)['access'] ?? []);
        $portal = collect($access['portals'] ?? [])->first(fn ($item) => ($item['code'] ?? '') === 'warehouse-operations');
        $menu = collect($access['menus'] ?? [])->first(fn ($item) =>
            ($item['code'] ?? '') === self::MENU && ($item['portal_code'] ?? '') === 'warehouse-operations');
        if (empty($portal['can_view']) || empty($menu['can_view']) || ($approve && empty($menu['can_create']))) {
            throw new AccessDeniedHttpException('Access Matrix Approval Absen Housemade tidak mengizinkan akses ini.');
        }
        return [...$this->scope->resolve($request), 'can_approve' => ! empty($menu['can_create'])];
    }

    private function capabilities(array $scope): array
    {
        return ['can_view' => true, 'can_spv' => $scope['can_approve'], 'can_hrd' => false, 'can_override_spv' => false];
    }

    public function options(Request $request)
    {
        $scope = $this->boundary($request);
        return ApiResponse::ok([
            'outlets' => $scope['outlets'], 'selected' => $scope['selected'],
            'locked' => $scope['locked'], 'capabilities' => $this->capabilities($scope),
            'final_statuses' => ['pending', 'approved', 'rejected'],
            'stages' => ['all', 'spv', 'hrd', 'completed'],
            'per_page_options' => [10, 25, 50, 100],
        ]);
    }

    public function index(Request $request)
    {
        $scope = $this->boundary($request);
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'outlet_id' => ['nullable', 'string'],
            'search' => ['nullable', 'string', 'max:180'],
            'stage' => ['nullable', Rule::in(['all', 'spv', 'hrd', 'completed'])],
            'final_status' => ['nullable', Rule::in(['pending', 'approved', 'rejected'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', Rule::in([10, 25, 50, 100])],
            'sort_by' => ['nullable', Rule::in(['business_date', 'name', 'nisj', 'outlet', 'spv_status', 'hrd_status', 'final_status', 'updated_at'])],
            'sort_dir' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $today = CarbonImmutable::now('Asia/Jakarta');
        $from = $data['from'] ?? $today->subDays(30)->toDateString();
        $to = $data['to'] ?? $today->toDateString();
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 180) {
            throw ValidationException::withMessages(['to' => 'Maksimal rentang 181 hari.']);
        }
        if (! Schema::hasTable('HR_attendance_approvals') || ! Schema::hasTable('HR_attendances')) {
            return ApiResponse::ok(['items' => [], 'pagination' => [
                'page' => 1, 'per_page' => 25, 'total' => 0, 'last_page' => 1, 'from' => null, 'to' => null,
            ], 'capabilities' => $this->capabilities($scope)]);
        }

        $outletId = $scope['selected'];
        // S06-HF01: reconcile only MISSING approvals in the requested date
        // window. S06 previously re-saved up to 1000 pending records on every
        // list call and could easily exceed the client's 15-second timeout.
        // Keep the operation bounded to the selected authorized Warehouse and to 40 rows.
        HrAttendance::query()->where('approval_required', true)
            ->whereRaw('COALESCE(assignment_outlet_id, checkin_outlet_id) = ?', [$outletId])
            ->where(fn ($q) => $q->whereNull('approval_status')->orWhere('approval_status', '!=', 'approved'))
            ->whereBetween('business_date', [$from, $to])
            ->where('record_status', '!=', 'cancelled')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('HR_attendance_approvals as pending_ap')
                ->whereColumn('pending_ap.attendance_id', 'HR_attendances.id'))
            ->orderByDesc('created_at')->limit(40)->get()
            ->each(fn (HrAttendance $attendance) => $this->approvals->ensureForAttendance($attendance));
        $query = DB::table('HR_attendance_approvals as ap')
            ->join('HR_attendances as a', 'a.id', '=', 'ap.attendance_id')
            ->leftJoin('employees as e', 'e.id', '=', 'a.employee_id')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('outlets as scope_o', 'scope_o.id', '=', DB::raw('COALESCE(a.assignment_outlet_id, a.checkin_outlet_id)'))
            ->leftJoin('outlets as checkin_o', 'checkin_o.id', '=', 'a.checkin_outlet_id')
            ->leftJoin('users as spv_u', 'spv_u.id', '=', 'ap.spv_user_id')
            ->leftJoin('users as hrd_u', 'hrd_u.id', '=', 'ap.hrd_user_id')
            ->where('ap.approval_type', self::TYPE)
            ->whereRaw('COALESCE(a.assignment_outlet_id, a.checkin_outlet_id) = ?', [$outletId])
            ->whereBetween('a.business_date', [$from, $to])->where('a.record_status', '!=', 'cancelled');

        if (filled($data['search'] ?? null)) {
            $needle = '%'.trim((string) $data['search']).'%';
            $query->where(fn ($q) => $q->where('e.full_name', 'like', $needle)
                ->orWhere('e.nisj', 'like', $needle)->orWhere('u.name', 'like', $needle)
                ->orWhere('u.nisj', 'like', $needle)->orWhere('a.checkin_note', 'like', $needle));
        }
        if (filled($data['final_status'] ?? null)) $query->where('ap.final_status', $data['final_status']);
        if (($data['stage'] ?? 'spv') === 'spv') $query->where('ap.spv_status', 'pending');
        elseif (($data['stage'] ?? '') === 'hrd') $query->where('ap.spv_status', 'approved')->where('ap.hrd_status', 'pending');
        elseif (($data['stage'] ?? '') === 'completed') $query->whereIn('ap.final_status', ['approved', 'rejected']);

        $sortMap = [
            'business_date' => 'a.business_date', 'name' => 'e.full_name', 'nisj' => 'e.nisj',
            'outlet' => 'scope_o.name', 'spv_status' => 'ap.spv_status',
            'hrd_status' => 'ap.hrd_status', 'final_status' => 'ap.final_status',
            'updated_at' => 'ap.updated_at',
        ];
        $query->orderBy($sortMap[$data['sort_by'] ?? 'business_date'], $data['sort_dir'] ?? 'desc')
            ->orderBy('a.id');
        $rows = $query->select([
            'a.*', 'e.full_name as employee_name', 'e.nisj as employee_nisj',
            'u.name as user_name', 'u.nisj as user_nisj',
            DB::raw('COALESCE(a.assignment_outlet_id, a.checkin_outlet_id) as scope_outlet_id'),
            'scope_o.code as scope_outlet_code', 'scope_o.name as scope_outlet_name',
            'checkin_o.name as checkin_outlet_name',
            'ap.id as approval_id', 'ap.approval_type', 'ap.spv_status', 'ap.spv_user_id',
            'ap.spv_decided_at', 'ap.spv_note', 'ap.hrd_status', 'ap.hrd_user_id',
            'ap.hrd_decided_at', 'ap.hrd_note', 'ap.final_status',
            'spv_u.name as spv_user_name', 'hrd_u.name as hrd_user_name',
        ])->paginate((int) ($data['per_page'] ?? 25));

        return ApiResponse::ok([
            'items' => collect($rows->items())->map(fn ($row) => $this->presentation->row($row))->values(),
            'pagination' => [
                'page' => $rows->currentPage(), 'per_page' => $rows->perPage(),
                'total' => $rows->total(), 'last_page' => $rows->lastPage(),
                'from' => $rows->firstItem(), 'to' => $rows->lastItem(),
            ],
            'capabilities' => $this->capabilities($scope),
        ]);
    }

    public function decide(Request $request, string $attendanceId)
    {
        $scope = $this->boundary($request, true);
        $data = $request->validate(['status' => ['required', Rule::in(['approved', 'rejected'])],
            'note' => ['nullable', 'string', 'max:2000']]);
        $matches = DB::table('HR_attendances as a')->where('a.id', $attendanceId)
            ->whereRaw('COALESCE(a.assignment_outlet_id, a.checkin_outlet_id) = ?', [$scope['selected']])
            ->exists();
        if (! $matches) throw new AccessDeniedHttpException('Attendance di luar outlet Housemade Anda.');
        try {
            $approval = $this->approvals->spvDecision($attendanceId, self::TYPE,
                $data['status'], $data['note'] ?? null, $request->user());
        } catch (ValidationException $exception) {
            return ApiResponse::error('Persetujuan tidak dapat diproses.', 'HOUSEMADE_SPV_APPROVAL_INVALID', 422, $exception->errors());
        }
        return ApiResponse::ok(['attendance_id' => $attendanceId, 'approval' => [
            'spv_status' => $approval->spv_status, 'hrd_status' => $approval->hrd_status,
            'final_status' => $approval->final_status,
        ]], 'Keputusan SPV disimpan; HRD tetap tahap final.');
    }
}
