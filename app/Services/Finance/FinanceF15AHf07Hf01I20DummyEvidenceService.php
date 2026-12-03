<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;

/**
 * F15-A-HF07-HF01: test-only evidence for already-frozen native I20 B/C/D.
 * This does NOT call the legacy I20-F writer or forge its signoff. Every
 * journal is still inserted by F03-HF06 under its exact source-SHA/period CAS.
 */
final class FinanceF15AHf07Hf01I20DummyEvidenceService
{
    private const B = 'erp_ra_i20b_po_accrual_links';
    private const C = 'erp_ra_i20c_transfer_gp_links';
    private const D = 'erp_ra_i20d_gp_links';

    public function enabled(): bool
    {
        return config('finance_f15a_hf07_hf01.i20_dummy_enabled', false) === true
            && app(FinanceF15ALocalGpWriterService::class)->isActive();
    }

    public function inspect(object $gp, string $action): array
    {
        if (!$this->enabled()) throw new LogicException('I20 dummy hanya boleh diaktifkan pada local pos_jaya dengan flag khusus.');
        if (!in_array($action, ['post','reverse'], true)) throw new InvalidArgumentException('Aksi I20 tidak valid.');
        if (!in_array((string)$gp->company_code, ['BKJB','MDMF'], true))
            throw new LogicException('APB dan PT lain tidak boleh memakai pilot I20 dummy.');
        foreach ([self::B,self::C,self::D,'pur_v2_requests','pur_v2_purchase_orders',
            'pur_v2_disbursements','erp_ra_i20e_gp_controls','erp_ra_i20f_post_signoffs',
            'finance_general_posting_journals','finance_pt_general_posting_links',
            'finance_v11_i14_events'] as $table) {
            if (!Schema::hasTable($table)) throw new LogicException('Migrasi I20 belum tersedia: '.$table);
        }
        $meta = json_decode((string)$gp->metadata, true);
        if (!is_array($meta) || ($meta['posting_mode'] ?? '') !== 'V11_NATIVE_SNAPSHOT'
            || !empty($meta['manual_correction'])
            || (!preg_match('/^[a-f0-9]{64}$/iD',(string)($meta['f03_snapshot_sha256']??''))
                && !app(ErpBoSimplifyS02Hf01PreF03RecoveryProof::class)->valid($gp, $meta))) {
            throw new LogicException('Bukti snapshot F03 asli atau recovery F03 yang terverifikasi belum tersedia.');
        }
        $identity = (string)($meta['source_identity'] ?? '');
        $type = null; $id = null; $module = null; $stage = null; $table = null;
        if (preg_match('/^ERP_RA_I20B:PO_ACCRUAL:([0-9A-HJKMNP-TV-Z]{26})$/D',$identity,$match)) {
            [$type,$id,$module,$stage,$table] = ['B',$match[1],'BIAYA','PO_ACCRUAL',self::B];
        } elseif (preg_match('/^ERP_RA_I20C:PREPAYMENT_TRANSFER:([0-9A-HJKMNP-TV-Z]{26})$/D',$identity,$match)) {
            [$type,$id,$module,$stage,$table] = ['C',$match[1],'TRANSFER','PREPAYMENT_TRANSFER',self::C];
        } elseif (preg_match('/^ERP_RA_I20D:ADVANCE_CLEARING:([0-9A-HJKMNP-TV-Z]{26})$/D',$identity,$match)) {
            [$type,$id,$module,$stage,$table] = ['D',$match[1],'BIAYA','ADVANCE_CLEARING',self::D];
        } else {
            throw new LogicException('Pilot hanya I20B PO_ACCRUAL, I20C PREPAYMENT_TRANSFER dan I20D ADVANCE_CLEARING.');
        }
        if ((string)$gp->source_code !== 'ERP11_'.$module
            || (string)($meta['source_module'] ?? '') !== $module
            || (string)($meta['v11_i10']['source_identity'] ?? '') !== $identity
            || (string)$gp->source_key !== 'ERP11:'.$gp->company_code.':'.($gp->outlet_id ?: 'PT').':'.$module.':'.hash('sha256',$identity)) {
            throw new LogicException('Source key, module, dan identitas I20 tidak konsisten dengan GP/F03.');
        }
        $links = DB::table($table)->where('company_code',$gp->company_code)
            ->where('general_posting_id',$gp->id)->limit(2)->get();
        if ($links->count() !== 1) throw new LogicException('Relasi purchasing I20 harus tepat satu.');
        $link = $links[0];
        $requestId = (string)$link->request_id;
        $request = DB::table('pur_v2_requests')->where('id',$requestId)
            ->where('company_code',$gp->company_code)
            ->first(['id','mode','status','request_number','outlet_id']);
        if (!$request || $request->mode !== 'PENGAJUAN' || $request->status !== 'GR_COMPLETED'
            || (string)($request->outlet_id ?? '') !== (string)($gp->outlet_id ?? '')
            || (string)$request->request_number !== (string)$gp->reference_no) {
            throw new LogicException('I20 dummy harus berasal dari PR GR_COMPLETED dengan scope PT/outlet/ref yang sama.');
        }
        if ($type === 'B') {
            if ((string)$link->purchase_order_id !== $id) throw new LogicException('I20B PO ID tidak sesuai source identity.');
            $po = DB::table('pur_v2_purchase_orders')->where('id',$id)
                ->where('request_id',$requestId)->where('company_code',$gp->company_code)
                ->where('status','RELEASED')->first(['id','item_snapshot','review_snapshot']);
            if (!$po || !hash_equals((string)$link->source_snapshot_sha256,
                hash('sha256',(string)$po->item_snapshot.'|'.(string)$po->review_snapshot))) {
                throw new LogicException('Bukti PO RELEASED atau snapshot I20B berubah.');
            }
        } elseif ($type === 'C') {
            if ((string)$link->disbursement_id !== $id || (string)$link->leg_code !== $stage)
                throw new LogicException('I20C transfer ID/leg tidak cocok.');
            $dis = DB::table('pur_v2_disbursements')->where('id',$id)
                ->where('request_id',$requestId)->where('company_code',$gp->company_code)
                ->where('status','RELEASED')->first(['id','proof_sha256','bank_transfer_reference']);
            if (!$dis || !preg_match('/^[a-f0-9]{64}$/iD',(string)$dis->proof_sha256)
                || !hash_equals((string)$link->proof_sha256,(string)$dis->proof_sha256)
                || !hash_equals((string)$link->bank_reference_sha256,
                    hash('sha256',strtoupper(trim((string)$dis->bank_transfer_reference))))) {
                throw new LogicException('Bukti transfer I20C RELEASED berubah atau tidak cocok.');
            }
        } elseif ((string)$link->leg_code !== 'ADVANCE_CLEARING'
            || (string)$link->request_id !== $id
            || !preg_match('/^[a-f0-9]{64}$/iD',(string)$link->source_sha256)) {
            throw new LogicException('Bukti event I20D advance clearing tidak valid.');
        }
        $control = DB::table('erp_ra_i20e_gp_controls')->where('general_posting_id',$gp->id)->first(['control_status']);
        if ($control && $control->control_status === 'CANCELLED') throw new LogicException('Draft Purchasing I20 sudah dibatalkan.');
        if (DB::table('erp_ra_i20f_post_signoffs')->where('company_code',$gp->company_code)
            ->where('request_id',$requestId)->whereIn('status',['SIGNED','POSTED'])->exists()) {
            throw new LogicException('I20-F memiliki signoff/batch aktif; jangan gunakan writer dummy paralel.');
        }
        if (DB::table('finance_v11_i14_events')->where('request_id',$requestId)
            ->where('stage','<>','PO_COMMITMENT')->whereNotNull('general_posting_id')->exists()) {
            throw new LogicException('I14 masih memiliki jalur ekonomi saingan untuk PR ini.');
        }
        // A local test must be reproducible and dependency ordered. The linked
        // I20B/C/D journal histories remain disjoint from legacy and APB.
        $b = DB::table(self::B)->where('company_code',$gp->company_code)->where('request_id',$requestId)->value('general_posting_id');
        $c = DB::table(self::C)->where('company_code',$gp->company_code)->where('request_id',$requestId)->value('general_posting_id');
        if (!$b || !$c) throw new LogicException('Pasangan I20B dan I20C harus ada untuk PR yang sama.');
        $chain = [self::B => (string)$b, self::C => (string)$c];
        $d = DB::table(self::D)->where('company_code',$gp->company_code)
            ->where('request_id',$requestId)->where('leg_code','ADVANCE_CLEARING')->value('general_posting_id');
        if ($d) $chain[self::D] = (string)$d;
        foreach ($chain as $linkedGp) {
            if (DB::table('finance_general_posting_journals')->where('general_posting_id',$linkedGp)->exists())
                throw new LogicException('PR memiliki leg I20 dengan histori jurnal legacy.');
        }
        if ($action === 'post') {
            // A V2 repost must not resurrect a reversed upstream leg while
            // a dependent leg is still effective in the PT ledger.
            if ((int)$gp->posting_version === 1 && $type === 'B'
                && ($this->hasActivePt($gp->company_code,(string)$c)
                    || ($d && $this->hasActivePt($gp->company_code,(string)$d)))) {
                throw new LogicException('POST ulang I20B menunggu I20C/D selesai di-UNPOST.');
            }
            if ((int)$gp->posting_version === 1 && $type === 'C'
                && $d && $this->hasActivePt($gp->company_code,(string)$d)) {
                throw new LogicException('POST ulang I20C menunggu I20D selesai di-UNPOST.');
            }
            if ($type !== 'B' && !$this->hasActivePt($gp->company_code,(string)$b))
                throw new LogicException('POST I20C/D membutuhkan GP I20B POSTED PT terlebih dahulu.');
            if ($type === 'D' && !$this->hasActivePt($gp->company_code,(string)$c))
                throw new LogicException('POST I20D membutuhkan GP I20C POSTED PT terlebih dahulu.');
        } else {
            if ($type === 'B' && ($this->hasActivePt($gp->company_code,(string)$c)
                    || ($d && $this->hasActivePt($gp->company_code,(string)$d))))
                throw new LogicException('Reverse I20D/C lebih dahulu sebelum I20B.');
            if ($type === 'C' && $d && $this->hasActivePt($gp->company_code,(string)$d))
                throw new LogicException('Reverse I20D lebih dahulu sebelum I20C.');
        }
        return ['contract'=>'ERP-FIX-FINANCE-F15-A-HF07-HF01','mode'=>'LOCAL_DUMMY_SOURCE_EVIDENCE',
            'request_id'=>$requestId,'company_code'=>(string)$gp->company_code,
            'source_type'=>$type,'stage'=>$stage,'general_posting_id'=>(string)$gp->id,
            'source_link_table'=>$table,'source_link_id'=>(string)$link->id,
            'source_identity'=>$identity,'local_only'=>true,'database_writes'=>0];
    }

    public function requestId(object $gp): ?string
    {
        foreach ([self::B,self::C,self::D] as $table) {
            $id = DB::table($table)->where('general_posting_id',$gp->id)->value('request_id');
            if ($id) return (string)$id;
        }
        return null;
    }

    private function hasActivePt(string $company, string $gpId): bool
    {
        // S02-HF05: the effective stage is the CURRENT GP posting version.
        // A reversed V1 is not active; a V2 repost is active only while its
        // own PT entry remains unreversed. Older V1 cannot satisfy C/D gates.
        return DB::table('finance_pt_general_posting_links as l')
                ->join('finance_pt_journal_entries as j',function ($join):void {
                    $join->on('j.id','=','l.journal_entry_id')->on('j.company_code','=','l.company_code');
                })->join('finance_general_postings as g',function ($join):void {
                    $join->on('g.id','=','l.general_posting_id')->on('g.company_code','=','l.company_code');
                })->where('l.general_posting_id',$gpId)->where('l.company_code',$company)
                ->where('g.status','POSTED')->whereColumn('l.posting_version','g.posting_version')
                ->where('j.status','POSTED')->whereNull('j.reversal_journal_id')->exists();
    }
}
