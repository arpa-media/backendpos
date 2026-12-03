<?php

namespace Tests\Unit;

use App\Services\Finance\PtJournalDraftPlanner;
use App\Services\Finance\PtJournalPostingSafetyGate;
use LogicException;
use PHPUnit\Framework\TestCase;

final class PtJournalDraftPlannerMoneyTest extends TestCase
{
    public function test_money_is_represented_as_exact_integer_cents(): void
    {
        self::assertSame(0, PtJournalDraftPlanner::decimalToCents('0'));
        self::assertSame(100, PtJournalDraftPlanner::decimalToCents('1.00'));
        self::assertSame(250000005, PtJournalDraftPlanner::decimalToCents('2500000.05'));
        self::assertSame('2500000.05', PtJournalDraftPlanner::centsToDecimal(250000005));
    }

    public function test_company_posting_is_locked_at_contract_stage(): void
    {
        $this->expectException(LogicException::class);
        (new PtJournalPostingSafetyGate())->assertAllowedToWrite();
    }
}
