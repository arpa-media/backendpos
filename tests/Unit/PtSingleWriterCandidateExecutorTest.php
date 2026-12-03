<?php

namespace Tests\Unit;

use App\Services\Finance\PtSingleWriterCandidateExecutor;
use App\Services\Finance\PtSingleWriterCandidateMemoryStore;
use App\Services\Finance\PtSingleWriterTransactionBlueprint;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PtSingleWriterCandidateExecutorTest extends TestCase
{
    private function gp(string $company = 'BKJB'): array
    {
        return [
            'id' => '01M82B3DBZX0M1QR7WN9KC5VEM',
            'company_code' => $company,
            'status' => 'DRAFT',
            'posting_version' => 0,
            'source_key' => 'GP-CANDIDATE-001',
            'source_fingerprint' => str_repeat('a', 64),
        ];
    }

    private function journal(string $company = 'BKJB'): array
    {
        return [
            'company_code' => $company,
            'balanced' => true,
            'total_debit' => '100.05',
            'total_credit' => '100.05',
            'lines' => [
                ['company_code' => $company, 'company_coa_id' => '01M82B3DBZX0M1QR7WN9KC5AAB',
                    'account_code' => '101', 'account_name' => 'Kas PT', 'debit' => '100.05', 'credit' => '0.00'],
                ['company_code' => $company, 'company_coa_id' => '01M82B3DBZX0M1QR7WN9KC5AAC',
                    'account_code' => '201', 'account_name' => 'Hutang PT', 'debit' => '0.00', 'credit' => '100.05'],
            ],
        ];
    }

    private function executor(): PtSingleWriterCandidateExecutor
    {
        return new PtSingleWriterCandidateExecutor(new PtSingleWriterTransactionBlueprint());
    }

    public function test_atomic_memory_transaction_and_idempotent_replay(): void
    {
        $report = $this->executor()->simulate($this->gp(), $this->journal());
        $this->assertSame('SIMULATED_SINGLE_WRITER_PRODUCTION_LOCKED', $report['status']);
        $this->assertFalse($report['first_attempt']['idempotent']);
        $this->assertTrue($report['replay_attempt']['idempotent']);
        $this->assertSame('POSTED', $report['state']['posting_status']);
        $this->assertSame(1, $report['state']['journal_count']);
        $this->assertSame(1, $report['state']['gp_link_count']);
        $this->assertSame(2, $report['state']['line_count']);
        $this->assertSame(8, $report['state']['before_hook_simulations']);
        $this->assertSame(8, $report['state']['after_hook_simulations']);
        $this->assertCount(16, $report['state']['hook_order']);
        $this->assertStringStartsWith('before:', $report['state']['hook_order'][0]);
        $this->assertStringStartsWith('after:', $report['state']['hook_order'][15]);
        $this->assertSame(0, $report['state']['database_writes']);
    }

    public function test_legacy_history_fails_closed(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Legacy GP journal history');
        $this->executor()->simulate($this->gp(), $this->journal(), true);
    }

    public function test_pt_mismatch_fails_blueprint(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->executor()->simulate($this->gp('BKJB'), $this->journal('APB'));
    }

    public function test_source_fingerprint_drift_fails_before_any_simulated_write(): void
    {
        $gp = $this->gp();
        $memory = new PtSingleWriterCandidateMemoryStore($gp);
        $modified = $gp;
        $modified['source_fingerprint'] = str_repeat('b', 64);
        $this->expectException(LogicException::class);
        $this->executor()->attemptInMemory($memory, $modified, $this->journal());
    }

    /** @dataProvider failureStages */
    public function test_simulated_fault_rolls_back_every_table_and_hook(string $stage): void
    {
        $gp = $this->gp();
        $memory = new PtSingleWriterCandidateMemoryStore($gp, false, $stage);
        try {
            $this->executor()->attemptInMemory($memory, $gp, $this->journal());
            $this->fail('Expected injected failure at '.$stage);
        } catch (RuntimeException $error) {
            $this->assertSame('SIMULATED_FAULT_'.$stage, $error->getMessage());
        }
        $state = $memory->snapshot();
        $this->assertSame('DRAFT', $state['posting_status']);
        $this->assertSame(0, $state['posting_version']);
        $this->assertSame(0, $state['journal_count']);
        $this->assertSame(0, $state['line_count']);
        $this->assertSame(0, $state['gp_link_count']);
        $this->assertSame([], $state['hook_order']);
    }

    public static function failureStages(): array
    {
        return [
            'lines' => ['AFTER_LINES'],
            'link' => ['AFTER_LINK'],
            'gp_status' => ['AFTER_GP_UPDATE'],
            'callbacks' => ['AFTER_CALLBACKS'],
        ];
    }

    public function test_production_writer_is_unconditionally_locked(): void
    {
        $this->expectException(LogicException::class);
        $this->executor()->postToProduction();
    }
}
