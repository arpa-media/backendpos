<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpPdFixV1\I24PostingAuditService;
use App\Services\ErpPdFixV1\I26AdvanceHandoffService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * ERP-RA I11: bounded READ-ONLY runtime snapshot, not a UAT executor.
 * No HTTP impersonation, permission mutation, journal writer or auto-approval.
 * Even a clean source/document is NOT a full regression PASS.
 */
final class ErpRaV1I11PdRegressionGateCommand extends Command
{
    protected $signature = 'erp-ra:i11-pd-regression
        {--company= : BKJB, MDMF, APB}
        {--request= : ULID PRv2 spesifik}
        {--strict : Exit 2 bila blocker atau masih ada UAT manual}
        {--json : Output selalu JSON}';

    protected $description = 'I11 read-only PRv2 lifecycle/SoD/transfer/advance/GR + I24 lineage; never approve or post GL.';

    private const TABLES = [
        'pur_v2_requests', 'pur_v2_request_events', 'pur_v2_approval_tasks',
        'pur_v2_finance_reviews', 'pur_v2_purchase_orders', 'pur_v2_ap_liabilities',
        'pur_v2_disbursements', 'pur_v2_realizations', 'pur_v2_tax_reviews',
        'pur_v2_final_reviews', 'pur_v2_goods_receipts', 'pur_v2_finance_settlements',
        'finance_v11_i14_events', 'finance_general_postings',
    ];

