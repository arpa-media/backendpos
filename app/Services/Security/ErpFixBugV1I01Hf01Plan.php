<?php

declare(strict_types=1);

namespace App\Services\Security;

use RuntimeException;

/** Pure set algebra. Legacy materialization NEVER grants new effective rights except the reviewed policy. */
final class ErpFixBugV1I01Hf01Plan
{
    public const PERMISSIONS = ['discount.view', 'outlet.view', 'sale.cancel.request'];
    public const FLAGS = ['can_view'=>'permission_view','can_create'=>'permission_create','can_edit'=>'permission_update','can_delete'=>'permission_delete'];
    public const PREFIX = '/__matrix_policy/erp-fix-v1-i10/';

    public static function ids(array $values): array
    {
        $values = array_values(array_unique(array_map('strval', $values)));
        sort($values, SORT_STRING);
        return $values;
    }

    public static function member(array $direct, array $move, array $remaining, array $approved): array
    {
        $direct = self::ids($direct);
        $move = self::ids($move);
        $remaining = self::ids($remaining);
        $approved = self::ids($approved);
        $before = self::ids(array_merge($direct, $move, $remaining));
        $afterDirect = self::ids(array_merge($direct, $move, $approved));
        $after = self::ids(array_merge($afterDirect, $remaining));
        $added = self::ids(array_diff($after, $before));
        if (array_diff($before, $after) || array_diff($added, $approved)) {
            throw new RuntimeException('HF01 unexpected effective permission change.');
        }
        return ['direct'=>$direct,'after_direct'=>$afterDirect,'insert'=>self::ids(array_diff($afterDirect,$direct)),
            'effective_before'=>$before,'effective_after'=>$after,'effective_added'=>$added];
    }

    public static function fingerprint(array $plan): string
    {
        return hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    }

    public static function definitions(): array
    {
        $labels = ['discount.view'=>'Diskon (View)','outlet.view'=>'Informasi Outlet (View)','sale.cancel.request'=>'Pengajuan Cancel / Void'];
        $out = [];
        foreach (self::PERMISSIONS as $i=>$permission) {
            $slug = str_replace('.', '-', $permission);
            $out[] = ['code'=>'erpfix-i01-hf01-pos-'.$slug,
                'name'=>'Policy Only · POS '.$labels[$permission],
                'path'=>self::PREFIX.'erpfix-i01-hf01-pos-'.$slug,
                'sort_order'=>9900+$i,'permission_view'=>null,'permission_create'=>null,
                'permission_update'=>$permission,'permission_delete'=>null,'is_active'=>true];
        }
        return $out;
    }

    /** Effective visible menus/portals before vs after. New policy-only rows may expose only Edit. */
    public static function projection(array $snapshot, array $policyCodes): array
    {
        $portals = []; $menus = []; $names = ['auth.me']; $policy = [];
        foreach ($snapshot['portals'] as $p) $portals[(string)$p['id']] = (bool)$p['can_view'];
        foreach ($snapshot['menus'] as $m) {
            $flags = [];
            foreach (self::FLAGS as $flag=>$column) {
                $flags[$flag] = (bool)($m[$flag]??false);
                if ($flags[$flag] && !empty($m[$column])) $names[]=(string)$m[$column];
            }
            if (in_array($m['code'],$policyCodes,true)) $policy[(string)$m['code']]=$flags;
            else $menus[(string)$m['id']]=$flags;
        }
        ksort($portals,SORT_STRING); ksort($menus,SORT_STRING); ksort($policy,SORT_STRING);
        return ['portals'=>$portals,'menus'=>$menus,'policy'=>$policy,'names'=>self::ids($names)];
    }

    public static function assertPolicyChange(array $before,array $after): void
    {
        if ($before['portals']!==$after['portals'] || $before['menus']!==$after['menus']
            || self::ids(array_merge($before['names'],self::PERMISSIONS))!==$after['names']) {
            throw new RuntimeException('HF01 policy would change unrelated Matrix visibility/permission; rolled back.');
        }
        foreach (self::definitions() as $d) {
            if (($after['policy'][$d['code']]??null)!==['can_view'=>false,'can_create'=>false,'can_edit'=>true,'can_delete'=>false]) {
                throw new RuntimeException('HF01 POS policy is not effectively Edit-only; rolled back.');
            }
        }
    }
}
