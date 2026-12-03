<?php

namespace App\Support\Finance;

/** Pure historical/canonical status normalizer for the I17 completeness view. */
final class OverhandleReviewStatusI17
{
    public const HISTORICAL = [
        'opening' => 'report_1',
        'over' => 'report_2',
        'closing' => 'report_4',
    ];

    public static function consolidate(iterable $records): array
    {
        $grouped = [];
        foreach ($records as $report) {
            $raw = (string) $report->shift_type;
            $slot = self::HISTORICAL[$raw] ?? $raw;
            if (!in_array($slot, ['report_1', 'report_2', 'report_3', 'report_4'], true)) continue;
            $outletId = (string) $report->outlet_id;
            $candidate = [
                'filled' => true,
                'name' => trim((string) ($report->report_name ?? '')) ?: strtoupper(str_replace('_', ' ', $slot)),
                'snapshot_time' => substr((string) ($report->snapshot_time ?? ''), 0, 5),
                'updated_at' => (string) ($report->updated_at ?? ''),
                'legacy' => $raw !== $slot,
            ];
            $previous = $grouped[$outletId][$slot] ?? null;
            // Modern Report 1/2/4 overrides historical records; never count
            // duplicate legacy and modern reports as two separate slots.
            if ($previous === null || ($previous['legacy'] && !$candidate['legacy'])) {
                $grouped[$outletId][$slot] = $candidate;
            }
        }
        return $grouped;
    }
}
