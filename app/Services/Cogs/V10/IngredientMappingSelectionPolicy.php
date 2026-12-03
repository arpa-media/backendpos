<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

/** Pure, deterministic helpers. No side effects and no legacy sale consumption changes. */
final class IngredientMappingSelectionPolicy
{
    public static function slotHash(string $outletId, string $productId, string $variantId, ?string $modifierId, ?string $noteId): string
    {
        return hash('sha256', json_encode([$outletId, $productId, $variantId, $modifierId, $noteId], JSON_THROW_ON_ERROR));
    }

    public static function eligible(string $mappingFrom, ?string $mappingTo, string $date): bool
    {
        return $mappingFrom <= $date && ($mappingTo === null || $mappingTo >= $date);
    }

    public static function overlaps(string $startA, ?string $endA, string $startB, ?string $endB): bool
    {
        return ($endA === null || $startB <= $endA) && ($endB === null || $startA <= $endB);
    }

    /** Selection policy: note-specific > modifier-group > BASE; one full base plus any explicit additive modifiers. */
    public static function compose(array $base, array $modifierMappings): array
    {
        $full = array_values(array_filter($modifierMappings, static fn (array $row): bool => $row['mapping_type'] === 'full'));
        if (count($full) > 1) {
            throw new \DomainException('Multiple full-recipe modifiers selected; ambiguous recipe selection.');
        }
        $selectedBase = $full[0] ?? $base;
        if ($selectedBase === []) {
            throw new \DomainException('Base recipe mapping missing.');
        }
        $result = [['role' => $full ? 'modifier_full_override' : 'base', 'mapping' => $selectedBase]];
        foreach ($modifierMappings as $row) {
            if ($row['mapping_type'] === 'additive') {
                $result[] = ['role' => 'modifier_additive', 'mapping' => $row];
            }
        }
        return $result;
    }
}
