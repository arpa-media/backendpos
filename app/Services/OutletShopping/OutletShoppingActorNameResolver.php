<?php

namespace App\Services\OutletShopping;

use Illuminate\Support\Facades\DB;

/**
 * Read-only actor display names for FnB PO documents and timelines.
 * Resolve all IDs in bounded batches, never once per event (no N+1).
 * The immutable actor_user_id remains in event payloads for audit use.
 */
class OutletShoppingActorNameResolver
{
    /** @param array<int|string, mixed> $actorIds @return array<string, string> */
    public function namesFor(array $actorIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn ($id) => trim((string) ($id ?? '')), $actorIds
        ), static fn (string $id) => $id !== '')));
        if (! $ids) return [];

        $names = [];
        foreach (array_chunk($ids, 500) as $batch) {
            // Link to Employee is optional; users with no HR assignment still work.
            $people = DB::table('users as u')
                ->leftJoin('employees as e', 'e.user_id', '=', 'u.id')
                ->whereIn('u.id', $batch)
                ->get(['u.id', 'u.name', 'u.username', 'u.nisj', 'e.full_name']);
            foreach ($people as $person) {
                $id = (string) $person->id;
                // Prefer the user account name; HR full name is a legacy fallback.
                $name = trim((string) ($person->name ?? ''));
                if ($name === '') $name = trim((string) ($person->full_name ?? ''));
                if ($name === '') $name = trim((string) ($person->username ?? ''));
                if ($name === '') $name = trim((string) ($person->nisj ?? ''));
                if ($name !== '') $names[$id] = $name;
            }
        }
        return $names;
    }

    public function label(mixed $actorId, array $names): string
    {
        $id = trim((string) ($actorId ?? ''));
        if ($id === '') return 'Sistem';
        return $names[$id] ?? 'Pengguna tidak tersedia';
    }
}
