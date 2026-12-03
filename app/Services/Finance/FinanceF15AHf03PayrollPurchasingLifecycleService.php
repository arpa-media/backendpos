<?php

namespace App\Services\Finance;

use App\Services\ErpV11\I13PayrollAccrualService;
use App\Services\ErpV11\I14FundExpensePostingService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * F15-A-HF03: opt-in LOCAL ONLY I13/I14 lifecycle and accounting evidence.
 * PT journal IDs exist only in HF03 typed domain sidecar, never legacy FKs.
 * Called inside the existing F03-HF06 PT writer transaction.
 */
final class FinanceF15AHf03PayrollPurchasingLifecycleService
{
    private const SIDECAR = 'finance_f03_hf03_pt_domain_journal_refs';
    private const ACC = 'finance_v11_i13_payroll_accruals';
    private const PAY = 'finance_v11_i13_payroll_payments';
    private const PUR = 'finance_v11_i14_events';

    public function enabled(): bool
    {
        return app(FinanceF15ALocalGpWriterService::class)->laneStatus()['payroll_purchasing_domain_enabled'];
    }

    public function preview(object $gp, array $domain, string $action): array
    {
        if (!$this->enabled()) throw new LogicException('HF03 I13/I14 hanya tersedia pada lane lokal dengan flag tersendiri.');
        if (!in_array($action, ['post','reverse'], true)) throw new InvalidArgumentException('Action HF03 tidak valid.');
        $sources = $domain['domain_sources'] ?? [];
        if (count($sources) !== 1 || $domain['findings'] !== [])
            throw new LogicException('HF03 memerlukan satu sumber domain tanpa temuan FK/lineage.');
        $source = $sources[0];
        $module = $source['module'];
        $table = $source['source_table'];
        if (!in_array([$module, $table], [
            ['I13', self::ACC], ['I13', self::PAY], ['I14', self::PUR],
        ], true) || !$source['company_verified']
            || $source['legacy_posted_journal_id'] !== null
            || $source['legacy_reversal_journal_id'] !== null) {
            throw new LogicException('PT journal tidak boleh dipasang ke FK legacy atau domain lain.');
        }
        $meta = json_decode((string) $gp->metadata, true);
        $contract = is_array($meta) ? ($meta['f15a_hf03'] ?? []) : [];
        $kind = $module === 'I13' ? ($table === self::ACC ? 'ACCRUAL' : 'PAYMENT') : null;
        $event = DB::table($table)->where('id', $source['source_row_id'])
            ->where('general_posting_id', $gp->id)->where('company_code', $gp->company_code)->first();
        if (!$event || !is_array($contract)) throw new LogicException('Event domain I13/I14 tidak tersedia.');
        $identity = $module === 'I13'
            ? 'ERP_F15A_HF03_I13:'.$kind.':'.strtoupper((string) $event->id)
            : 'ERP_F15A_HF03_I14:'.$event->stage.':'.strtoupper((string) $event->id);
        $expectedModule = $module === 'I13' ? 'PAYROLL' : 'BIAYA';
        $expectedCode = $module === 'I13' ? 'ERP11_PAYROLL' : 'ERP11_BIAYA';
        // I13 payment schema has no source_fingerprint column; its immutable
        // draft fingerprint is sealed in native GP metadata and re-derived.
        $sourceFingerprint = $table === self::PAY
            ? (string)($contract['source_fingerprint'] ?? '')
            : (string)($event->source_fingerprint ?? '');
        if (($meta['posting_mode'] ?? '') !== 'V11_NATIVE_SNAPSHOT'
            || ($meta['source_module'] ?? '') !== $expectedModule
            || (string) $gp->source_code !== $expectedCode
            || (string) ($meta['source_identity'] ?? '') !== $identity
            || (string) ($contract['source_identity'] ?? '') !== $identity
            || (string) ($contract['source_row_id'] ?? '') !== (string) $event->id
            || (string) ($contract['module'] ?? '') !== $module
            || !hash_equals($sourceFingerprint, (string) ($contract['source_fingerprint'] ?? ''))
            || (string) $gp->source_key !== 'ERP11:'.$gp->company_code.':'.($gp->outlet_id ?: 'PT').':'.$expectedModule.':'.hash('sha256', $identity)) {
            throw new LogicException('HF03 hanya menerima GP DRAFT native I13/I14, bukan legacy I10/adopsi.');
        }
        if ($module === 'I14' && (($contract['stage'] ?? '') !== $event->stage || $event->stage === 'PO_COMMITMENT'))
            throw new LogicException('PO commitment bukan jurnal atau source stage telah berubah.');
        if ($module === 'I13' && ($contract['kind'] ?? '') !== $kind)
            throw new LogicException('Jenis payroll accrual/payment tidak cocok.');
        $expectedStatus = $action === 'post' ? 'DRAFT' : 'POSTED';
        $expectedVersion = $action === 'post' ? 0 : 1;
        if ($gp->status !== $expectedStatus || (int) $gp->posting_version !== $expectedVersion
            || $event->status !== $expectedStatus) throw new LogicException('Status/version GP atau domain tidak valid untuk HF03.');
        $evidence = $module === 'I13'
            ? app(I13PayrollAccrualService::class)->hf03Evidence($gp, $event, (string) $kind)
            : app(I14FundExpensePostingService::class)->hf03Evidence($gp, $event, $action);
        if (!hash_equals($sourceFingerprint, (string) $evidence['fingerprint']))
            throw new LogicException('Fingerprint sumber bisnis berubah sejak freeze.');
        if ($action === 'post') $this->assertFrozen($gp, $evidence['lines']);
        else $this->activeSidecar($gp, $source);
        return ['module'=>$module, 'source_table'=>$table, 'source_row_id'=>(string)$event->id,
            'source_fingerprint'=>$sourceFingerprint, 'action'=>$action,
            'frozen_source_verified'=>$action === 'post', 'legacy_fk_untouched'=>true,
            'business_evidence'=>['kind'=>$kind ?: (string)$event->stage,'line_count'=>count($evidence['lines'])]];
    }

