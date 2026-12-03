<?php

namespace App\Support\Finance;

use App\Support\TransactionDate;

/** Sort chronologically inside the outlet's canonical business day (WITA 01:00 cutover). */
final class FinanceCashEventOrderI20
{
    public static function key(string $time, string $timezone, int $priority = 1): string
    {
        $hour = (int) substr($time, 0, 2);
        $minute = (int) substr($time, 3, 2);
        if ($hour < TransactionDate::businessDayStartHour($timezone)) $hour += 24;
        return sprintf('%02d:%02d|%d', $hour, $minute, $priority);
    }
}
