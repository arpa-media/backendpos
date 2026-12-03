<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

/**
 * Pure, database-free projection guard. This is NOT a permission check.
 * A column that is absent from an eager-loaded Eloquent model is different
 * from a column that is present with a NULL value. Missing columns must be
 * reloaded so the V7 I07 proof engine never infers approval from partial data.
 */
final class FundRequestV2V7I14EvidenceProjection
{
    /**
     * @param iterable<object> $rows Eloquent models with getAttributes()
     * @param list<string> $required
     */
    public static function incomplete(iterable $rows, array $required): bool
    {
        if (!$required) return false;
        foreach ($rows as $row) {
            if (!is_object($row) || !method_exists($row, 'getAttributes')) return true;
            $attributes = $row->getAttributes();
            if (!is_array($attributes)) return true;
            foreach ($required as $column) {
                if (!array_key_exists($column, $attributes)) return true;
            }
        }
        return false;
    }
}
