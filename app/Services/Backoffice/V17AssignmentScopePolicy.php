<?php

namespace App\Services\Backoffice;

/**
 * Pure, fail-closed guards for V17's read-only Squad -> Outlet -> PT resolver.
 * Does not create assignments, grant Access Matrix permissions, or touch POS APIs.
 */
final class V17AssignmentScopePolicy
{
    public static function hasSquadIdentity(
        bool $hasUserIdColumn,
        bool $hasNisjColumn,
        string $userId,
        string $nisj
    ): bool {
        return ($hasUserIdColumn && trim($userId) !== '')
            || ($hasNisjColumn && trim($nisj) !== '');
    }

    /**
     * Each textual reference must identify exactly ONE outlet and ONE actively
     * mapped PT. A duplicate outlet code or concurrent conflicting PT mappings
     * must never be silently narrowed to the first returned database row.
     *
     * @param iterable<object|array<string,mixed>> $matchingRows rows after
     *   applying the reference filter and is_active predicates
     * @return array{outlet_id:string,company_code:string}|null
     */
    public static function uniqueMappedOutlet(iterable $matchingRows): ?array
    {
        $outlets = [];
        $companies = [];
        foreach ($matchingRows as $row) {
            $id = trim((string) (is_array($row) ? ($row['id'] ?? '') : ($row->id ?? '')));
            $code = strtoupper(trim((string) (is_array($row) ? ($row['company_code'] ?? '') : ($row->company_code ?? ''))));
            if ($id === '' || !in_array($code, ['BKJB', 'MDMF', 'APB'], true)) {
                return null;
            }
            $outlets[$id] = true;
            $companies[$code] = true;
        }
        if (count($outlets) !== 1 || count($companies) !== 1) {
            return null;
        }
        return [
            'outlet_id' => array_key_first($outlets),
            'company_code' => array_key_first($companies),
        ];
    }
}
