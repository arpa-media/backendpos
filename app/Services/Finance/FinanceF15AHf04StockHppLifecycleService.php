<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Local-only, native F11 I16 GR accrual and F10 I17 HPP lifecycle.
 * All mutations run in the F03-HF06 PT writer transaction, and PT IDs
 * live exclusively in the composite FK sidecar (never legacy ID fields).
 * I15 intercompany/APB remains explicitly unsupported: two-sided posting
 * requires a separate atomic, cross-PT accounting contract.
 */
final class FinanceF15AHf04StockHppLifecycleService
{
    private const SIDECAR = 'finance_f03_hf03_pt_domain_journal_refs';
    private const I16 = 'finance_v11_i16_events';
    private const I17 = 'finance_v11_i17_events';

    public function enabled(): bool
    {
        return app(FinanceF15ALocalGpWriterService::class)->laneStatus()['stock_hpp_domain_enabled'];
    }

    public function preview(object $gp, array $domain, string $action): array
    {
        if (!$this->enabled()) throw new LogicException('HF04 I16/I17 memerlukan opt-in lokal khusus.');
        if (!in_array($action, ['post','reverse'], true)) throw new InvalidArgumentException('Action HF04 tidak valid.');
        $sources = $domain['domain_sources'] ?? [];
        if (count($sources) !== 1 || ($domain['findings'] ?? []) !== [])
            throw new LogicException('HF04 memerlukan tepat satu sumber domain tanpa temuan lineage.');
        $source = $sources[0];
        $module = (string)$source['module'];
        $table = (string)$source['source_table'];
        if (!in_array([$module,$table], [['I16',self::I16],['I17',self::I17]], true)
            || !$source['company_verified'] || $source['legacy_posted_journal_id'] !== null
            || $source['legacy_reversal_journal_id'] !== null)
            throw new LogicException('HF04 hanya menerima native I16/I17 tanpa legacy journal FK. I15/APB tidak didukung.');
        $event = DB::table($table)->where('id',$source['source_row_id'])
            ->where('general_posting_id',$gp->id)->where('company_code',$gp->company_code)->first();
        if (!$event || !$gp->outlet_id || (string)$event->outlet_id !== (string)$gp->outlet_id)
            throw new LogicException('Event I16/I17 atau scope PT/outlet tidak konsisten.');
        $meta = json_decode((string)$gp->metadata, true);
        $isI16 = $module === 'I16';
        $kind = $isI16 ? (string)$event->stage : (string)$event->source_type;
        $identity = $isI16
            ? 'ERP_F11_I16:GR_ACCRUAL:'.strtoupper((string)$event->reference_id)
            : 'ERP_F10_I17:'.$kind.':'.strtoupper((string)$event->reference_id);
        $sourceModule = $isI16 ? 'OUTLET_SHOPPING' : 'HPP';
        $sourceCode = $isI16 ? 'ERP11_OUTLET_SHOP' : 'ERP11_HPP';
        $metaHashKey = $isI16 ? 'f11_source_sha256' : 'f10_source_sha256';
        if (($meta['posting_mode'] ?? '') !== 'V11_NATIVE_SNAPSHOT'
            || ($meta['source_module'] ?? '') !== $sourceModule
            || (string)$gp->source_code !== $sourceCode
            || (string)($meta['source_identity'] ?? '') !== $identity
            || !preg_match('/^[a-f0-9]{64}$/iD',(string)($meta[$metaHashKey]??''))
            || (string)$gp->source_key !== 'ERP11:'.$gp->company_code.':'.$gp->outlet_id.':'.$sourceModule.':'.hash('sha256',$identity)
            || !in_array($kind,$isI16?['GR_ACCRUAL']:['COGS','VARIANCE','SPOIL'],true))
            throw new LogicException('Bukan GP native F10/F11; snapshot I10 lama tidak boleh diadopsi.');
        $status = $action === 'post' ? 'DRAFT' : 'POSTED';
        $version = $action === 'post' ? 0 : 1;
        if ($gp->status !== $status || (int)$gp->posting_version !== $version
            || $event->status !== $status)
            throw new LogicException('Status GP atau event I16/I17 tidak valid untuk callback.');
        $snapshot = json_decode((string)$event->source_snapshot,true);
        if (!is_array($snapshot)) throw new LogicException('Snapshot sumber domain tidak dapat diverifikasi.');
        if ($isI16) {
            $varianceEvidence = (string)($snapshot['fingerprint_data']['variance_evidence_ref'] ?? '');
            $current = app(FinanceF11StockShoppingService::class)
                ->previewAccrual((string)$event->reference_id,$varianceEvidence,true);
            $fingerprint = hash('sha256',json_encode($current['source']['fingerprint_data'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        } else {
            $current = app(FinanceF10NativeHppDraftService::class)
                ->preview($kind,(string)$event->reference_id,true);
            $fingerprint = (string)$current['source_sha256'];
        }
        if (!hash_equals((string)$event->source_fingerprint,$fingerprint)
            || !hash_equals((string)$meta[$metaHashKey],(string)$current['source_sha256']))
            throw new LogicException('Sumber bisnis/valuasi berubah sejak F03 frozen; review ulang, tidak boleh POST.');
        if ($action === 'post') $this->assertFrozen($gp,$current['lines']);
        else {
            $this->activeSidecar($gp,$source);
            $this->assertReversalDependencies($gp,$event,$module);
        }
        return ['module'=>$module,'source_table'=>$table,'source_row_id'=>(string)$event->id,
            'source_fingerprint'=>$fingerprint,'action'=>$action,
            'snapshot_and_valuation_verified'=>true,'frozen_coa_verified'=>$action==='post',
            'legacy_fk_untouched'=>true,'i15_intercompany_armed'=>false];
    }

    private function assertFrozen(object $gp,array $lines): void
    {
        $actual = DB::table('finance_f03_gp_v11_draft_lines')
            ->where('general_posting_id',$gp->id)->orderBy('line_no')
            ->get(['company_coa_id','debit','credit']);
        if ($actual->count() < 2 || $actual->count() !== count($lines))
            throw new LogicException('Frozen F03 berbeda jumlah baris dari sumber I16/I17.');
        foreach ($lines as $i=>$line) {
            if ((string)$actual[$i]->company_coa_id !== (string)$line['v11_coa_id']
                || PtJournalDraftPlanner::decimalToCents((string)$actual[$i]->debit) !== PtJournalDraftPlanner::decimalToCents((string)$line['debit'])
                || PtJournalDraftPlanner::decimalToCents((string)$actual[$i]->credit) !== PtJournalDraftPlanner::decimalToCents((string)$line['credit']))
                throw new LogicException('CoA/nominal frozen F03 berbeda dari penilaian I16/I17 saat ini.');
        }
    }

    private function activeSidecar(object $gp,array $source): object
    {
        $row = DB::table(self::SIDECAR)->where('company_code',$gp->company_code)
            ->where('general_posting_id',$gp->id)->where('posting_version',1)
            ->where('module',$source['module'])->where('source_table',$source['source_table'])
            ->where('source_row_id',$source['source_row_id'])->where('status','POSTED')
            ->whereNull('reversal_journal_id')->first();
        if (!$row) throw new LogicException('Reversal I16/I17 memerlukan typed PT sidecar aktif.');
        return $row;
    }

    private function assertReversalDependencies(object $gp,object $event,string $module): void
    {
        if ($module === 'I17') {
            if ($event->source_type === 'COGS'
                && DB::table(self::I17)->where('outlet_id',$event->outlet_id)
                    ->whereIn('source_type',['VARIANCE','SPOIL'])->whereIn('status',['DRAFT','POSTED'])
                    ->where('business_date','<=',$event->business_date)->exists())
                throw new LogicException('HPP tidak boleh di-reverse sebelum variance/spoil terkait diselesaikan.');
            return;
        }
        if (DB::table(self::I16)->where('po_id',$event->po_id)->where('id','<>',$event->id)
            ->whereIn('status',['DRAFT','POSTED'])->exists())
            throw new LogicException('GR accrual masih mempunyai event I16 turunan aktif. Reverse dependency terlebih dahulu.');
    }

    private function assertTransaction(): void
    {
        if (!$this->enabled() || DB::transactionLevel()<1)
            throw new LogicException('Callback I16/I17 hanya boleh di dalam transaksi writer PT lokal.');
    }

    public function afterPost(object $gp,string $journalId): void
    {
        $this->assertTransaction();
        $row = DB::table(self::SIDECAR)->where('company_code',$gp->company_code)
            ->where('general_posting_id',$gp->id)->where('posting_version',1)
            ->where('journal_entry_id',$journalId)->where('status','POSTED')
            ->whereIn('module',['I16','I17'])->first();
        if (!$row) throw new LogicException('PT sidecar I16/I17 belum tercatat; rollback.');
        $table = (string)$row->source_table;
        if (!in_array($table,[self::I16,self::I17],true)) throw new LogicException('Tabel callback tidak diizinkan.');
        $changed = DB::table($table)->where('id',$row->source_row_id)
            ->where('general_posting_id',$gp->id)->where('company_code',$gp->company_code)
            ->where('status','DRAFT')->whereNull('posted_journal_id')->whereNull('reversal_journal_id')
            ->update(['status'=>'POSTED','updated_at'=>now()]);
        if ($changed!==1) throw new LogicException('CAS POST I16/I17 gagal, batalkan seluruh PT journal.');
    }

    public function afterReverse(object $gp,string $originalJournalId,string $reversalJournalId): void
    {
        $this->assertTransaction();
        $row = DB::table(self::SIDECAR)->where('company_code',$gp->company_code)
            ->where('general_posting_id',$gp->id)->where('posting_version',1)
            ->where('journal_entry_id',$originalJournalId)->where('status','POSTED')
            ->whereIn('module',['I16','I17'])->whereNull('reversal_journal_id')->lockForUpdate()->first();
        $journal = DB::table('finance_pt_journal_entries')->where('company_code',$gp->company_code)
            ->where('id',$reversalJournalId)->first(['status','reversal_of_journal_id']);
        if (!$row || !$journal || $journal->status!=='POSTED'
            || (string)$journal->reversal_of_journal_id!==$originalJournalId)
            throw new LogicException('Reversal I16/I17 tidak cocok dengan PT journal original.');
        $changed = DB::table(self::SIDECAR)->where('id',$row->id)->where('status','POSTED')
            ->whereNull('reversal_journal_id')->update(['status'=>'REVERSED',
                'reversal_journal_id'=>$reversalJournalId,'reversed_at'=>now(),'updated_at'=>now()]);
        if ($changed!==1) throw new LogicException('CAS PT sidecar reversal I16/I17 gagal.');
        $table = (string)$row->source_table;
        if (!in_array($table,[self::I16,self::I17],true)) throw new LogicException('Tabel reversal tidak diizinkan.');
        $changed = DB::table($table)->where('id',$row->source_row_id)
            ->where('general_posting_id',$gp->id)->where('company_code',$gp->company_code)
            ->where('status','POSTED')->whereNull('posted_journal_id')->whereNull('reversal_journal_id')
            ->update(['status'=>'REVERSED','updated_at'=>now()]);
        if ($changed!==1) throw new LogicException('CAS reversal event I16/I17 gagal; rollback.');
    }
}
