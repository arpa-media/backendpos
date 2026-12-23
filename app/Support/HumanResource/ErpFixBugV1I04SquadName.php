<?php

namespace App\Support\HumanResource;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only name projection. Both joins have at most one row per normalized key.
 * Include soft-deleted master rows for historical identity; never reactivate them.
 * All SQL expressions are fixed application identifiers, never request inputs.
 */
final class ErpFixBugV1I04SquadName
{
    public static function available(): bool
    {
        return Schema::hasTable('HR_squads') && Schema::hasColumns('HR_squads', ['id', 'user_id', 'nisj', 'full_name']);
    }

    public static function attach(Builder $query, bool $attendance = false): void
    {
        if (! self::available()) return;
        $user = $attendance ? 'COALESCE(e.user_id, a.user_id)' : 'e.user_id';
        $nisj = $attendance ? "COALESCE(NULLIF(TRIM(e.nisj), ''), u.nisj)" : 'e.nisj';
        foreach (['user_id' => ['i04_su', $user], 'nisj' => ['i04_sn', $nisj]] as $key => [$alias, $expr]) {
            $normalized = "LOWER(TRIM({$key}))";
            $lookup = DB::table('HR_squads')->selectRaw("{$normalized} AS identity_key, COUNT(*) AS match_count, MIN(id) AS squad_id, MIN(NULLIF(TRIM(full_name), '')) AS squad_name, MIN(NULLIF(LOWER(TRIM(user_id)), '')) AS linked_user")
                ->whereNotNull($key)->whereRaw("TRIM({$key}) <> ''")->groupByRaw($normalized);
            $query->leftJoinSub($lookup, $alias, function ($join) use ($alias, $expr) {
                $join->on($alias.'.identity_key', '=', DB::raw("LOWER(TRIM({$expr}))"));
            });
        }
    }

    public static function status(bool $attendance = false, ?bool $available = null): string
    {
        if (! ($available ?? self::available())) return "'SCHEMA_MISSING'";
        $user = $attendance ? 'COALESCE(e.user_id, a.user_id)' : 'e.user_id';
        $conflict = $attendance ? 'WHEN e.user_id IS NOT NULL AND a.user_id IS NOT NULL AND e.user_id <> a.user_id THEN \'IDENTITY_CONFLICT\'' : '';
        return "CASE {$conflict}
            WHEN COALESCE(i04_su.match_count, 0) > 1 OR COALESCE(i04_sn.match_count, 0) > 1 THEN 'AMBIGUOUS'
            WHEN i04_su.squad_id IS NOT NULL AND i04_sn.squad_id IS NOT NULL AND i04_su.squad_id <> i04_sn.squad_id THEN 'IDENTITY_CONFLICT'
            WHEN i04_su.squad_id IS NULL AND i04_sn.linked_user IS NOT NULL AND NULLIF(LOWER(TRIM({$user})), '') IS NOT NULL AND i04_sn.linked_user <> LOWER(TRIM({$user})) THEN 'IDENTITY_CONFLICT'
            WHEN i04_su.squad_id IS NULL AND i04_sn.squad_id IS NULL THEN 'MISSING'
            WHEN COALESCE(i04_su.squad_name, i04_sn.squad_name) IS NULL THEN 'EMPTY_NAME'
            ELSE 'MATCHED' END";
    }

    public static function name(bool $attendance = false, ?bool $available = null): string
    {
        $fallback = "COALESCE(NULLIF(TRIM(e.full_name), ''), '-')";
        if (! ($available ?? self::available())) return $fallback;
        return "CASE WHEN (".self::status($attendance, true).") = 'MATCHED' THEN COALESCE(i04_su.squad_name, i04_sn.squad_name, {$fallback}) ELSE {$fallback} END";
    }
}
