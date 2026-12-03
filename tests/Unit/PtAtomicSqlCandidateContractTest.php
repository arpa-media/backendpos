<?php

namespace Tests\Unit;

use App\Services\Finance\PtAtomicSqlCandidateExecutor;
use App\Services\Finance\PtAtomicSqlWriteSetCandidate;
use App\Services\Finance\PtSingleWriterTransactionBlueprint;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class PtAtomicSqlCandidateContractTest extends TestCase
{
    private function gp(): array
    {
        return [
            'id' => '01M82B3DBZX0M1QR7WN9KC5VEM',
            'company_code' => 'BKJB',
            'status' => 'DRAFT',
            'posting_version' => 0,
            'source_key' => 'SAMPLE-GP-01',
            'source_fingerprint' => str_repeat('c', 64),
            'business_date' => '2026-11-25',
            'posting_no' => 'GP-TEST-01',
            'description' => 'Contoh jurnal',
        ];
    }

    private function journal(): array
    {
        return [
            'company_code' => 'BKJB',
            'balanced' => true,
            'total_debit' => '100.05',
            'total_credit' => '100.05',
            'lines' => [
                [
                    'company_code' => 'BKJB', 'company_coa_id' => '01M82B3DBZX0M1QR7WN9KC5AAA',
                    'account_code' => '101', 'account_name' => 'Kas',
                    'account_type' => 'ASSET', 'normal_balance' => 'DEBIT',
                    'debit' => '100.05', 'credit' => '0.00', 'description' => 'Debit',
                ],
                [
                    'company_code' => 'BKJB', 'company_coa_id' => '01M82B3DBZX0M1QR7WN9KC5AAB',
                    'account_code' => '201', 'account_name' => 'Hutang',
                    'account_type' => 'LIABILITY', 'normal_balance' => 'CREDIT',
                    'debit' => '0.00', 'credit' => '100.05', 'description' => 'Kredit',
                ],
            ],
        ];
    }

    private function builder(): PtAtomicSqlWriteSetCandidate
    {
        return new PtAtomicSqlWriteSetCandidate(new PtSingleWriterTransactionBlueprint());
    }

    public function test_schema_exact_writeset_preserves_exact_money_pt_and_version_without_db(): void
    {
        $set = $this->builder()->build($this->gp(), $this->journal());
        $this->assertSame('100.05', $set['journal_header']['total_debit']);
        $this->assertSame('100.05', $set['journal_header']['total_credit']);
        $this->assertSame('BKJB', $set['gp_link']['company_code']);
        $this->assertSame(1, $set['gp_link']['posting_version']);
        $this->assertSame('ASSET', $set['journal_lines'][0]['account_type']);
        $this->assertSame('CREDIT', $set['journal_lines'][1]['normal_balance']);
        $this->assertFalse($set['posting_enabled']);
        $this->assertSame(0, $set['database_writes']);
    }

    public function test_wrong_pt_is_rejected_before_sql(): void
    {
        $journal = $this->journal();
        $journal['lines'][1]['company_code'] = 'APB';
        $this->expectException(InvalidArgumentException::class);
        $this->builder()->build($this->gp(), $journal);
    }

    public function test_missing_account_semantics_is_rejected(): void
    {
        $journal = $this->journal();
        $journal['lines'][0]['normal_balance'] = '';
        $this->expectException(InvalidArgumentException::class);
        $this->builder()->build($this->gp(), $journal);
    }

    public function test_invalid_business_date_is_rejected(): void
    {
        $gp = $this->gp();
        $gp['business_date'] = '2026-02-30';
        $this->expectException(InvalidArgumentException::class);
        $this->builder()->build($gp, $this->journal());
    }

    public function test_production_sql_entrypoint_is_locked_without_database(): void
    {
        $this->expectException(LogicException::class);
        (new PtAtomicSqlCandidateExecutor())->postToProduction();
    }
}
