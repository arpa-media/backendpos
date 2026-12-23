<?php

declare(strict_types=1);
namespace App\Support;

/** Dedicated, non-navigable Access Matrix action. No role-based grant. */
final class ErpFixBugV1I02MatrixAccess
{
    public const PERMISSION = 'user_management.matrix.edit';
    public const CODE = 'erpfix-i02-hr-matrix-edit';
    public const PATH = '/__matrix_policy/erp-fix-v1-i10/user-management-matrix-edit';
    public static function canEdit(array $menus): bool
    {
        $view = false; $edit = false;
        foreach ($menus as $menu) {
            if (($menu['can_view'] ?? false) && ($menu['permission_view'] ?? '') === 'user_management.view') $view = true;
            if (($menu['can_edit'] ?? false) && ($menu['permission_update'] ?? '') === self::PERMISSION
                && ($menu['code'] ?? '') === self::CODE && ($menu['path'] ?? '') === self::PATH) $edit = true;
        }
        return $view && $edit;
    }
    public static function protectedMenu(array $menu): bool
    {
        foreach (['permission_view','permission_create','permission_update','permission_delete'] as $key) {
            if (str_starts_with(strtolower(trim((string) ($menu[$key] ?? ''))), 'user_management.')) return true;
        }
        return false;
    }
    public static function protectedRole(string $code, string $id, string $actorRole, bool $hasManagementGrant): bool
    {
        return $id === $actorRole || in_array(strtoupper(trim($code)), ['ADMIN','HR'], true) || $hasManagementGrant;
    }
}
