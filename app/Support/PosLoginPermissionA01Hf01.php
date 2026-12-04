<?php

namespace App\Support;

/** Login cannot grant a permission missing from either Matrix or materialized web permissions. */
final class PosLoginPermissionA01Hf01
{
    public static function authorized(array $desired, array $effective): ?array
    {
        $permissions = array_values(array_unique(array_intersect($desired, $effective)));
        if (! in_array('pos.checkout', $permissions, true)) return null;
        sort($permissions, SORT_STRING);
        return $permissions;
    }
}
