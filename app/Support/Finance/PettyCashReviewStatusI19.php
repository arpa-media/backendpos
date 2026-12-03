<?php

namespace App\Support\Finance;

/** Pure daily status rule, separate from the existing report-created-on-read behavior. */
final class PettyCashReviewStatusI19
{
    public const INPUT = 'INPUT';
    public const NIHIL = 'NIHIL';
    public const BELUM_INPUT = 'BELUM_INPUT';

    public static function resolve(int $expenseCount, bool $activeNilConfirmation): string
    {
        if ($expenseCount > 0) return self::INPUT;
        if ($activeNilConfirmation) return self::NIHIL;
        return self::BELUM_INPUT;
    }
}
