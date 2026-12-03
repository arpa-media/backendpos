<?php

declare(strict_types=1);

namespace App\Support\Spv;

/** Pure policy. Matrix permission and Spatie explicit permissions are independent gates. */
final class ErpV7I11KpiAccessPolicy
{
    public static function capabilities(array $matrixMenu, bool $spatieLock, bool $spatieReopen, bool $spatieViolation): array
    {
        $view = !empty($matrixMenu['can_view']);
        $create = $view && !empty($matrixMenu['can_create']);
        $edit = $view && !empty($matrixMenu['can_edit']);
        $delete = $view && !empty($matrixMenu['can_delete']);
        return [
            'view' => $view,
            'create' => $create,
            'edit' => $edit,
            'export' => $view,
            'lock' => $edit && $spatieLock,
            'reopen' => $delete && $spatieReopen,
            'violation' => $create && $spatieViolation,
            // Deliberately no SPV endpoints for import or globally shared master mutation.
            'import' => false,
            'master_manage' => false,
        ];
    }

    public static function canSave(array $caps, bool $existingDaily): bool
    {
        return !empty($caps[$existingDaily ? 'edit' : 'create']);
    }

    public static function validSelectedOutlet(string $selected, array $allowed): bool
    {
        return $selected !== '' && in_array($selected, array_map('strval', $allowed), true);
    }
}
