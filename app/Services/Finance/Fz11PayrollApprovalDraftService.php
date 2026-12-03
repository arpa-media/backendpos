<?php

namespace App\Services\Finance;

use App\Services\ErpV11\I13PayrollAccrualService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * ERP-FZ11: HR Finance approval -> one GP DRAFT accrual, in the caller's transaction.
 * No permission bypass, direct GL writer, or synthetic CoA mapping.
 */
final class Fz11PayrollApprovalDraftService
{
    public function __construct(private readonly I13PayrollAccrualService $accrual) {}

    public function stageForApprovedHr(string $id, ?string $actor): ?array
    {
        if (DB::transactionLevel() < 1)
            throw new InvalidArgumentException('Approval HR dan pembentukan GP DRAFT wajib dalam satu transaksi.');

        $p = DB::table('finance_payroll_posting_inbox')->where('id', $id)->lockForUpdate()->first();
        if (!$p) throw new InvalidArgumentException('Sumber Payroll/Bonus Finance tidak ditemukan.');
        if ($p->source_system !== 'HR_BACKOFFICE') return null; // historical/manual flow untouched

        // Existing paid/accrued legacy rows are not re-staged or adopted implicitly.
        if (in_array($p->status, ['ACCRUED', 'PARTIALLY_PAID', 'PAID'], true)) return null;
        if ($p->status !== 'APPROVED')
            throw new InvalidArgumentException('Payroll/Bonus HR harus APPROVED sebelum membuat GP DRAFT.');
        if (!in_array((string)$p->company_code, ['BKJB', 'MDMF'], true))
            throw new InvalidArgumentException('FZ11: PT APB belum memiliki writer Payroll V11 tersertifikasi; approval ditahan tanpa jurnal.');
        if ($p->accrual_journal_id || DB::table('finance_payroll_payments')->where('payroll_posting_id', $id)->exists())
            throw new InvalidArgumentException('Batch HR mempunyai jurnal/pembayaran legacy; perlu audit sebelum V11.');

        // Unique source identity is the HR batch within the PT, not the UI request/retry.
        $duplicates = DB::table('finance_payroll_posting_inbox')
            ->where('source_system', 'HR_BACKOFFICE')
            ->where('company_code', $p->company_code)
            ->where('request_type', $p->request_type)
            ->where('payroll_batch_id', $p->payroll_batch_id)
            ->where('id', '<>', $id)->exists();
        if ($duplicates)
            throw new InvalidArgumentException('Batch Payroll/Bonus HR ganda dalam PT; periksa sumber sebelum approval.');

        // I13 owns full snapshot/PPh21/BPJS balance, CoA V11, fingerprint, and GP idempotency.
        // Any readiness error rolls back the Finance approval and HR finalization.
        return $this->accrual->stageAccrual($id, $actor);
    }
}
