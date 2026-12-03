<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

/** Pure report grouping logic; neither guesses modifier IDs nor writes to the ledger. */
final class I07ItemSoldGrouping
{
    public static function modifier(?array $postedMetadata, array $legacyAddons, string $note): array
    {
        if (($postedMetadata['engine'] ?? '') === 'erp-v10-i06') {
            $selections = (array) ($postedMetadata['modifier_selections'] ?? []);
            $ids = [];
            foreach ($selections as $row) {
                if (! is_array($row) || empty($row['modifier_id'])) continue;
                $ids[] = (string) $row['modifier_id'].'/'.(string) ($row['modifier_note_id'] ?? '');
            }
            sort($ids, SORT_STRING);
            return ['key' => $ids ? 'v10:'.implode('|', $ids) : 'none',
                'label' => $ids ? 'Modifier V10: '.implode(', ', $ids) : 'None',
                'evidence' => 'verified_v10_consumption_snapshot'];
        }
        $parts = [];
        foreach ($legacyAddons as $addon) {
            $name = trim((string) ($addon['name'] ?? ''));
            if ($name !== '') $parts[] = $name.' × '.max(1, (int) ($addon['qty_per_item'] ?? 1));
        }
        if (trim($note) !== '') $parts[] = 'Catatan: '.(function_exists('mb_substr') ? mb_substr(trim($note), 0, 100) : substr(trim($note), 0, 100));
        sort($parts, SORT_STRING);
        return $parts
            ? ['key' => 'legacy:'.hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR)),
                'label' => implode(' · ', $parts), 'evidence' => 'unverified_legacy_note_or_addon']
            : ['key' => 'none', 'label' => 'None', 'evidence' => 'no_modifier_evidence'];
    }

    public static function coverage(array $consumptions, string $expectedDate): array
    {
        $posted = null;
        $pending = false;
        $exception = null;
        $reversed = false;
        foreach ($consumptions as $event) {
            $type = (string) ($event->movement_type ?? '');
            $status = (string) ($event->status ?? '');
            if ($type === 'sale_consumption') {
                if ($status === 'posted') $posted = $event;
                elseif ($status === 'reversed') $reversed = true;
                else $pending = true;
            }
            if ($type === 'exception' && $status === 'open') $exception = $event;
        }
        if ($posted !== null) {
            $actualDate = substr((string) ($posted->business_date ?? ''), 0, 10);
            if ($actualDate !== $expectedDate) {
                return ['status' => 'date_mismatch', 'cost' => '0.00', 'metadata' => null,
                    'exception_code' => 'BUSINESS_DATE_MISMATCH'];
            }
            return ['status' => 'posted', 'cost' => (string) ($posted->total_cost ?? '0.00'),
                'metadata' => self::metadata($posted->metadata ?? null), 'exception_code' => null];
        }
        if ($exception !== null) return ['status' => 'exception', 'cost' => '0.00',
            'metadata' => null, 'exception_code' => (string) ($exception->exception_code ?? 'UNSPECIFIED')];
        if ($reversed) return ['status' => 'reversed', 'cost' => '0.00', 'metadata' => null,
            'exception_code' => 'POSTED_CONSUMPTION_REVERSED'];
        return ['status' => $pending ? 'processing' : 'unprocessed', 'cost' => '0.00',
            'metadata' => null, 'exception_code' => null];
    }

    private static function metadata(mixed $value): ?array
    {
        if (is_array($value)) return $value;
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : null;
        }
        return null;
    }
}
