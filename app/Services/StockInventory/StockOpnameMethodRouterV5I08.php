<?php

namespace App\Services\StockInventory;

use Illuminate\Validation\ValidationException;

/** ERP V5 I08: route ONLY positive recommendations, based on persisted SKU method. */
final class StockOpnameMethodRouterV5I08
{
    public static function method(mixed $raw): string
    {
        $value = strtoupper(trim((string) ($raw ?? 'WH')));
        if ($value === '') {
            return 'WH'; // historical rows from before I07
        }
        if (! in_array($value, ['WH', 'OS'], true)) {
            throw ValidationException::withMessages([
                'method' => ['Method SKU tidak dikenal. Periksa Data SKU (WH atau OS).'],
            ]);
        }
        return $value;
    }

    public static function sourceKey(string $outletId, string $opnameId): string
    {
        // Unique per outlet and source document, <=64 chars (existing OSR schema).
        return 'v5i08-'.substr(hash('sha256', 'outlet-shopping-opname:'.$outletId.':'.$opnameId), 0, 56);
    }

    /** @param array<int,array<string,mixed>> $rows
     *  @return array<int,array<string,mixed>>
     */
    public static function recommended(array $rows, string $target): array
    {
        return array_values(array_filter($rows, static fn (array $row): bool =>
            self::method($row['method'] ?? 'WH') === $target
                && (float) ($row['recommended_request_qty'] ?? 0) > 0
        ));
    }
}
