<?php

namespace App\Services;

use App\Models\Outlet;
use App\Support\OutletScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Local to modifier management and POS product reads. Never changes the
 * user's assignment, token, global middleware or other backoffice modules.
 */
final class PosModifierOutletScope
{
    public function activeOutlets(): Builder
    {
        $query = Outlet::query()->whereRaw('LOWER(TRIM(COALESCE(type, ?))) = ?', ['outlet', 'outlet']);
        if (Schema::hasColumn('outlets', 'is_active')) {
            $query->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true));
        }
        return $query;
    }

    private function canonicalId(?string $id): ?string
    {
        if ($id === null || trim($id) === '') {
            return null;
        }
        $actual = $this->activeOutlets()->whereKey(trim($id))->value('id');
        return $actual === null ? null : (string) $actual;
    }

    private function canAdjust(Request $request): bool
    {
        return !OutletScope::isLocked($request)
            && OutletScope::mode($request) === 'ALL'
            && (bool) $request->attributes->get('outlet_scope_can_adjust', false);
    }

    /**
     * Page-level outlet_id wins over a stale global header only for a user
     * already allowed to adjust scope. Locked POS tokens stay on their
     * server-resolved outlet. Modifier CRUD rejects mismatched explicit scope.
     */
    public function resolve(Request $request, bool $rejectLockedMismatch = false): ?string
    {
        $scoped = $this->canonicalId(OutletScope::id($request));
        $candidate = $request->input('outlet_id') ?? $request->query('outlet_id');
        $hasExplicit = $candidate !== null && $candidate !== '';
        if ($hasExplicit && !is_string($candidate)) {
            return null;
        }

        if (!$this->canAdjust($request)) {
            if ($rejectLockedMismatch && $hasExplicit && $this->canonicalId($candidate) !== $scoped) {
                return null;
            }
            return $scoped;
        }

        if ($hasExplicit) {
            return $this->canonicalId($candidate);
        }
        return $scoped;
    }

    public function available(Request $request): array
    {
        if (!$this->canAdjust($request)) {
            $id = $this->canonicalId(OutletScope::id($request));
            return $id ? [$id] : [];
        }

        return $this->activeOutlets()->orderBy('name')->orderBy('id')->pluck('id')
            ->map(fn ($id) => (string) $id)->values()->all();
    }

    /**
     * Target-only apply. Invalid/unauthorized IDs are never silently dropped.
     * No implicit expansion to new outlets unless apply_all_outlets is chosen.
     */
    public function targets(Request $request, ?string $defaultOutletId): array
    {
        $available = $this->available($request);
        if (!$defaultOutletId || !in_array($defaultOutletId, $available, true)) {
            return [];
        }

        $raw = $request->input('outlet_ids', []);
        if ($raw === null) {
            $raw = [];
        }
        if (!is_array($raw)) {
            throw ValidationException::withMessages(['outlet_ids' => ['Daftar outlet tidak valid.']]);
        }

        $ids = [$defaultOutletId];
        foreach ($raw as $value) {
            if (!is_string($value) || trim($value) === '') {
                throw ValidationException::withMessages(['outlet_ids' => ['ID outlet target tidak valid.']]);
            }
            // Match the exact IDs supplied by the permitted outlet list; never
            // resolve by name/code for writes or fall back to another outlet.
            $id = trim($value);
            if (!in_array($id, $available, true)) {
                throw ValidationException::withMessages(['outlet_ids' => ['Outlet target tidak aktif atau di luar scope.']]);
            }
            $ids[] = $id;
        }

        if ($request->boolean('apply_all_outlets')) {
            if (!$this->canAdjust($request)) {
                throw ValidationException::withMessages(['outlet_ids' => ['Scope login tidak mengizinkan apply ke semua outlet.']]);
            }
            return array_values(array_unique($available));
        }

        return array_values(array_unique($ids));
    }
}
