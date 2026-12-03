<?php

namespace App\Support;

/**
 * ERP V5 I10 — deterministic elapsed-hours check for an outlet business day.
 * E.g. Makassar cutoff 01:00 means hour 00:00 is the LAST hour of that date.
 */
final class HourlyBusinessClockV5I10
{
    public static function hasElapsed(int $hour, int $currentHour, int $startHour): bool
    {
        $hour = (($hour % 24) + 24) % 24;
        $currentHour = (($currentHour % 24) + 24) % 24;
        $startHour = (($startHour % 24) + 24) % 24;

        return (($hour - $startHour + 24) % 24) <= (($currentHour - $startHour + 24) % 24);
    }
}
