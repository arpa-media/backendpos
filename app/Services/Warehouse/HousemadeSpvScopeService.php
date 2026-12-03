<?php

namespace App\Services\Warehouse;

use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Housemade SPV uses the same authorized Warehouse scope as its parent portal. */
final class HousemadeSpvScopeService
{
    public function __construct(private readonly WarehouseScopeResolver $warehouses) {}

    public function resolve(Request $request): array
    {
        $user = $request->user();
        if (! $user || ! (bool) $user->is_active
            || strtoupper((string) ($user->currentAccessToken()?->name ?? '')) === 'POS') {
            throw new AccessDeniedHttpException('Sesi Backoffice aktif diperlukan.');
        }
        // WarehouseScopeResolver already enforces Warehouse-role assignment,
        // Matrix authority for adjustable Warehouse scope, and active type=warehouse.
        // Never derive Housemade scope from the HR/TKJ outlet resolver: its
        // resolved_outlet_id may legitimately refer to a coffee-shop outlet.
        $scope = $this->warehouses->resolve($request);
        $allowed = collect($scope['warehouses'] ?? [])
            ->filter(fn ($warehouse) => strtolower(trim((string) ($warehouse->type ?? ''))) === 'warehouse'
                && (bool) ($warehouse->is_active ?? false))
            ->map(fn ($warehouse) => [
                'id' => (string) $warehouse->id,
                'code' => (string) ($warehouse->code ?? ''),
                'name' => (string) ($warehouse->name ?? ''),
                'timezone' => (string) ($warehouse->timezone ?: 'Asia/Jakarta'),
            ])->values()->all();
        if ($allowed === []) throw new AccessDeniedHttpException('Warehouse tidak tersedia pada akses akun Anda.');

        $ids = array_column($allowed, 'id');
        $requested = trim((string) $request->input('outlet_id', ''));
        $header = trim((string) $request->header(WarehouseScopeResolver::HEADER, ''));
        if ($requested !== '' && ! in_array($requested, $ids, true)) {
            throw new AccessDeniedHttpException('Warehouse di luar scope akun Anda.');
        }
        if ($requested !== '' && $header !== '' && $requested !== $header) {
            throw new AccessDeniedHttpException('Warehouse pilihan tidak sesuai dengan scope request.');
        }
        $defaultId = (string) ($scope['selected']?->id ?? '');
        $selected = $requested !== '' ? $requested : $defaultId;
        if (! in_array($selected, $ids, true)) {
            throw new AccessDeniedHttpException('Warehouse aktif tidak ditemukan pada scope akun Anda.');
        }
        return [
            'outlets' => $allowed,
            'selected' => $selected,
            'locked' => (bool) ($scope['scope_locked'] ?? true) || count($allowed) === 1,
        ];
    }
}
