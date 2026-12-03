<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\User;
use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * V5 I01: one read-only candidate resolver for the Executive queue AND the
 * chamber monitor. This is NOT an authorization decision or a grant.
 *
 * Actual record view and decisions MUST still pass MatrixAccessService's
 * per-document Access Matrix + Spatie + assigned PT + separation-of-duties
 * policy. We never change approvals, permissions or PT memberships here.
 */
final class FundRequestV2V5I01ExecutiveScopeService
{
    /**
     * For a chamber monitor: null means a fully authorized ADMIN/DEFAULT
     * override viewer; [] means requester-only. Candidates are NOT grants.
     *
     * @return list<string>|null
     */
    public function reviewCompanies(User $actor, string $chamber): ?array
    {
        $chamber = strtoupper(trim($chamber));
        if (!isset(Catalog::CHAMBERS[$chamber]) || !(bool) $actor->is_active) return [];
        // I05: no null/global ADMIN scope. Even Admin needs the exact chamber
        // menu View grant; the per-document policy still checks ownership.
        return app(FundRequestV2V7I05ChamberApprovalGate::class)->candidatePairs($actor, false)
            ->filter(static fn (object $pair): bool => (string) $pair->chamber_code === $chamber)
            ->pluck('company_code')->map(static fn ($code): string => (string) $code)
            ->unique()->values()->all();
    }

    /** @return bool A monitor entry is visible; not permission to approve a record. */
    public function canEnterReview(User $actor, string $chamber): bool
    {
        $companies = $this->reviewCompanies($actor, $chamber);
        return $companies === null || $companies !== [];
    }

    /**
     * Coarse candidates for actionable Executive queue; strict record-level
     * decisions continue in FundRequestV2ExecutiveService::mayApprove().
     *
     * @return Collection<int,object{company_code:string,chamber_code:string}>
     */
    public function queuePairs(User $actor, bool $requireProcess = true): Collection
    {
        return app(FundRequestV2V7I05ChamberApprovalGate::class)->candidatePairs($actor, $requireProcess);
    }

    /** No role label or Spatie grant alone can confer global Admin access. */
    public function adminDefault(User $actor, bool $requireProcess): bool
    {
        $identity = app(FundRequestV2V7I01MatrixIdentityResolver::class)->resolve($actor);
        return $identity['active']
            && strtoupper(trim((string) $identity['role'])) === 'ADMIN'
            && strtoupper(trim((string) $identity['level'])) === 'DEFAULT'
            && $this->queuePairs($actor, $requireProcess)->isNotEmpty();
    }

    /** @return Collection<int,object{company_code:string,chamber_code:string}> */
    private function executivePairs(User $actor, bool $requireProcess): Collection
    {
        // I01: discover candidates from the exact same role/level/PT policy used
        // in MatrixAccessService. V17 executive and chamber nominations are
        // NOT inputs. This is a coarse filter, not a record-level access grant.
        if (!$this->hasEffectiveApprovalGrant($actor, 'executive', $requireProcess)) {
            return collect();
        }
        return app(FundRequestV2V6I01ExecutiveScopeService::class)->pairs($actor);
    }

    /** Current Access Matrix role and active level; fail closed on stale IDs. */
    private function identity(User $actor): array
    {
        $row = DB::table('user_access_assignments as a')
            ->join('access_roles as r', 'r.id', '=', 'a.access_role_id')
            ->leftJoin('access_levels as l', 'l.id', '=', 'a.access_level_id')
            ->where('a.user_id', $actor->getKey())
            ->where('r.is_active', true)
            ->where(static fn ($query) => $query->whereNull('a.access_level_id')
                ->orWhere('l.is_active', true))
            ->first(['r.code as role', 'l.code as level']);
        return [
            'role' => strtoupper(trim((string) ($row?->role ?? ''))),
            'level' => strtoupper(trim((string) ($row?->level ?? ''))),
        ];
    }

    /**
     * Matrix intersection with Spatie. Exact level row overrides base row,
     * including an explicit DENY, mirroring MatrixAccessService semantics.
     */
    private function hasEffectiveApprovalGrant(User $actor, string $menuSlug, bool $requireProcess): bool
    {
        if (!(bool) $actor->is_active || !in_array($menuSlug, ['executive', 'admin-override', 'executive-cross-chamber'], true)) {
            return false;
        }
        $permissionPrefix = match ($menuSlug) {
            'executive' => 'purchasing_v2.approval.executive',
            'executive-cross-chamber' => 'purchasing_v2.approval.executive_cross_chamber',
            default => 'purchasing_v2.approval.admin_override',
        };
        if (!$actor->can($permissionPrefix . '.view')
            || ($requireProcess && !$actor->can($permissionPrefix . '.process'))) {
            return false;
        }
        $assignment = DB::table('user_access_assignments as a')
            ->join('access_roles as r', 'r.id', '=', 'a.access_role_id')
            ->leftJoin('access_levels as l', 'l.id', '=', 'a.access_level_id')
            ->where('a.user_id', $actor->getKey())
            ->first(['a.access_role_id', 'a.access_level_id',
                'r.is_active as role_active', 'l.is_active as level_active']);
        if (!$assignment || !(bool) $assignment->role_active
            || ($assignment->access_level_id !== null && !(bool) $assignment->level_active)) {
            return false;
        }
        $portal = DB::table('access_portals')
            ->where('code', Catalog::PORTAL_CODE)->where('is_active', true)->first(['id']);
        if ($portal === null) return false;
        $menu = DB::table('access_menus')
            ->where('portal_id', $portal->id)
            ->where('code', 'pur-v2-approval-' . $menuSlug)
            ->where('is_active', true)
            ->first(['id', 'permission_view', 'permission_update']);
        if ($menu === null
            || (string) $menu->permission_view !== $permissionPrefix . '.view'
            || (string) $menu->permission_update !== $permissionPrefix . '.process') {
            return false;
        }
        $portalGrant = $this->effectiveRow('access_role_portal_permissions', 'portal_id',
            (string) $portal->id, (string) $assignment->access_role_id, $assignment->access_level_id,
            ['can_view']);
        if (!$portalGrant || !(bool) $portalGrant->can_view) return false;
        $menuGrant = $this->effectiveRow('access_role_menu_permissions', 'menu_id',
            (string) $menu->id, (string) $assignment->access_role_id, $assignment->access_level_id,
            ['can_view', 'can_edit']);
        return $menuGrant !== null
            && (bool) $menuGrant->can_view
            && (!$requireProcess || (bool) $menuGrant->can_edit);
    }

    /** @param list<string> $columns */
    private function effectiveRow(string $table, string $keyColumn, string $key,
        string $roleId, mixed $levelId, array $columns): ?object
    {
        $rows = DB::table($table)
            ->where('access_role_id', $roleId)->where($keyColumn, $key)
            ->where(static function ($query) use ($levelId): void {
                $query->whereNull('access_level_id');
                if ($levelId !== null) $query->orWhere('access_level_id', $levelId);
            })->get(array_merge(['access_level_id'], $columns));
        if ($levelId !== null) {
            $exact = $rows->first(static fn (object $row): bool =>
                (string) ($row->access_level_id ?? '') === (string) $levelId);
            if ($exact !== null) return $exact;
        }
        return $rows->first(static fn (object $row): bool => $row->access_level_id === null);
    }
}
