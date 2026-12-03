<?php

namespace App\Services\Warehouse\LogisticsV3;

/** Pure, testable V5-I12 document-state rule. No stock posting side effects. */
final class CheckerReadyDecisionV5I12
{
    public static function status(string $current, bool $hasOutstanding, bool $allOutstandingReady, bool $hasDeliveryOrder): string
    {
        if (! in_array($current, ['queued','preparing','ready'], true) || ! $hasOutstanding) return $current;
        if ($allOutstandingReady) return 'ready';
        if ($current === 'ready') return $hasDeliveryOrder ? 'preparing' : 'queued';
        return $current;
    }
}
