<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Server-side identity only. Never trusts a role/level passed by the browser. */
final class FundRequestV2V7I01MatrixIdentityResolver
{
    /** @return array{role:string,level:string,active:bool,role_id:?string,level_id:?string} */
    public function resolve(User $actor): array
    {
        $deny = ['role' => '', 'level' => '', 'active' => false, 'role_id' => null, 'level_id' => null];
        if (!(bool) $actor->is_active || !$actor->getKey()) return $deny;
        foreach (['user_access_assignments', 'access_roles', 'access_levels'] as $table) {
            if (!Schema::hasTable($table)) return $deny;
        }
        // Fail closed if corrupted data contains multiple current assignments.
        $rows = DB::table('user_access_assignments as a')
            ->join('access_roles as r', 'r.id', '=', 'a.access_role_id')
            ->leftJoin('access_levels as l', 'l.id', '=', 'a.access_level_id')
            ->where('a.user_id', $actor->getKey())
            ->limit(2)
            ->get([
                'a.access_role_id as role_id', 'a.access_level_id as level_id',
                'r.code as role', 'r.is_active as role_active',
                'l.code as level', 'l.is_active as level_active',
            ]);
        if ($rows->count() !== 1) return $deny;
        $row = $rows->first();
        if (!(bool) $row->role_active
            || $row->level_id === null
            || !(bool) $row->level_active
            || trim((string) $row->role) === ''
            || trim((string) $row->level) === '') return $deny;

        return [
            'role' => trim((string) $row->role),
            'level' => trim((string) $row->level),
            'active' => true,
            'role_id' => (string) $row->role_id,
            'level_id' => (string) $row->level_id,
        ];
    }
}
