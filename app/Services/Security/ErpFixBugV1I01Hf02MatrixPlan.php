<?php

declare(strict_types=1);

namespace App\Services\Security;

/** Pure reconciliation: explicitly saved subjects have exactly the Matrix-owned identity and permission set. */
final class ErpFixBugV1I01Hf02MatrixPlan
{
    public static function ids(array $values): array
    {
        $r=array_values(array_unique(array_map('strval',$values)));
        sort($r,SORT_STRING);
        return $r;
    }

    public static function delta(array $current,array $desired): array
    {
        $current=self::ids($current); $desired=self::ids($desired);
        return ['insert'=>self::ids(array_diff($desired,$current)), 'delete'=>self::ids(array_diff($current,$desired)), 'expected'=>$desired];
    }

    /** Preserve role-inherited rights of unrelated holders, except sensitive approval grants
     * may be materialized only if their own live Matrix explicitly authorizes the grant. */
    public static function inheritedCopy(array $roleGrants,array $matrixNames): array
    {
        $copy=[]; $denied=[];
        foreach ($roleGrants as $grant) {
            if (self::approvalSensitive($grant['name']) && !in_array($grant['name'],$matrixNames,true)) $denied[]=$grant['id'];
            else $copy[]=$grant['id'];
        }
        return ['copy'=>self::ids($copy),'denied'=>self::ids($denied)];
    }

    public static function approvalSensitive(string $name): bool
    {
        return str_starts_with($name,'purchasing_v2.approval.')
            || (str_starts_with($name,'purchasing') && preg_match('/approve|approval|review|process|override/i',$name)===1);
    }

    /** Projection for an editor's delegation/count check: same visible Matrix permissions, no inherited role grants. */
    public static function namesFromSnapshot(array $access): array
    {
        $out=['auth.me'];
        $flags=['can_view'=>'permission_view','can_create'=>'permission_create','can_edit'=>'permission_update','can_delete'=>'permission_delete'];
        foreach ($access['menus']??[] as $menu) foreach ($flags as $flag=>$column) {
            if (!empty($menu[$flag])&&!empty($menu[$column])) $out[]=(string)$menu[$column];
        }
        return self::ids($out);
    }
}
