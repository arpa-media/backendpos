<?php

declare(strict_types=1);

namespace App\Domain\Security;

/**
 * Pure set reconciliation for ONE direct Spatie pivot subject. Every input is a
 * concrete permission/role ID, not a name. Only IDs in the explicitly owned
 * catalog may be revoked. Unknown/foreign grants are preserved, not silently
 * appropriated by the Access Matrix writer.
 */
final class ErpPermissionV1I05PivotDelta
{
    /** @return array{insert:list<string>,delete:list<string>,preserve:list<string>} */
    public static function calculate(array $current, array $desired, array $owned): array
    {
        $normalise = static function (array $values): array {
            $out = [];
            foreach ($values as $value) {
                $id = trim((string) $value);
                if ($id === '') throw new \InvalidArgumentException('Empty pivot ID is not allowed.');
                $out[$id] = true;
            }
            $ids = array_keys($out);
            sort($ids, SORT_STRING);
            return $ids;
        };
        $current = $normalise($current);
        $desired = $normalise($desired);
        $owned = $normalise($owned);
        if (array_diff($desired, $owned) !== []) {
            throw new \LogicException('Requested grant is not owned by the current Matrix catalog.');
        }
        $insert = array_values(array_diff($desired, $current));
        $delete = array_values(array_intersect(array_diff($current, $desired), $owned));
        $preserve = array_values(array_diff($current, $delete));
        sort($insert, SORT_STRING);
        sort($delete, SORT_STRING);
        sort($preserve, SORT_STRING);
        return compact('insert', 'delete', 'preserve');
    }
}
