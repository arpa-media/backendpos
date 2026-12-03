<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ERP Update V4 I01: bridge the existing primary Access Matrix identity
 * EXECUTIVE / HR to the Purchasing V2 HUMAN_RESOURCE approval scope.
 *
 * This produces ONLY coarse candidate pairs. Final decisions MUST continue
 * through MatrixAccessService + Spatie intersection + anti-self-approval,
 * while transactions and audit remain in the existing I06 engine.
 * No access is granted or saved by this class.
 */
final class FundRequestV2V4I01ExecutiveScopeService
{
    public static function matchesHrAssignment(string $role, string $level): bool
    {
        return strtoupper(trim($role)) === 'EXECUTIVE'
            && in_array(strtoupper(trim($level)), [
                'HR', 'HUMAN_RESOURCE', 'HUMAN RESOURCES', 'HUMAN RESOURCE',
            ], true);
    }

    /** @return Collection<int, object> Each object has company_code and chamber_code. */
    public function hrPairs(User $actor): Collection
    {
        if (!(bool) $actor->is_active) return collect();

        // Read current, active primary role+level from DB, not a client token.
        $assignment = DB::table('user_access_assignments as ua')
            ->join('access_roles as ar', 'ar.id', '=', 'ua.access_role_id')
            ->join('access_levels as al', 'al.id', '=', 'ua.access_level_id')
            ->where('ua.user_id', $actor->getKey())
            ->where('ar.is_active', true)->where('al.is_active', true)
            ->first(['ar.code as role_code', 'al.code as level_code']);
        if (!$assignment || !self::matchesHrAssignment(
            (string) $assignment->role_code, (string) $assignment->level_code)) {
            return collect();
        }

        $today = now('Asia/Makassar')->toDateString();
        // A company membership AND an active V17 Human Resource/Executive
        // chamber assignment are required. A role label alone never exposes
        // every PT; each resulting document is rechecked by the I03 policy.
        return DB::table('v17_user_company_memberships as m')
            ->join('finance_companies as fc', 'fc.code', '=', 'm.company_code')
            ->join('v17_user_company_chambers as uc', 'uc.membership_id', '=', 'm.id')
            ->join('access_roles as cr', 'cr.id', '=', 'uc.access_role_id')
            ->where('m.user_id', $actor->getKey())
            ->where('m.is_active', true)->where('fc.is_active', true)
            ->where('uc.is_active', true)->where('cr.is_active', true)
            ->whereIn('m.company_code', ['BKJB', 'MDMF', 'APB'])
            ->whereIn('uc.chamber_code', ['HUMAN_RESOURCE', 'EXECUTIVE'])
            ->whereColumn('cr.code', 'uc.chamber_code')
            ->where(static fn ($q) => $q->whereNull('m.effective_from')->orWhereDate('m.effective_from', '<=', $today))
            ->where(static fn ($q) => $q->whereNull('m.effective_to')->orWhereDate('m.effective_to', '>=', $today))
            ->distinct()->pluck('m.company_code')
            ->map(static fn ($code) => (object) [
                'company_code' => (string) $code,
                'chamber_code' => 'HUMAN_RESOURCE',
            ])->values();
    }
}
