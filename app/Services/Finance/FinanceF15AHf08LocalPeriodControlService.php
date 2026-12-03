<?php

namespace App\Services\Finance;

use InvalidArgumentException;
use LogicException;

/**
 * Local-only UI facade for the existing F03-HF06 SHA/ACK period writer.
 * There is no fallback to an unguarded update of accounting period rows.
 */
final class FinanceF15AHf08LocalPeriodControlService
{
    public function __construct(private readonly FinanceF03Hf06StagingPtWriter $writer) {}

    public function enabled(): bool
    {
        return config('finance_f15a_hf08.local_period_ui_enabled', false) === true
            && app(FinanceF15ALocalGpWriterService::class)->isActive();
    }

    public function status(string $company, string $period): array
    {
        if (!$this->enabled()) {
            return ['enabled' => false, 'test_only' => true, 'database_writes' => 0,
                'production_writer_armed' => false];
        }
        $this->assertScope($company, $period);
        $opts = $this->options($period);
        $open = $this->writer->plan($company, 'period-open', $opts);
        $lock = $this->writer->plan($company, 'period-lock', $opts);
        $evidence = $open['evidence'];
        $approval = trim((string)($evidence['prior_approval_reference'] ?? ''));
        $state = $evidence['prior_is_locked'] === null ? 'MISSING'
            : ($evidence['prior_is_locked'] ? 'LOCKED' : (mb_strlen($approval) < 10 ? 'OPEN_UNAPPROVED' : 'OPEN'));
        return [
            'contract' => 'ERP-FIX-FINANCE-F15-A-HF08',
            'mode' => 'LOCAL_PERIOD_UI_READ_ONLY', 'enabled' => true,
            'company_code' => $company, 'period_ym' => $period,
            'state' => $state, 'is_locked' => $evidence['prior_is_locked'],
            'approval_reference' => $evidence['prior_approval_reference'],
            'open_plan_sha256' => $open['plan_sha256'],
            'lock_plan_sha256' => $lock['plan_sha256'],
            'open_blockers' => $open['blockers'], 'lock_blockers' => $lock['blockers'],
            'test_only' => true, 'database_writes' => 0,
            'production_writer_armed' => false,
        ];
    }

    public function apply(string $company, string $period, string $action,
        string $sha256, string $approval, string $actor): array
    {
        if (!$this->enabled()) throw new LogicException('Override periode hanya untuk dummy local pos_jaya dengan opt-in eksplisit.');
        $this->assertScope($company, $period);
        if (!in_array($action, ['period-open', 'period-lock'], true)) {
            throw new InvalidArgumentException('Aksi hanya Buka Periode atau Tutup Periode.');
        }
        if (!preg_match('/^[a-f0-9]{64}$/iD', $sha256)) {
            throw new InvalidArgumentException('Preview SHA-256 periode wajib dan harus valid.');
        }
        $approval = trim($approval);
        if (mb_strlen($approval) < 10 || mb_strlen($approval) > 180) {
            throw new InvalidArgumentException('Referensi/alasan persetujuan wajib 10–180 karakter.');
        }
        $opts = $this->options($period) + ['approval' => $approval];
        $preview = $this->writer->plan($company, $action, $opts);
        if ($preview['blockers'] !== [] || !hash_equals($preview['plan_sha256'], strtolower($sha256))) {
            throw new LogicException('Periode berubah setelah preview; muat ulang dan konfirmasi kembali.');
        }
        $ack = $action === 'period-open'
            ? 'OPEN_LOCAL_POS_JAYA_PERIOD_ONLY' : 'LOCK_LOCAL_POS_JAYA_PERIOD_ONLY';
        $result = $this->writer->apply($company, $action, $opts,
            $sha256, $ack, $actor);
        return [
            'contract' => 'ERP-FIX-FINANCE-F15-A-HF08',
            'mode' => 'LOCAL_PERIOD_UI_EXPLICIT_APPLY',
            'status' => $result['status'], 'company_code' => $company,
            'period_ym' => $period, 'is_locked' => $action === 'period-lock',
            'database_writes' => $result['database_writes'],
            'legacy_journal_writes' => 0, 'gl_posted' => false,
            'production_writer_armed' => false, 'test_only' => true,
        ];
    }

    private function assertScope(string $company, string $period): void
    {
        if (!in_array($company, ['BKJB', 'MDMF'], true)) {
            throw new InvalidArgumentException('Finance TKJ hanya BKJB/MDMF; APB dipisahkan pada Housemade.');
        }
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $period)) {
            throw new InvalidArgumentException('Periode wajib YYYY-MM.');
        }
    }

    private function options(string $period): array
    {
        return ['period' => $period, 'expected_db' => 'pos_jaya',
            'allow_local_pos_jaya' => true];
    }
}
