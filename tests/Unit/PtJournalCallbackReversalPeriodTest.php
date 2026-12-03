<?php

namespace Tests\Unit;

use App\Services\Finance\PtJournalCallbackAdapterCompatibility;
use App\Services\Finance\PtJournalPeriodEvidenceService;
use App\Services\Finance\PtJournalReversalBlueprint;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class PtJournalCallbackReversalPeriodTest extends TestCase
{
    private function entry(): array
    {
        return [
            'id' => '01M82B3DBZX0M1QR7WN9KC5AA1',
            'company_code' => 'BKJB', 'status' => 'POSTED', 'source_type' => 'GENERAL',
            'source_id' => '01M82B3DBZX0M1QR7WN9KC5VEM',
            'journal_date' => '2026-11-25', 'business_date' => '2026-11-24',
            'reversal_journal_id' => null, 'reversal_of_journal_id' => null,
            'total_debit' => '2530000.50', 'total_credit' => '2530000.50',
        ];
    }

    private function link(): array
    {
        return [
            'company_code' => 'BKJB',
            'journal_entry_id' => '01M82B3DBZX0M1QR7WN9KC5AA1',
            'general_posting_id' => '01M82B3DBZX0M1QR7WN9KC5VEM',
            'posting_version' => 1,
        ];
    }

    private function lines(): array
    {
        return [
            ['company_code' => 'BKJB', 'company_coa_id' => '01M82B3DBZX0M1QR7WN9KC5AAB',
                'account_code' => '101', 'account_name' => 'Kas', 'account_type' => 'ASSET',
                'normal_balance' => 'DEBIT', 'debit' => '2530000.50', 'credit' => '0.00'],
            ['company_code' => 'BKJB', 'company_coa_id' => '01M82B3DBZX0M1QR7WN9KC5AAC',
                'account_code' => '201', 'account_name' => 'Hutang', 'account_type' => 'LIABILITY',
                'normal_balance' => 'CREDIT', 'debit' => '0.00', 'credit' => '2530000.50'],
        ];
    }

    public function test_reversal_swaps_exact_cents_and_retains_pt_account_identity(): void
    {
        $p = (new PtJournalReversalBlueprint())->prepare(
            $this->entry(), $this->link(), $this->lines(), '2026-11-26', 'Koreksi invoice'
        );
        $this->assertSame('REVERSAL_PREVIEW_ONLY_PRODUCTION_LOCKED', $p['status']);
        $this->assertSame('0.00', $p['lines'][0]['debit']);
        $this->assertSame('2530000.50', $p['lines'][0]['credit']);
        $this->assertSame('2530000.50', $p['lines'][1]['debit']);
        $this->assertSame('0.00', $p['lines'][1]['credit']);
        $this->assertSame('BKJB', $p['lines'][1]['company_code']);
        $this->assertFalse($p['posting_enabled']);
        $this->assertSame(0, $p['database_writes']);
        $this->assertFalse($p['business_date_policy_approved']);
    }

    public function test_reversal_rejects_duplicate_reversal(): void
    {
        $entry = $this->entry();
        $entry['reversal_journal_id'] = '01M82B3DBZX0M1QR7WN9KC5DDD';
        $this->expectException(InvalidArgumentException::class);
        (new PtJournalReversalBlueprint())->prepare($entry, $this->link(), $this->lines(), '2026-11-26', 'Koreksi');
    }

    public function test_reversal_rejects_foreign_company_account(): void
    {
        $lines = $this->lines();
        $lines[1]['company_code'] = 'APB';
        $this->expectException(InvalidArgumentException::class);
        (new PtJournalReversalBlueprint())->prepare($this->entry(), $this->link(), $lines, '2026-11-26', 'Koreksi');
    }

    public function test_reversal_rejects_wrong_gp_journal_link(): void
    {
        $link = $this->link();
        $link['general_posting_id'] = '01M82B3DBZX0M1QR7WN9KC5AAA';
        $this->expectException(InvalidArgumentException::class);
        (new PtJournalReversalBlueprint())->prepare($this->entry(), $link, $this->lines(), '2026-11-26', 'Koreksi');
    }

    public function test_reversal_rejects_balance_mismatch(): void
    {
        $lines = $this->lines();
        $lines[0]['debit'] = '2530000.49';
        $this->expectException(InvalidArgumentException::class);
        (new PtJournalReversalBlueprint())->prepare($this->entry(), $this->link(), $lines, '2026-11-26', 'Koreksi');
    }

    public function test_invalid_period_date_fails_closed_without_db(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PtJournalPeriodEvidenceService::assertDate('2026-02-30');
    }

    public function test_i11_i18_callbacks_remain_blocked_pending_pt_id_adapter(): void
    {
        $root = dirname(__DIR__, 2);
        $result = (new PtJournalCallbackAdapterCompatibility())->inspect($root);
        $this->assertCount(8, $result['modules']);
        $this->assertTrue($result['modules'][0]['hooks']['afterGeneralPost']);
        $this->assertTrue($result['modules'][1]['reads_legacy_journal_tables']);
        $this->assertTrue($result['modules'][6]['reads_legacy_journal_tables']);
        $this->assertFalse($result['production_callbacks_compatible']);
        $this->assertSame(0, $result['database_writes']);
    }

    public function test_real_callback_dispatch_is_never_available(): void
    {
        $this->expectException(LogicException::class);
        (new PtJournalCallbackAdapterCompatibility())->assertPtCallbackDispatchAllowed();
    }
}
