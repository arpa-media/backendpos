<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\User;
use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog as Catalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only projection, called ONLY after per-document authorization. */
final class ErpV11I02FinanceStageReader
{
    public function forDocument(User $actor, string $requestId): array
    {
        $identity = app(FundRequestV2V7I01MatrixIdentityResolver::class)->resolve($actor);
        if (!ErpV11I02AdminPolicy::isAdmin($identity) || !Schema::hasTable('pur_v2_approval_tasks')) {
            return [];
        }
        $portal = DB::table('access_portals')->where('code', Catalog::PORTAL_CODE)
            ->where('is_active', true)->first(['id']);
        if (!$portal) return [];
        $portalGrant = DB::table('access_role_portal_permissions')
            ->where('portal_id', $portal->id)->where('access_role_id', $identity['role_id'])
            ->where('access_level_id', $identity['level_id'])->first(['can_view']);
        if (!$portalGrant || !(bool) $portalGrant->can_view) return [];

        $result = [];
        foreach ([
            ['FINANCE_REVIEW', 'Finance Reviewer', 'pur-v2-approval-finance-reviewer', 'purchasing_v2.approval.finance_reviewer.view'],
            ['FINANCE_APPROVAL', 'Finance Approval', 'pur-v2-approval-finance-approver', 'purchasing_v2.approval.finance_approver.view'],
        ] as [$step, $label, $menuCode, $permission]) {
            // Finance VIEW must be in BOTH Matrix and Spatie. Finance Process
            // is intentionally NOT inherited from Administrator's Executive role.
            if (!$actor->can($permission)) continue;
            $menu = DB::table('access_menus')->where('portal_id', $portal->id)
                ->where('code', $menuCode)->where('is_active', true)->first(['id', 'permission_view']);
            if (!$menu || (string) $menu->permission_view !== $permission) continue;
            $grant = DB::table('access_role_menu_permissions')->where('menu_id', $menu->id)
                ->where('access_role_id', $identity['role_id'])
                ->where('access_level_id', $identity['level_id'])->first(['can_view']);
            if (!$grant || !(bool) $grant->can_view) continue;
            $row = DB::table('pur_v2_approval_tasks')->where('request_id', $requestId)
                ->whereIn('step_code', [$step, 'REIMBURSE_' . $step])
                ->orderByDesc('created_at')->first(['status', 'decision', 'decision_reason', 'decided_at']);
            $result[] = [
                'step' => $step, 'label' => $label,
                'status' => $row ? (string) $row->status : null,
                'decision' => $row ? (string) ($row->decision ?? '') : null,
                'reason' => $row ? (string) ($row->decision_reason ?? '') : null,
                'decided_at' => $row ? (string) ($row->decided_at ?? '') : null,
            ];
        }
        return $result;
    }
}
