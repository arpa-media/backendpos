<?php

namespace App\Http\Controllers\Api\V1\Spv;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\V1\HumanResource\HrAttendanceApprovalController;
use App\Services\Backoffice\V17NavigationContextResolver;
use App\Services\HumanResource\HrAttendanceBackofficeScopeService;
use App\Services\UserManagementService;
use App\Support\Auth\UserAuthContextResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** S05: SPV-only gateway into the existing HR absence approval workflow. */
final class SpvAttendanceApprovalController extends Controller
{
    private const MENU = 'spv-s05-approval-absen';

    public function __construct(
        private readonly UserManagementService $users,
        private readonly UserAuthContextResolver $authContext,
        private readonly V17NavigationContextResolver $navigation,
        private readonly HrAttendanceBackofficeScopeService $hrScope,
        private readonly HrAttendanceApprovalController $hr,
    ) {}

    private function boundary(Request $request, bool $approve = false): array
    {
        $user = $request->user();
        if (! $user || ! $user->is_active || strtoupper((string) ($user->currentAccessToken()?->name ?? '')) === 'POS') {
            throw new AccessDeniedHttpException('Login Backoffice aktif diperlukan.');
        }

        $access = (array) ($this->users->currentSessionSnapshot($user)['access'] ?? []);
        $portal = collect($access['portals'] ?? [])->first(fn ($item) => ($item['code'] ?? '') === 'spv');
        $menu = collect($access['menus'] ?? [])->first(fn ($item) =>
            ($item['code'] ?? '') === self::MENU && ($item['portal_code'] ?? '') === 'spv');
        if (empty($portal['can_view']) || empty($menu['can_view']) || ($approve && empty($menu['can_create']))) {
            throw new AccessDeniedHttpException('Access Matrix SPV tidak mengizinkan tindakan ini.');
        }

        // S05 deliberately requires a concrete HR-assigned outlet for ALL roles,
        // including ADMIN. Scope ALL, the client-selected outlet and PT headers
        // can never expand an SPV approval into corporate/another outlet.
        $actorScope = $this->authContext->resolve($user);
        $outletId = (string) ($actorScope['resolved_outlet_id'] ?? '');
        if (empty($actorScope['has_assignment']) || ($actorScope['auth_source'] ?? '') !== 'hr'
            || strtolower((string) ($actorScope['resolved_outlet_type'] ?? '')) !== 'outlet'
            || $outletId === '') {
            throw new AccessDeniedHttpException('Approval SPV memerlukan assignment HR pada outlet aktif.');
        }
        $assignmentValid = DB::table('assignments')->where('employee_id', (string) ($user->employee?->id ?? ''))
            ->where('outlet_id', $outletId)
            ->where(fn ($query) => $query->whereNull('start_date')->orWhereDate('start_date', '<=', today('Asia/Jakarta')))
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', today('Asia/Jakarta')))
            ->where(fn ($query) => $query->whereNull('status')->orWhereNotIn('status', ['inactive', 'cancelled']))
            ->exists();
        if (! $assignmentValid) {
            throw new AccessDeniedHttpException('Assignment outlet SPV tidak aktif.');
        }

        $companyScope = $this->navigation->resolveCompanyScope($user);
        $tkjIds = collect($companyScope['outlet_ids_by_company'] ?? [])->only(['BKJB', 'MDMF'])
            ->flatMap(fn ($ids) => (array) $ids)->map(fn ($id) => (string) $id)->all();
        $outletExists = DB::table('outlets')->where('id', $outletId)->where('is_active', true)
            ->whereRaw("LOWER(COALESCE(type, 'outlet')) = 'outlet'")->exists();
        if (! $outletExists || ! in_array($outletId, $tkjIds, true)
            || ! in_array($outletId, $this->hrScope->allowedOutletIds($request), true)) {
            throw new AccessDeniedHttpException('Outlet assignment SPV tidak termasuk PT TKJ yang diizinkan.');
        }
        $requested = trim((string) $request->input('outlet_id', ''));
        if ($requested !== '' && $requested !== $outletId) {
            throw new AccessDeniedHttpException('Hanya outlet penugasan SPV yang dapat dipilih.');
        }

        return ['outlet_ids' => [$outletId], 'can_approve' => ! empty($menu['can_create'])];
    }

    public function options(Request $request)
    {
        $scope = $this->boundary($request);
        return $this->hr->spvAbsenceOptions($request, $scope['outlet_ids'], $scope['can_approve']);
    }

    public function index(Request $request)
    {
        $scope = $this->boundary($request);
        return $this->hr->spvAbsenceIndex($request, $scope['outlet_ids'], $scope['can_approve']);
    }

    public function decide(Request $request, string $attendanceId)
    {
        $scope = $this->boundary($request, true);
        return $this->hr->spvAbsenceDecision($request, $attendanceId, $scope['outlet_ids']);
    }
}
