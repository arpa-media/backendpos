<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

/** No floats: opening/closing balances are stocks, all other fields are interval flows. */
final class I12HppMovementMath
{
    public const FLOW = ['os_qty', 'wh_qty', 'net_sold_consumption_qty', 'other_movement_qty',
        'spoil_qty', 'gross_shortage_qty', 'residual_shortage_qty', 'surplus_qty'];

    public static function zero(): array
    {
        return array_fill_keys(self::FLOW, I08VarianceMath::ZERO);
    }

    /**
     * A sequence of daily I10 rows must have the same SKU, consecutive days and chained
     * closing/opening. Every daily I10 delta must be exactly zero. Missing cannot be 0.
     * @param array<int,array<string,mixed>> $days sorted ascending
     */
    public static function aggregate(string $skuId, array $days): array
    {
        if (! $days) throw new \InvalidArgumentException('No daily records for SKU.');
        $flow = self::zero(); $warnings = []; $history = []; $missingFields = [];
        $first = $days[0]; $prev = null;
        foreach ($days as $day) {
            if ((string) ($day['sku_id'] ?? '') !== $skuId) throw new \InvalidArgumentException('Mixed SKU.');
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', (string) ($day['date'] ?? ''))) throw new \InvalidArgumentException('Invalid date.');
            if ($prev !== null) {
                $nextDate = (new \DateTimeImmutable($prev['date']))->modify('+1 day')->format('Y-m-d');
                if ($day['date'] !== $nextDate) $warnings[] = 'NON_CONSECUTIVE_DAILY_SOURCE';
                if (($prev['closing_opname_qty'] ?? null) === null || ($day['opening_qty'] ?? null) === null) {
                    $warnings[] = 'CROSS_DAY_BALANCE_MISSING';
                } elseif (I08VarianceMath::normalize((string) $prev['closing_opname_qty']) !==
                    I08VarianceMath::normalize((string) $day['opening_qty'])) {
                    $warnings[] = 'CROSS_DAY_OPENING_CLOSING_MISMATCH';
                }
            }
            foreach (self::FLOW as $field) {
                if (! array_key_exists($field, $day) || $day[$field] === null) {
                    $warnings[] = 'MISSING_FLOW:'.$field.':'.$day['date'];
                    $missingFields[$field] = true;
                    continue;
                }
                $flow[$field] = I08VarianceMath::add($flow[$field], (string) $day[$field]);
            }
            $rowComplete = ! in_array(null, array_values(array_intersect_key($day, array_flip(self::FLOW))), true)
                && count(array_intersect_key($day, array_flip(self::FLOW))) === count(self::FLOW);
            if (! $rowComplete || ! array_key_exists('opening_qty', $day) || $day['opening_qty'] === null ||
                ! array_key_exists('closing_opname_qty', $day) || $day['closing_opname_qty'] === null) {
                $warnings[] = 'MISSING_OPNAME_BALANCE:'.$day['date'];
            } else {
                $check = I10ValueCogsMath::reconcile((string) $day['opening_qty'],
                    (string) $day['os_qty'], (string) $day['wh_qty'],
                    (string) $day['net_sold_consumption_qty'], (string) $day['other_movement_qty'],
                    (string) $day['spoil_qty'], (string) $day['residual_shortage_qty'],
                    (string) $day['surplus_qty'], (string) $day['closing_opname_qty']);
                if ($check['delta_to_opname'] !== I08VarianceMath::ZERO) $warnings[] = 'DAILY_RECONCILIATION_FAILED:'.$day['date'];
            }
            foreach (($day['warnings'] ?? []) as $warning) $warnings[] = (string) $warning.':'.$day['date'];
            $history[] = $day;
            $prev = $day;
        }
        $opening = $first['opening_qty'] ?? null;
        $closing = $prev['closing_opname_qty'] ?? null;
        $delta = null;
        if ($opening !== null && $closing !== null && $missingFields === []) {
            $check = I10ValueCogsMath::reconcile((string) $opening, $flow['os_qty'], $flow['wh_qty'],
                $flow['net_sold_consumption_qty'], $flow['other_movement_qty'], $flow['spoil_qty'],
                $flow['residual_shortage_qty'], $flow['surplus_qty'], (string) $closing);
            $delta = $check['delta_to_opname'];
            if ($delta !== I08VarianceMath::ZERO) $warnings[] = 'PERIOD_RECONCILIATION_FAILED';
        }
        $warnings = array_values(array_unique($warnings)); sort($warnings, SORT_STRING);
        return [
            'sku_id' => $skuId,
            'opening_qty' => $opening === null ? null : I08VarianceMath::normalize((string) $opening),
            ...array_map(static fn ($field) => isset($missingFields[$field]) ? null : $flow[$field], array_combine(self::FLOW, self::FLOW)),
            'closing_opname_qty' => $closing === null ? null : I08VarianceMath::normalize((string) $closing),
            'reconciliation_delta_qty' => $delta,
            'source_days' => count($history),
            'days' => $history,
            'warnings' => $warnings,
            'quantity_reconciled' => $warnings === [] && $delta === I08VarianceMath::ZERO,
        ];
    }
}
