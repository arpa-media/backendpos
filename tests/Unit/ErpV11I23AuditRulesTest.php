<?php

namespace Tests\Unit;

use App\Support\ErpV11\I23AuditRules;
use PHPUnit\Framework\TestCase;

final class ErpV11I23AuditRulesTest extends TestCase
{
    public function test_settlement_24500_has_exact_cents(): void
    {
        self::assertTrue(I23AuditRules::settlementBalanced('24500.00','24300.00','200.00','0'));
        self::assertFalse(I23AuditRules::settlementBalanced('24500.00','24299.99','200.00','0'));
    }

    public function test_zero_journal_is_not_postable(): void
    {
        self::assertFalse(I23AuditRules::journalBalanced('0','0'));
        self::assertTrue(I23AuditRules::journalBalanced('100','100.00'));
    }

    public function test_invalid_business_date_rejected(): void
    {
        self::assertFalse(I23AuditRules::isBusinessDate('2026-02-29'));
        self::assertTrue(I23AuditRules::isBusinessDate('2028-02-29'));
    }
}
