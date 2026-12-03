<?php

namespace Tests\Unit;

use App\Services\Finance\PtSingleWriterTransactionBlueprint;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PtSingleWriterTransactionBlueprintTest extends TestCase
{
    private function gp(): array
    {
        return [
            'id' => '01M82B3DBZX0M1QR7WN9KC5VEM',
            'company_code' => 'BKJB', 'status' => 'DRAFT', 'posting_version' => 0,
            'source_key' => 'GP-EXAMPLE', 'source_fingerprint' => str_repeat('a', 64),
        ];
    }

    private function journal(): array
    {
        return [
            'company_code' => 'BKJB', 'balanced' => true,
            'total_debit' => '100.05', 'total_credit' => '100.05',
            'lines' => [
                ['company_code' => 'BKJB', 'company_coa_id' => '01M82B3DBZX0M1QR7WN9KC5AAA', 'account_code' => '101', 'debit' => '100.05', 'credit' => '0.00'],
                ['company_code' => 'BKJB', 'company_coa_id' => '01M82B3DBZX0M1QR7WN9KC5AAB', 'account_code' => '201', 'debit' => '0.00', 'credit' => '100.05'],
            ],
        ];
    }

    public function test_blueprint_balances_exact_cents_without_writes(): void
    {
        $result = (new PtSingleWriterTransactionBlueprint())->build($this->gp(), $this->journal());
        $this->assertSame('100.05', $result['debit']);
        $this->assertSame('100.05', $result['credit']);
        $this->assertFalse($result['posting_enabled']);
        $this->assertSame(0, $result['database_writes']);
    }

    public function test_posted_gp_is_rejected(): void
    {
        $gp = $this->gp(); $gp['status'] = 'POSTED';
        $this->expectException(InvalidArgumentException::class);
        (new PtSingleWriterTransactionBlueprint())->build($gp, $this->journal());
    }

    public function test_foreign_pt_account_is_rejected(): void
    {
        $journal = $this->journal(); $journal['lines'][0]['company_code'] = 'APB';
        $this->expectException(InvalidArgumentException::class);
        (new PtSingleWriterTransactionBlueprint())->build($this->gp(), $journal);
    }

    public function test_unbalanced_amount_is_rejected(): void
    {
        $journal = $this->journal(); $journal['lines'][1]['credit'] = '100.04';
        $this->expectException(InvalidArgumentException::class);
        (new PtSingleWriterTransactionBlueprint())->build($this->gp(), $journal);
    }
}