    private function assertFrozen(object $gp, array $expected): void
    {
        $actual = DB::table('finance_f03_gp_v11_draft_lines')->where('general_posting_id', $gp->id)
            ->orderBy('line_no')->get(['company_coa_id','debit','credit']);
        if ($actual->count() !== count($expected) || $actual->count() < 2)
            throw new LogicException('Jumlah baris F03 frozen berubah dari sumber I13/I14.');
        foreach ($expected as $index => $line) {
            $row = $actual[$index];
            if ((string)$row->company_coa_id !== (string)$line['v11_coa_id']
                || PtJournalDraftPlanner::decimalToCents((string)$row->debit) !== PtJournalDraftPlanner::decimalToCents((string)$line['debit'])
                || PtJournalDraftPlanner::decimalToCents((string)$row->credit) !== PtJournalDraftPlanner::decimalToCents((string)$line['credit']))
                throw new LogicException('F03 CoA V11/nominal tidak identik dengan sumber I13/I14 terkini.');
        }
    }

    private function activeSidecar(object $gp, array $source): object
    {
        $row = DB::table(self::SIDECAR)->where('company_code',$gp->company_code)
            ->where('general_posting_id',$gp->id)->where('posting_version',1)
            ->where('module',$source['module'])->where('source_table',$source['source_table'])
            ->where('source_row_id',$source['source_row_id'])->where('status','POSTED')
            ->whereNull('reversal_journal_id')->first();
        if (!$row) throw new LogicException('Reversal HF03 membutuhkan original typed PT sidecar POSTED.');
        return $row;
    }

    private function assertTransaction(): void
    {
        if (!$this->enabled() || DB::transactionLevel() < 1)
            throw new LogicException('Callback I13/I14 harus dalam transaksi writer PT lokal.');
    }

