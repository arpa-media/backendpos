<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use App\Models\AccessLevel;
use App\Models\AccessMenu;
use App\Models\AccessRole;
use Illuminate\Validation\ValidationException;

/**
 * I08: validate only edits to PRv2 chamber approval menu permissions.
 * No implicit grants, no mutation. Existing invalid rows can be explicitly
 * switched OFF; all other Access Matrix menus retain their original behavior.
 */
final class ErpV8I08ApprovalMatrixWritePolicy
{
    public static function eligible(string $role, string $level, string $chamber): bool
    {
        $role = strtoupper(trim($role));
        $level = strtoupper(trim($level));
        if ($chamber === '__MISMATCH__') return false;
        if ($role === 'ADMIN' && $level === 'DEFAULT') return true;
        return $role === 'EXECUTIVE'
            && FundRequestV2V7I01ApprovalPolicy::isExecutiveLevelForChamber($level, $chamber);
    }

    public static function chamberForMenu(?string $permissionView, ?string $permissionUpdate): ?string
    {
        $prefix = 'purchasing_v2.approval.chamber.';
        $view = (string) $permissionView;
        $update = (string) $permissionUpdate;
        if (!str_starts_with($view, $prefix) && !str_starts_with($update, $prefix)) return null;
        $validView = preg_match('/^purchasing_v2\.approval\.chamber\.([a-z_]+)\.view$/D', $view, $v);
        $validUpdate = preg_match('/^purchasing_v2\.approval\.chamber\.([a-z_]+)\.process$/D', $update, $u);
        if (!$validView || !$validUpdate || $v[1] !== $u[1]) return '__MISMATCH__';
        return strtoupper((string) $v[1]);
    }

    /** I20-HF01: stage-specific Matrix eligibility; no implicit Spatie grants. */
    public static function financeStageForMenu(?string $view, ?string $update): ?string
    {
        return match ((string) $view.'|'.(string) $update) {
            'purchasing_v2.approval.finance_reviewer.view|purchasing_v2.approval.finance_reviewer.process' => 'REVIEWER',
            'purchasing_v2.approval.finance_approver.view|purchasing_v2.approval.finance_approver.process' => 'APPROVER',
            default => null,
        };
    }

    /** @param array<int,array<string,mixed>> $rows */
    public function assertRows(string $roleId, ?string $levelId, array $rows): void
    {
        $role = AccessRole::query()->find($roleId);
        $level = $levelId ? AccessLevel::query()->find($levelId) : null;
        $roleCode = (string) ($role?->code ?? '');
        $levelCode = (string) ($level?->code ?? '');
        $ids = collect($rows)->pluck('menu_id')->filter()->unique()->values()->all();
        $menus = AccessMenu::query()->whereIn('id', $ids)
            ->get(['id', 'name', 'permission_view', 'permission_update'])->keyBy('id');

        foreach ($rows as $i => $row) {
            $menu = $menus->get((string) ($row['menu_id'] ?? ''));
            if (!$menu) continue; // Existing request validation checks existence.
            // ERP-PD-FIX-V1-I20-HF01: Finance Reviewer/Approver are Matrix
            // approval menus and must be scoped to exact actor identity.
            $financeStage = self::financeStageForMenu($menu->permission_view, $menu->permission_update);
            if ($financeStage !== null) {
                $role = strtoupper(trim($roleCode));
                $level = strtoupper(trim($levelCode));
                $view = (bool) ($row['can_view'] ?? false);
                $process = (bool) ($row['can_edit'] ?? false);
                $create = (bool) ($row['can_create'] ?? false);
                $delete = (bool) ($row['can_delete'] ?? false);
                if (!$view && !$process && !$create && !$delete) continue; // Explicit cleanup.
                $eligible = $financeStage === 'REVIEWER'
                    ? $role === 'FINANCE' && $level === 'REVIEWER'
                    : $role === 'EXECUTIVE' && $level === 'APPROVER';
                $monitor = $role === 'ADMIN' && $level === 'DEFAULT';
                if (!$eligible && !$monitor) {
                    throw ValidationException::withMessages(["rows.$i" => [
                        'Finance Reviewer hanya FINANCE/REVIEWER; Finance Approver hanya EXECUTIVE/APPROVER. Gunakan exact Access Matrix level.',
                    ]]);
                }
                if (($process && (!$eligible || !$view)) || $create || $delete) {
                    throw ValidationException::withMessages(["rows.$i" => [
                        'Finance approval: View wajib untuk Edit/Process; Create/Delete tidak berlaku; ADMIN hanya View untuk monitor.',
                    ]]);
                }
                continue;
            }
            $chamber = self::chamberForMenu($menu->permission_view, $menu->permission_update);
            if ($chamber === null) continue; // Non-approval menus unchanged.
            $view = (bool) ($row['can_view'] ?? false);
            $process = (bool) ($row['can_edit'] ?? false);
            $create = (bool) ($row['can_create'] ?? false);
            $delete = (bool) ($row['can_delete'] ?? false);
            $key = "rows.$i";
            if (!$view && !$process && !$create && !$delete) continue; // Explicit cleanup is always permitted.
            if (!self::eligible($roleCode, $levelCode, $chamber)) {
                throw ValidationException::withMessages([$key => [
                    "Approval {$chamber} hanya dapat diberikan untuk Executive/Level chamber yang sesuai atau Admin/DEFAULT. Pilih exact role + level; jangan membuat grant base/cross-chamber.",
                ]]);
            }
            if ($process && !$view) {
                throw ValidationException::withMessages([$key => ['Process/Approve membutuhkan View untuk menu approval yang sama.']]);
            }
            if ($create || $delete) {
                throw ValidationException::withMessages([$key => ['Menu approval hanya menerima View dan Edit (Process); Create/Delete tidak berlaku.']]);
            }
        }
    }
}