    public function handle(I24PostingAuditService $i24, I26AdvanceHandoffService $i26): int
    {
        $result = ['contract'=>'ERP-RA-V1-I11', 'mode'=>'READ_ONLY',
            'status'=>'SAFE_STOP', 'gate'=>'NO_GO', 'database_writes'=>0,
            'runtime_http_verified'=>false, 'uat_passed'=>false];
        try {
            $company = strtoupper(trim((string) $this->option('company')));
            $id = strtoupper(trim((string) $this->option('request')));
            if (!in_array($company, ['BKJB','MDMF','APB'], true)
                || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $id)) {
                throw new InvalidArgumentException('Company BKJB/MDMF/APB dan ULID request wajib valid.');
            }
            $result = $this->snapshot($company, $id, $i24, $i26);
        } catch (Throwable $error) {
            // Do not reveal SQL, source bank numbers, proof paths, user PII or env details.
            $result['error_type'] = class_basename($error);
            $result['next_step'] = 'Periksa opsi, schema, koneksi dan urutan migrasi; jangan POST GL.';
        }
        $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE));
        if ($result['status']==='SAFE_STOP' || ($this->option('strict') && $result['gate']!=='PASS')) return 2;
        return 0;
    }

    /** @return array<string,mixed> */
    private function snapshot(string $company, string $id,
        I24PostingAuditService $i24, I26AdvanceHandoffService $i26): array
    {
        $base = ['contract'=>'ERP-RA-V1-I11', 'mode'=>'READ_ONLY',
            'company_code'=>$company, 'request_id'=>$id, 'database_writes'=>0,
            'runtime_http_verified'=>false, 'uat_passed'=>false, 'gate'=>'NO_GO'];
        $missing = array_values(array_filter(self::TABLES, static fn(string $table): bool => !Schema::hasTable($table)));
        if ($missing !== []) return $base + ['status'=>'BLOCKED_SCHEMA',
            'missing_tables'=>$missing, 'next_step'=>'Jalankan migrasi existing sesuai roadmap, tidak mengubah DB dari CLI ini.'];

        $request = DB::table('pur_v2_requests')->where('id',$id)->where('company_code',$company)
            ->where('mode','PENGAJUAN')->first([
                'id','status','mode','company_code','requester_user_id','lock_version']);
        if (!$request) return $base + ['status'=>'NO_REQUEST_IN_SCOPE',
            'next_step'=>'Cek ULID, PT, mode PENGAJUAN; jangan memakai ID request dari PT lain.'];
        $checks=[]; $blockers=[];
        $add = static function(string $code, bool $ok, string $message) use (&$checks,&$blockers): void {
            $checks[]=['code'=>$code,'status'=>$ok?'PASS':'BLOCKED','note'=>$message];
            if (!$ok) $blockers[]=$code;
        };
        $pending = static function(string $code, string $message) use (&$checks): void {
            $checks[]=['code'=>$code,'status'=>'PENDING_STAGE','note'=>$message];
        };

        // Sequential audit events are the canonical timeline; do not expose actor names.
        $events=DB::table('pur_v2_request_events')->where('request_id',$id)
            ->orderBy('sequence_no')->limit(301)
            ->get(['id','sequence_no','action_code','actor_user_id','to_status']);
        if ($events->count()>300) $add('EVENT_READ_LIMIT',false,'Lebih dari 300 event; audit per riwayat sebelum GO.');
        $expected=1; $last=0;
        foreach ($events as $event) {
            if ((int)$event->sequence_no!==$expected) break;
            $last=(int)$event->sequence_no; $expected++;
        }
        if ($events->count()>0) $add('EVENT_SEQUENCE', $last===$events->count()
            && (int)$request->lock_version===$last,
            'Sequence event 1..N harus sama dengan lock_version dokumen.');
        else $pending('EVENT_SEQUENCE','Belum ada event; dokumen masih draft/pra-submit.');

        $po=DB::table('pur_v2_purchase_orders')->where('request_id',$id)->first();
        $ap=DB::table('pur_v2_ap_liabilities')->where('request_id',$id)->first();
        $disb=DB::table('pur_v2_disbursements')->where('request_id',$id)->first();
        $reviews=DB::table('pur_v2_finance_reviews')->where('request_id',$id)
            ->orderByDesc('round_no')->limit(30)->get(['decision','reviewer_user_id','funding_treasury_account_id']);
        $real=DB::table('pur_v2_realizations')->where('request_id',$id)->first();
        $tax=DB::table('pur_v2_tax_reviews')->where('request_id',$id)->first();
        $final=DB::table('pur_v2_final_reviews')->where('request_id',$id)->first();
        $gr=DB::table('pur_v2_goods_receipts')->where('request_id',$id)->first();
        $settle=DB::table('pur_v2_finance_settlements')->where('request_id',$id)->first();
        $i14events=DB::table('finance_v11_i14_events')->where('request_id',$id)
            ->limit(20)->get(['stage','status','company_code','general_posting_id']);

        // Cross-PT and requester SoD against immutable approval results.
        foreach (['PO'=>$po,'AP'=>$ap,'DISBURSEMENT'=>$disb,'REALIZATION'=>$real,
            'TAX'=>$tax,'FINAL'=>$final,'GR'=>$gr,'SETTLEMENT'=>$settle] as $name=>$row) {
            if ($row) $add('PT_'.$name,(string)$row->company_code===$company,
                $name.' wajib pada PT yang sama dengan PRv2.');
        }
        foreach ($reviews as $review) {
            $add('REVIEWER_REQUESTER_SOD',(string)$review->reviewer_user_id!==(string)$request->requester_user_id,
                'Finance Reviewer tidak boleh merupakan requester.');
        }
        if ($po) {
            $add('PO_AP_SIDECAR',$ap!==null && (string)$ap->purchase_order_id===(string)$po->id,
                'PO harus mempunyai provisional AP, non-ledger.');
            $add('APPROVER_REQUESTER_SOD',(string)$po->approver_user_id!==(string)$request->requester_user_id,
                'Finance Approver tidak boleh merupakan requester.');
            $priorReviewers=$reviews->where('decision','APPROVE')->pluck('reviewer_user_id')
                ->map(static fn($reviewer): string => (string)$reviewer)->all();
            $add('REVIEWER_APPROVER_SOD',!in_array((string)$po->approver_user_id,$priorReviewers,true),
                'Finance Approver PO tidak boleh merupakan Reviewer dari request ini.');
            if (!$settle || (string)$settle->status==='PENDING_POSTING') {
                $add('PO_AP_GL_NOT_AUTOMATIC',!$ap || in_array((string)$ap->gl_posting_status,
                    ['NOT_POSTED','NO_AP_GL'],true),'PO/AP provisional tidak boleh auto-post GL legacy.');
            }
        } else $pending('PO_ISSUANCE','PO belum diterbitkan; tidak dianggap gagal bila status masih review.');

        if ($disb) {
            $releaseEvent=$events->first(static fn($row): bool => (string)$row->id===(string)$disb->release_event_id
                && (string)$row->action_code==='RECORD_RELEASE');
            $add('RELEASE_CHAIN', $po && (string)$po->id===(string)$disb->purchase_order_id
                && (string)$po->status==='RELEASED' && (string)$disb->status==='RELEASED'
                && $releaseEvent!==null, 'PO/disbursement RELEASED harus ditautkan ke event I09.');
            if ($po && (string)$po->status==='RELEASED' && (string)$disb->status==='RELEASED') {
                try {
                    $i26->assertProofIntegrity($disb,$id);
                    $i26->assertNoTreasuryDuplicate($disb);
                    $add('PRIVATE_PROOF_AND_BANK_COA',true,'Bukti SHA256 privat, lineage, dan mapping BANK PT lolos I26/I12.');
                } catch (Throwable $ignored) {
                    $add('PRIVATE_PROOF_AND_BANK_COA',false,
                        'File proof/sha, approval snapshot, atau Treasury BANK/CoA gate bermasalah; cek I26.');
                }
            }
        } else {
            if ($po && (string)$po->status==='RELEASED')
                $add('RELEASE_WITHOUT_DISBURSEMENT',false,'PO RELEASED tanpa disbursement.');
            else $pending('I09_TRANSFER','Belum ada disbursement RELEASED; tidak boleh preview ADVANCE.');
        }

        $advance=$i14events->firstWhere('stage','ADVANCE');
        if ($advance) {
            $add('ADVANCE_REQUIRES_RELEASE', $disb && (string)$disb->status==='RELEASED'
                && $po && (string)$po->status==='RELEASED',
                'ADVANCE I14 tidak boleh muncul sebelum I09 RELEASED.');
            $gp=$advance->general_posting_id
                ?DB::table('finance_general_postings')->where('id',$advance->general_posting_id)
                    ->first(['id','company_code','status']):null;
            $add('ADVANCE_GP_LINEAGE',$gp && (string)$gp->company_code===$company
                && in_array((string)$gp->status,['DRAFT','POSTED'],true),
                'ADVANCE harus menautkan satu GP DRAFT/POSTED pada PT yang sama.');
        } else $pending('ADVANCE_GP_DRAFT','Belum ada draft; wajib review operator I26 sebelum posting GL.');

        if ($gr || (string)$request->status==='GR_COMPLETED') {
            $add('GR_COMPLETION_CHAIN', $gr && (string)$gr->status==='COMPLETED'
                && $real && $tax && (string)$tax->status==='APPROVED'
                && $final && (string)$final->status==='APPROVED'
                && $settle && in_array((string)$settle->status,['PENDING_POSTING','POSTED'],true),
                'GR hanya lengkap setelah Realisasi, Pajak, Final Approval dan Settlement pending.');
        } else $pending('REALIZATION_FINAL_GR','Tahap realisasi/pajak/final GR belum selesai.');

        $i24Result=$i24->run($company,$id,1);
        $i24Status=(string)($i24Result['status']??'REVIEW_REQUIRED');
        $add('I24_LINEAGE', $i24Status==='NO_DRIFT_IN_SAMPLED_ROWS',
            'Audit I24 wajib bebas drift dalam request ini (bukan PASS HTTP/role).');

        $tasks=DB::table('pur_v2_approval_tasks')->where('request_id',$id)
            ->where('status','PENDING')->limit(31)
            ->get(['step_code','assigned_role','assigned_access_level']);
        if ($tasks->count()>30) $add('PENDING_TASK_LIMIT',false,'Lebih dari 30 pending tasks; audit manual.');
        return $base + [
            'status'=>$blockers?'REVIEW_REQUIRED':'RUNTIME_LINEAGE_CLEAN_UAT_REQUIRED',
            'request_status'=>(string)$request->status,
            'po_status'=>$po?->status,'disbursement_status'=>$disb?->status,
            'advance_status'=>$advance?->status,'gr_status'=>$gr?->status,
            'i24_status'=>$i24Status,
            'pending_tasks'=>$tasks->map(static fn($t): array => ['step'=>(string)$t->step_code,
                'role'=>(string)$t->assigned_role,'level'=>(string)$t->assigned_access_level])->all(),
            'checks'=>$checks,'blockers'=>array_values(array_unique($blockers)),
            'manual_uat_required'=>['REVIEWER_APPROVER_2_ROLES','REJECT_REWORK',
                'TREASURY_MISSING_MAPPING','DUPLICATE_REPLAY','CROSS_PT_DENIAL',
                'MATRIX_DENY','STALE_SPATIE_DENY','REQUESTER_SOD_DENY',
                'BEFORE_RELEASE_PROOF_DENY','ADVANCE_DRAFT_NOT_AUTO_GL','GR_FINALIZATION'],
            'next_step'=>'Lengkapi UAT negatif HTTP dan bukti dua role per PT; CLI ini tidak memberi PASS produksi.',
        ];
    }
}