    public function afterPost(object $gp, string $journalId): void
    {
        $this->assertTransaction();
        $sidecar = DB::table(self::SIDECAR)->where('company_code',$gp->company_code)
            ->where('general_posting_id',$gp->id)->where('posting_version',1)
            ->where('journal_entry_id',$journalId)->where('status','POSTED')
            ->whereIn('module',['I13','I14'])->first();
        if (!$sidecar) throw new LogicException('Sidecar PT domain I13/I14 belum tersimpan.');
        $table = (string)$sidecar->source_table;
        if (!in_array($table,[self::ACC,self::PAY,self::PUR],true)) throw new LogicException('Sumber callback tidak valid.');
        $changed = DB::table($table)->where('id',$sidecar->source_row_id)
            ->where('general_posting_id',$gp->id)->where('company_code',$gp->company_code)
            ->where('status','DRAFT')->whereNull('posted_journal_id')->whereNull('reversal_journal_id')
            ->update(['status'=>'POSTED','updated_at'=>now()]);
        if ($changed !== 1) throw new LogicException('CAS POST sumber I13/I14 gagal; rollback PT.');
        if ($table === self::ACC) {
            $a = DB::table(self::ACC)->where('id',$sidecar->source_row_id)->first();
            $changed = DB::table('finance_payroll_posting_inbox')->where('id',$a->payroll_posting_id)
                ->where('company_code',$gp->company_code)->whereNull('accrual_journal_id')
                ->update(['status'=>'ACCRUED','accrued_at'=>now(),
                    'accrued_by_user_id'=>$gp->posted_by_user_id,'balance_due'=>$a->net,'updated_at'=>now()]);
            if ($changed !== 1) throw new LogicException('CAS Payroll inbox accrual gagal; rollback PT.');
        } elseif ($table === self::PAY) {
            $payment = DB::table(self::PAY)->where('id',$sidecar->source_row_id)->first();
            app(I13PayrollAccrualService::class)->hf03RefreshPaid((string)$payment->payroll_posting_id);
        }
    }

    public function afterReverse(object $gp, string $originalJournalId, string $reversalJournalId): void
    {
        $this->assertTransaction();
        $row = DB::table(self::SIDECAR)->where('company_code',$gp->company_code)
            ->where('general_posting_id',$gp->id)->where('posting_version',1)
            ->where('journal_entry_id',$originalJournalId)->where('status','POSTED')
            ->whereIn('module',['I13','I14'])->whereNull('reversal_journal_id')->lockForUpdate()->first();
        $rev = DB::table('finance_pt_journal_entries')->where('id',$reversalJournalId)
            ->where('company_code',$gp->company_code)->first(['status','reversal_of_journal_id']);
        if (!$row || !$rev || $rev->status!=='POSTED'
            || (string)$rev->reversal_of_journal_id!==$originalJournalId)
            throw new LogicException('Reversal HF03 tidak cocok dengan PT journal original.');
        $changed = DB::table(self::SIDECAR)->where('id',$row->id)->where('status','POSTED')
            ->whereNull('reversal_journal_id')
            ->update(['status'=>'REVERSED','reversal_journal_id'=>$reversalJournalId,
                'reversed_at'=>now(),'updated_at'=>now()]);
        if ($changed!==1) throw new LogicException('CAS sidecar reversal I13/I14 gagal.');
        $table = (string)$row->source_table;
        if (!in_array($table,[self::ACC,self::PAY,self::PUR],true)) throw new LogicException('Domain reversal tidak dikenal.');
        $changed = DB::table($table)->where('id',$row->source_row_id)
            ->where('general_posting_id',$gp->id)->where('company_code',$gp->company_code)
            ->where('status','POSTED')->whereNull('posted_journal_id')->whereNull('reversal_journal_id')
            ->update(['status'=>'REVERSED','updated_at'=>now()]);
        if ($changed!==1) throw new LogicException('CAS reversal source I13/I14 gagal.');
        if ($table===self::ACC || $table===self::PAY) {
            $source=DB::table($table)->where('id',$row->source_row_id)->first();
            app(I13PayrollAccrualService::class)->hf03RefreshPaid((string)$source->payroll_posting_id);
        }
    }
}
