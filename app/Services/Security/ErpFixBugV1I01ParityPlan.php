<?php

declare(strict_types=1);

namespace App\Services\Security;

use RuntimeException;

/** Deterministic, DB-free planning primitives for explicit I01 maintenance. */
final class ErpFixBugV1I01ParityPlan
{
    public static function ids(array $ids): array
    {
        $ids = array_values(array_unique(array_map('strval', $ids)));
        sort($ids, SORT_STRING);
        return $ids;
    }

    public static function member(array $direct, array $desired, array $owned, array $inherited, array $remaining): array
    {
        foreach ([$desired, $inherited] as $set) {
            if (array_diff($set, $owned)) throw new RuntimeException('I01 plan contains non-owned permission.');
        }
        $after = self::ids(array_merge(array_diff($direct, $owned), $desired));
        $effectiveBefore = self::ids(array_merge($direct, $inherited, $remaining));
        $effectiveAfter = self::ids(array_merge($after, $remaining));
        if (array_diff(array_intersect($effectiveAfter, $owned), $desired)
            || array_diff($desired, $effectiveAfter)) {
            throw new RuntimeException('I01 another inherited grant would violate Matrix parity.');
        }
        return [
            'before' => self::ids($direct), 'after' => $after,
            'desired' => self::ids($desired),
            'add' => self::ids(array_diff($after, $direct)),
            'remove' => self::ids(array_diff($direct, $after)),
            'effective_added' => self::ids(array_diff($effectiveAfter, $effectiveBefore)),
            'effective_removed' => self::ids(array_diff($effectiveBefore, $effectiveAfter)),
            'inherited_off' => self::ids(array_diff($inherited, $desired)),
        ];
    }

    public static function fingerprint(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** The exact post-apply snapshot, used to reject stale restores. */
    public static function after(array $plan): array
    {
        $plan['edges'] = [];
        foreach ($plan['members'] as &$member) {
            $member['direct'] = $member['after'];
            unset($member['after'], $member['delta']);
        }
        unset($member);
        return $plan;
    }

    public static function before(array $plan): array
    {
        foreach ($plan['members'] as &$member) unset($member['after'], $member['delta']);
        unset($member);
        return $plan;
    }
}
