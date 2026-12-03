<?php

namespace App\Services\Purchasing;

use App\Models\Purchasing\FundRequest;
use App\Models\User;
use App\Services\Security\ErpFixV1I10MatrixAuthority;
use App\Support\Auth\UserAuthContextResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FundRequestApprovalPolicy
{
    public function __construct(private readonly UserAuthContextResolver $authContextResolver)
    {
    }

    /** @return array<string, mixed> */
    public function evaluate(User $user, FundRequest $request): array
    {
        $identity = $this->identity($user);
        $authority = app(ErpFixV1I10MatrixAuthority::class);
        $allowed = false;
        $reason = null;

        $v17Context = null;
        // Guard first: legacy admin/name/permission bypass must not approve a governed TKJ Chamber.
        if ($request->approval_route === FundRequest::APPROVAL_EXECUTIVE
            && V17ExecutiveApprovalGuard::isGovernedChamber((string) $request->chamber_code)) {
            $v17Decision = app(V17ExecutiveApprovalGuard::class)->evaluate($user, $request);
            $allowed = (bool) $v17Decision['allowed'];
            $reason = $v17Decision['reason'];
            $v17Context = $v17Decision['context'];
        } elseif ($request->approval_route === FundRequest::APPROVAL_EXECUTIVE) {
            $actorChamber = $this->normalizeChamber((string) ($identity['chamber_name'] ?? ''));
            $requestChamber = $this->normalizeChamber((string) $request->chamber_code);
            // V18-I05-REQUEST-WITHOUT-PRICE: chamber membership alone must never approve.
            // Legacy route requires the explicit stage permission in Matrix AND
            // its canonical web Spatie materialization; role/name is never enough.
            $isSameChamber = $actorChamber !== '' && $actorChamber === $requestChamber;
            $hasApprovalPermission = $authority->hasMatrixPermission($user, 'purchasing.fund_request.approve_chamber')
                || $authority->hasMatrixPermission($user, 'purchasing.fund_request.approve_executive');
            $hasScope = $authority->hasDocumentScope($user, $request->company_code, $request->outlet_id,
                $request->request_date?->toDateString());
            $allowed = $hasApprovalPermission && $hasScope
                && ($isSameChamber || $authority->isAdministrator($user));
            if (! $allowed) {
                $reason = ! $hasApprovalPermission
                    ? 'Permission approval legacy belum aktif pada Access Matrix dan Spatie web.'
                    : (! $hasScope ? 'Scope PT/outlet pengajuan tidak sesuai assignment akun.'
                        : 'Approval hanya untuk Chamber yang sama atau ADMIN/DEFAULT yang memiliki permission tahap ini.');
            }
        } elseif ($request->approval_route === FundRequest::APPROVAL_SPV_OUTLET) {
            $context = $this->authContextResolver->resolve($user);
            $resolvedOutletId = (string) ($context['resolved_outlet_id'] ?? '');
            $isMatchingOutlet = $resolvedOutletId !== '' && $resolvedOutletId === (string) $request->outlet_id;
            $isSpv = $authority->hasMatrixPermission($user, 'purchasing.fund_request.approve_stock');

            $allowed = $isSpv && $isMatchingOutlet;
            if (! $allowed) {
                $reason = ! $isSpv
                    ? 'Approval Stock Request hanya untuk SPV outlet.'
                    : 'SPV hanya dapat menyetujui Stock Request untuk outlet penugasannya.';
            }
        } else {
            $reason = 'Approval route dokumen tidak dikenali.';
        }

        return [
            'allowed' => $allowed,
            'reason' => $reason,
            'route' => (string) $request->approval_route,
            'requirement_label' => $request->approval_route === FundRequest::APPROVAL_SPV_OUTLET
                ? 'SPV Outlet'
                : ('Chamber ' . $this->chamberLabel((string) $request->chamber_code)),
            'actor_identity' => $identity,
            'v17_approval_context' => $v17Context,
        ];
    }

    /** @return array<string, mixed> */
    public function identity(User $user): array
    {
        $user->loadMissing(['outlet', 'employee.assignment.outlet', 'accessAssignment.role', 'accessAssignment.level']);
        $hr = null;

        if (Schema::hasTable('HR_squads')) {
            $hr = DB::table('HR_squads')
                ->whereNull('deleted_at')
                ->where(function ($query) use ($user): void {
                    $hasCondition = false;
                    foreach (['nisj' => $user->nisj, 'username' => $user->username, 'email' => $user->email] as $column => $value) {
                        $value = trim((string) $value);
                        if ($value === '') {
                            continue;
                        }
                        $hasCondition ? $query->orWhere($column, $value) : $query->where($column, $value);
                        $hasCondition = true;
                    }
                    if (! $hasCondition) {
                        $query->whereRaw('1 = 0');
                    }
                })
                ->first();
        }

        return [
            'user_id' => (string) $user->id,
            'name' => (string) $user->name,
            'nisj' => $user->nisj,
            'access_role' => $user->accessAssignment?->role?->code,
            'access_level' => $user->accessAssignment?->level?->code,
            'role_title' => $user->employee?->assignment?->role_title,
            'outlet_id' => $user->employee?->assignment?->outlet_id ?: $user->outlet_id,
            'outlet_name' => $user->employee?->assignment?->outlet?->name ?: $user->outlet?->name,
            'chamber_name' => $hr?->chamber_name,
            'division_name' => $hr?->division_name,
            'position_name' => $hr?->position_name,
        ];
    }


    private function normalizeChamber(string $value): string
    {
        $code = trim((string) preg_replace('/[^A-Z0-9]+/', '_', strtoupper(trim($value))), '_');
        return match ($code) {
            'OPERASIONAL', 'OPERATIONS', 'OPERATION', 'OPERATIONAL_CHAMBER', 'CHAMBER_OPERATIONAL' => 'OPERATIONAL',
            'HUMAN_RESOURCES', 'HR', 'HRD', 'CHAMBER_HR' => 'HUMAN_RESOURCE',
            'GENERAL_AFFAIRS', 'GA', 'CHAMBER_GA' => 'GENERAL_AFFAIR',
            'BRANDING' => 'BRAND',
            default => $code,
        };
    }

    private function chamberLabel(string $value): string
    {
        $code = $this->normalizeChamber($value);
        return $code === '' ? '-' : ucwords(strtolower(str_replace('_', ' ', $code)));
    }

}
