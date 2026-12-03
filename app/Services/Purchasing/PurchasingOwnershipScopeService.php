<?php

namespace App\Services\Purchasing;

use App\Models\Purchasing\FundRequest;
use App\Models\User;
use App\Services\Security\ErpFixV1I10MatrixAuthority;
use Illuminate\Database\Eloquent\Builder;

/**
 * ERP POS FINAL I06
 *
 * Canonical privacy boundary for Purchasing applicant-owned documents.
 * Finance and Administrator may see all records. Every other user only sees
 * documents whose canonical Fund Request was created by that same user.
 *
 * Keep this rule in backend query scopes; frontend filtering is never a
 * security boundary.
 */
class PurchasingOwnershipScopeService
{
    public function __construct(private readonly OrderApprovalPolicy $approvalPolicy)
    {
    }

    public function canViewAll(User $user): bool
    {
        $authority = app(ErpFixV1I10MatrixAuthority::class);
        return ($authority->isAdministrator($user)
                && $authority->hasMatrixPermission($user, 'purchasing.fund_request.view'))
            || $this->approvalPolicy->isFinanceActor($user);
    }

    public function scopeFundRequests(Builder $query, User $user): Builder
    {
        if ($this->canViewAll($user)) {
            return $query;
        }

        // V17 Chamber Executive can view only their own documents and the
        // specifically assigned PT/Chamber approval inbox. Never authorize by
        // role-name alone. Legacy FINANCE/ADMIN visibility above is untouched.
        $scopes = app(V17ExecutiveApprovalGuard::class)->approvableScopes($user);
        if ($scopes === []) {
            return $query->where('created_by_user_id', (string) $user->id);
        }
        return $query->where(function ($q) use ($user, $scopes): void {
            $q->where('created_by_user_id', (string) $user->id);
            foreach ($scopes as $scope) {
                $aliases = $scope['chamber_code'] === 'OPERASIONAL'
                    ? ['OPERASIONAL', 'OPERATIONAL'] : [$scope['chamber_code']];
                $q->orWhere(function ($inner) use ($scope, $aliases): void {
                    $inner->where('company_code', $scope['company_code'])
                        ->whereIn('chamber_code', $aliases)
                        ->where('approval_route', FundRequest::APPROVAL_EXECUTIVE);
                });
            }
        });
    }

    public function scopeOrders(Builder $query, User $user): Builder
    {
        if ($this->canViewAll($user)) {
            return $query;
        }

        return $query->whereIn(
            'fund_request_id',
            FundRequest::query()
                ->where('created_by_user_id', (string) $user->id)
                ->select('id')
        );
    }

    /** @return array{mode:string,label:string,can_view_all:bool} */
    public function descriptor(User $user): array
    {
        $canViewAll = $this->canViewAll($user);

        return [
            'mode' => $canViewAll ? 'ALL' : 'OWN',
            'label' => $canViewAll ? 'Semua Pemohon' : 'Permohonan Saya',
            'can_view_all' => $canViewAll,
        ];
    }
}
