<?php

namespace App\Services\Warehouse;

use App\Models\Outlet;
use App\Models\User;
use App\Services\Security\ErpFixV1I10MatrixAuthority;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class WarehouseReceivingOutletTypeScopeResolver
{
    public function resolve(Request $request): array
    {
        /** @var User|null $user */
        $user = $request->user();
        if (! $user) {
            throw ValidationException::withMessages(['user' => ['Akun tidak terautentikasi.']]);
        }

        $user->loadMissing(['outlet', 'employee.assignment.outlet']);
        $authority = app(ErpFixV1I10MatrixAuthority::class);
        $isAdmin = $authority->isAdministrator($user)
            && $authority->hasMatrixPermission($user, 'warehouse.receiving.outlet.view');
        $home = $user->employee?->assignment?->outlet ?: $user->outlet;
        $requestedId = trim((string) $request->header('X-Outlet-Id', $request->query('outlet_id', '')));

        if (! $home && ! $isAdmin) {
            throw ValidationException::withMessages(['outlet_id' => ['Akun tidak mempunyai outlet assignment aktif.']]);
        }

        $selected = $requestedId !== ''
            ? Outlet::query()->whereKey($requestedId)->where('is_active', true)->first()
            : $home;
        if (! $selected) {
            throw ValidationException::withMessages(['outlet_id' => ['Outlet receiving tidak ditemukan.']]);
        }

        if (! $isAdmin) {
            // Historical Squad/SPV outlet-type rule remains, but a role label
            // or Spatie role by itself never grants receiving visibility.
            $allowedRole = $authority->hasRoleCode($user, 'SPV')
                || $authority->hasRoleCode($user, 'SQUAD');
            if (! $allowedRole || ! $authority->hasMatrixPermission($user, 'warehouse.receiving.outlet.view')) {
                throw ValidationException::withMessages(['outlet_id' => ['Receiving memerlukan Access Matrix aktif.']]);
            }
            if (strtolower(trim((string) $home?->type)) !== strtolower(trim((string) $selected->type))) {
                throw ValidationException::withMessages(['outlet_id' => ['Receiving hanya untuk outlet dengan tipe yang sama.']]);
            }
        }

        return [
            'selected' => $selected,
            'scope_locked' => ! $isAdmin,
            'can_adjust_scope' => $isAdmin,
            'outlet_type' => (string) $selected->type,
        ];
    }
}
