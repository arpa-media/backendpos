<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2TaxContract as Tax;
use App\Domain\PurchasingV2\FundRequestV2ShortfallContract as Money;
use App\Models\PurchasingV2\{FundRequestV2,FundRequestV2Event,FundRequestV2ApprovalTask};
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Crypt,DB,Schema,Storage}; // ERP_PD_FLOW_V2_I09_SCHEMA
use Illuminate\Support\Str;

/** Tax review. Approval issues the canonical GR/SA through the guarded I12 completion service. */
final class FundRequestV2TaxService
{
    public function __construct(
        private readonly FundRequestV2MatrixAccessService $access,
        private readonly ErpPdFlowV2I12SettlementService $settlement,
    ) {}

    public function queue(User $actor,string $role,?string $company=null):array
    {
        $this->enabled();
        if (!in_array($role,['reviewer','approver'],true)) throw new DomainException('Antrean pajak tidak dikenal.');
        $company=strtoupper(trim((string)$company));
        if ($company!=='' && !in_array($company,['BKJB','MDMF','APB'],true)) throw new DomainException('PT tidak valid.');
        $action=$role==='reviewer'?'REQUEST_TAX_DOCUMENTS':'FINAL_APPROVER_APPROVE';
        $limit=max(20,min(400,(int)config('purchasing_v2_i13.queue_scan_limit',400)));
        $query=FundRequestV2::query()->where('mode','PENGAJUAN')
            ->whereNotIn('category_code',['ASSET','SERVICE'])
            ->whereIn('status',Tax::ACTIVE_REALIZATION_STATUSES);
        if ($company!=='') $query->where('company_code',$company);
        $rows=$query->orderBy('status_changed_at')->orderBy('id')->limit($limit+1)->get();
        $items=[];
        foreach ($rows->take($limit) as $doc) {
            try {
                $this->assertTaxView($doc,$actor);
                $this->access->authorize($doc,$action,(string)$actor->getKey());
                $real=$this->realization($doc);
                $tax=$this->current($doc);
                if ($role==='approver' && (!$tax || !((string)$tax->status==='PENDING_APPROVAL'
                    ||($this->needsLegacyCompletion($doc,$tax,$actor))))) continue;
                if ($role==='reviewer' && $tax && in_array((string)$tax->status,['PENDING_APPROVAL','APPROVED'],true)) continue;
                $items[]=$this->summary($doc,$real,$tax);
            } catch (DomainException|AuthorizationException) { /* deny other PT/chamber */ }
        }
        return ['items'=>$items,'has_more'=>$rows->count()>$limit];
    }

    public function show(User $actor,string $requestId):array
    {
        $this->enabled();
        $doc=FundRequestV2::query()->whereKey($requestId)->firstOrFail();
        $this->assertTaxView($doc,$actor);
        $real=$this->realization($doc,true);
        $tax=$this->current($doc);
        $reviewer=$this->can($doc,$actor,'REQUEST_TAX_DOCUMENTS');
        $approver=$this->can($doc,$actor,'FINAL_APPROVER_APPROVE');
        $requester=(string)$doc->requester_user_id===(string)$actor->getKey()
            && $this->can($doc,$actor,'DOCUMENTS_SUPPLIED');
        $documents=$tax?DB::table('pur_v2_tax_documents')->where('tax_review_id',$tax->id)
            ->orderBy('review_round')->orderBy('document_type')->orderBy('version_no')->get():collect();
        $latest=[];
        foreach ($documents as $d) {
            if ((int)$d->review_round===(int)$tax->review_round) $latest[(string)$d->document_type]=$d;
        }
        $needed=$tax?json_decode((string)$tax->required_document_types,true):[];
        $required=[];
        foreach (is_array($needed)?$needed:[] as $type) {
            $last=$latest[$type]??null;
            $required[]=['type'=>$type,'status'=>$last?(string)$last->status:'MISSING','latest_document_id'=>$last?(string)$last->id:null];
        }
        $events=FundRequestV2Event::query()->where('request_id',$requestId)->orderBy('sequence_no')
            ->get(['action_code','to_status','actor_snapshot','reason','occurred_at']);
        return [...$this->summary($doc,$real,$tax),
            'tax'=>$tax?$this->taxSummary($tax):null,
            'required_documents'=>$required,
            'document_history'=>$documents->map(fn($d)=>[
                'id'=>(string)$d->id,'type'=>(string)$d->document_type,'round'=>(int)$d->review_round,
                'version'=>(int)$d->version_no,'status'=>(string)$d->status,
                'name'=>(string)$d->original_name,'uploaded_at'=>(string)$d->created_at,
                'reason'=>(string)($d->correction_reason??'')])->all(),
            'can_edit'=>$reviewer && (!$tax||in_array((string)$tax->status,['REJECTED'],true)),
            'can_upload'=>$requester && $tax && (string)$tax->status==='AWAITING_DOCUMENTS',
            'can_check'=>$reviewer && $tax && (string)$tax->status==='AWAITING_DOCUMENTS',
            'can_submit'=>$reviewer && $tax && (string)$tax->status==='READY_FOR_SUBMISSION',
            'can_decide'=>$approver && $tax && (string)$tax->status==='PENDING_APPROVAL'
                && (string)$tax->reviewer_user_id!==(string)$actor->getKey(),
            'can_issue_gr'=>$approver && $this->needsLegacyCompletion($doc,$tax,$actor),
            'timeline'=>$events->map(fn($e)=>[
                'action'=>(string)$e->action_code,'status'=>(string)$e->to_status,
                'actor'=>(array)($e->actor_snapshot??[]),'reason'=>(string)($e->reason??''),
                'at'=>$e->occurred_at?->toIso8601String()])->all(),
        ];
    }

    public function review(User $actor,string $id,array $input):array
    {
        $this->enabled();
        [$version,$key]=$this->common($id,$input);
        $name=trim((string)$input['vendor_name']);
        $type=strtoupper(trim((string)$input['vendor_type']));
        $reference=trim((string)($input['vendor_reference']??''));
        $address=trim((string)($input['vendor_address']??''));
        $npwp=trim((string)($input['vendor_npwp']??''));
        $nik=trim((string)($input['vendor_nik']??''));
        $note=trim((string)($input['reviewer_note']??''));
        if (strlen($name)<2||strlen($name)>255||!in_array($type,['PERSONAL','COMPANY'],true)
            ||strlen($reference)>120||strlen($address)>2000||strlen($note)>2000) {
            throw new DomainException('Data vendor atau catatan review tidak valid.');
        }
        if ($npwp!=='' && !preg_match('/^\d{15,16}$/D',preg_replace('/[.\-\s]/','',$npwp))) {
            throw new DomainException('NPWP harus 15 atau 16 digit (tanpa karakter asing).');
        }
        if ($nik!=='' && !preg_match('/^\d{16}$/D',$nik)) throw new DomainException('NIK harus 16 digit.');
        $required=Tax::documents($input['required_documents']??[]);
        $dpp=(string)$input['dpp'];$vat=(int)$input['ppn_rate_bps'];$withholding=(int)$input['pph_rate_bps'];
        // The sensitive IDs are never used as event payload or returned to the browser.
        $fingerprint=$this->fingerprint(['TAX_REVIEW',$id,(string)$actor->getKey(),$name,$type,$reference,$address,
            hash('sha256',$npwp),hash('sha256',$nik),$dpp,$vat,$withholding,$required,$note]);
        return DB::transaction(function() use($actor,$id,$version,$key,$name,$type,$reference,$address,$npwp,$nik,$note,$required,$dpp,$vat,$withholding,$fingerprint):array {
            $doc=$this->locked($actor,$id,'REQUEST_TAX_DOCUMENTS');
            if ($old=$this->replay($doc,$actor,$key,$fingerprint,'I13_TAX_REVIEW')) return $old;
            $this->assertVersion($doc,$version);
            $real=$this->realization($doc);
            // ERP_PD_FLOW_V2_I09_TAX_GATE: never approve an unresolved reviewer correction.
            if (Schema::hasTable('pur_v2_i09_reviewer_snapshots')) {
                $proposal=DB::table('pur_v2_i09_reviewer_snapshots')->where('request_id',$id)
                    ->orderByDesc('revision')->first();
                if ($proposal) {
                    if ((string)$proposal->status!=='ALIGNED'
                        || (string)$proposal->reviewed_actual_total!==(string)$real->actual_total) {
                        throw new DomainException('Snapshot I09 memerlukan koreksi requester; review pajak tidak dapat diteruskan.');
                    }
                    $selected=$required; $proposed=json_decode((string)$proposal->required_document_types,true)?:[];
                    sort($selected);sort($proposed);
                    if (Tax::money(Tax::cents($dpp))!==(string)$proposal->dpp
                        || $vat!==(int)$proposal->ppn_rate_bps
                        || $withholding!==(int)$proposal->pph_rate_bps || $selected!==$proposed) {
                        throw new DomainException('Angka pajak/dokumen I13 berbeda dari snapshot I09. Sinkronkan form reviewer.');
                    }
                }
            }
            $amounts=Tax::numbers($dpp,$vat,$withholding,(string)$real->actual_total);
            $tax=$this->current($doc,true);
            if ($tax && (string)$tax->status!=='REJECTED') {
                throw new DomainException('Review pajak sudah dibuat; tunggu dokumen atau keputusan approver.');
            }
            $round=$tax?(int)$tax->review_round+1:1;
            if ($round>65535) throw new DomainException('Batas revisi pajak tercapai.');
            $taxId=$tax?(string)$tax->id:(string)Str::ulid();
            $event=$this->event($doc,$actor,'I13_TAX_REVIEW',$key,$fingerprint,$note,
                ['tax_review_id'=>$taxId,'round'=>$round,'required_documents'=>$required,'amounts'=>$amounts]);
            $attrs=[
                'request_id'=>$id,'realization_id'=>(string)$real->id,'company_code'=>(string)$doc->company_code,
                'review_round'=>$round,'status'=>$required?'AWAITING_DOCUMENTS':'READY_FOR_SUBMISSION',
                'vendor_name'=>$name,'vendor_type'=>$type,'vendor_reference'=>$reference?:null,
                'vendor_address'=>$address?:null,
                'vendor_npwp_ciphertext'=>$npwp!==''?Crypt::encryptString(preg_replace('/[.\-\s]/','',$npwp)):null,
                'vendor_nik_ciphertext'=>$nik!==''?Crypt::encryptString($nik):null,
                ...$amounts,'required_document_types'=>json_encode($required,JSON_THROW_ON_ERROR),
                'reviewer_note'=>$note?:null,'reviewer_user_id'=>(string)$actor->getKey(),
                'current_approval_task_id'=>null,'review_event_id'=>(string)$event->getKey(),
                'submit_event_id'=>null,'approver_user_id'=>null,'approver_note'=>null,'decided_at'=>null,
                'updated_at'=>now(),
            ];
            if ($tax) DB::table('pur_v2_tax_reviews')->where('id',$taxId)->update($attrs);
            else DB::table('pur_v2_tax_reviews')->insert(['id'=>$taxId,'created_at'=>now(),...$attrs]);
            return $this->result($doc,$event);
        },3);
    }

    public function upload(User $actor,string $id,array $input,UploadedFile $file):array
    {
        $this->enabled();
        [$version,$key]=$this->common($id,$input);
        $type=strtoupper(trim((string)($input['document_type']??'')));
        if (!in_array($type,Tax::DOCUMENT_TYPES,true)) throw new DomainException('Jenis dokumen tidak valid.');
        $meta=$this->meta($file);
        $fingerprint=$this->fingerprint(['I13_TAX_DOC_UPLOAD',$id,(string)$actor->getKey(),$type,$meta['sha']]);
        $path=null;
        try {
            return DB::transaction(function() use($actor,$id,$version,$key,$type,$meta,$fingerprint,$file,&$path):array {
                $doc=$this->locked($actor,$id,'DOCUMENTS_SUPPLIED');
                if ((string)$doc->requester_user_id!==(string)$actor->getKey()) {
                    throw new AuthorizationException('Dokumen pajak hanya dapat diunggah oleh pemohon.');
                }
                if ($old=$this->replay($doc,$actor,$key,$fingerprint,'I13_TAX_DOC_UPLOAD')) return $old;
                $this->assertVersion($doc,$version);$this->realization($doc);
                $tax=$this->current($doc,true);
                if (!$tax||(string)$tax->status!=='AWAITING_DOCUMENTS') {
                    throw new DomainException('Finance belum meminta dokumen atau tahap unggah sudah ditutup.');
                }
                $required=json_decode((string)$tax->required_document_types,true)?:[];
                if (!in_array($type,$required,true)) throw new DomainException('Jenis dokumen tidak diminta Finance.');
                $oldDoc=$this->lastDocument($tax,$type,true);
                if ($oldDoc && (string)$oldDoc->status!=='CORRECTION_REQUIRED') {
                    throw new DomainException('Dokumen sudah diunggah; tunggu pemeriksaan reviewer.');
                }
                $versionNo=$oldDoc?(int)$oldDoc->version_no+1:1;
                if ($versionNo>65535) throw new DomainException('Batas revisi dokumen tercapai.');
                $path=Storage::disk('local')->putFileAs('purchasing-v2/tax/'.$id.'/'.$tax->review_round,
                    $file,(string)Str::ulid().'.'.$meta['ext']);
                if (!$path) throw new DomainException('Berkas gagal disimpan privat.');
                $event=$this->event($doc,$actor,'I13_TAX_DOC_UPLOAD',$key,$fingerprint,'',
                    ['tax_review_id'=>(string)$tax->id,'document_type'=>$type,'sha256'=>$meta['sha']]);
                DB::table('pur_v2_tax_documents')->insert([
                    'id'=>(string)Str::ulid(),'tax_review_id'=>(string)$tax->id,
                    'review_round'=>(int)$tax->review_round,'document_type'=>$type,
                    'version_no'=>$versionNo,'status'=>'PENDING_REVIEW','storage_disk'=>'local',
                    'storage_path'=>$path,'original_name'=>$meta['name'],'mime_type'=>$meta['mime'],
                    'size_bytes'=>$meta['size'],'sha256'=>$meta['sha'],
                    'uploaded_by_user_id'=>(string)$actor->getKey(),
                    'upload_event_id'=>(string)$event->getKey(),'created_at'=>now(),'updated_at'=>now(),
                ]);
                return $this->result($doc,$event);
            },1);
        } catch (\Throwable $e) {
            if ($path) Storage::disk('local')->delete($path);
            throw $e;
        }
    }

    public function checkDocument(User $actor,string $id,string $docId,array $input):array
    {
        $this->enabled();[$version,$key]=$this->common($id,$input);
        $decision=strtoupper(trim((string)$input['decision']));
        if (!in_array($decision,['ACCEPT','CORRECT'],true)) throw new DomainException('Keputusan dokumen tidak valid.');
        $reason=trim((string)($input['reason']??''));
        if (($decision==='CORRECT'&&strlen($reason)<5)||strlen($reason)>2000) {
            throw new DomainException('Alasan koreksi dokumen wajib minimal 5 karakter.');
        }
        $action=$decision==='ACCEPT'?'I13_TAX_DOC_ACCEPT':'I13_TAX_DOC_CORRECT';
        $fp=$this->fingerprint([$action,$id,$docId,(string)$actor->getKey(),$reason]);
        return DB::transaction(function() use($actor,$id,$docId,$version,$key,$decision,$reason,$action,$fp):array {
            $doc=$this->locked($actor,$id,'REQUEST_TAX_DOCUMENTS');
            if ($old=$this->replay($doc,$actor,$key,$fp,$action)) return $old;
            $this->assertVersion($doc,$version);$this->realization($doc);
            $tax=$this->current($doc,true);
            if (!$tax||(string)$tax->status!=='AWAITING_DOCUMENTS') throw new DomainException('Tidak ada dokumen pajak yang menunggu pemeriksaan.');
            $attachment=DB::table('pur_v2_tax_documents')->where('tax_review_id',$tax->id)
                ->where('id',$docId)->where('review_round',$tax->review_round)->lockForUpdate()->first();
            if (!$attachment||(string)$attachment->status!=='PENDING_REVIEW') {
                throw new DomainException('Bukti tidak ada atau sudah dinilai.');
            }
            $last=$this->lastDocument($tax,(string)$attachment->document_type,true);
            if ((string)($last->id??'')!==$docId) throw new DomainException('Hanya versi dokumen terbaru yang dapat dinilai.');
            $event=$this->event($doc,$actor,$action,$key,$fp,$reason,['document_id'=>$docId,'type'=>$attachment->document_type]);
            DB::table('pur_v2_tax_documents')->where('id',$docId)->update([
                'status'=>$decision==='ACCEPT'?'ACCEPTED':'CORRECTION_REQUIRED',
                'correction_reason'=>$decision==='CORRECT'?$reason:null,
                'checked_by_user_id'=>(string)$actor->getKey(),'checked_at'=>now(),'updated_at'=>now(),
            ]);
            if ($decision==='ACCEPT' && $this->allAccepted($tax)) {
                DB::table('pur_v2_tax_reviews')->where('id',$tax->id)->update(['status'=>'READY_FOR_SUBMISSION','updated_at'=>now()]);
            }
            return $this->result($doc,$event);
        },3);
    }

    public function submit(User $actor,string $id,array $input):array
    {
        $this->enabled();[$version,$key]=$this->common($id,$input);
        $fp=$this->fingerprint(['I13_TAX_SUBMIT',$id,(string)$actor->getKey()]);
        return DB::transaction(function() use($actor,$id,$version,$key,$fp):array {
            $doc=$this->locked($actor,$id,'FINAL_REVIEWER_APPROVE');
            if ($old=$this->replay($doc,$actor,$key,$fp,'I13_TAX_SUBMIT')) return $old;
            $this->assertVersion($doc,$version);$this->realization($doc);
            $tax=$this->current($doc,true);
            if (!$tax||(string)$tax->status!=='READY_FOR_SUBMISSION'||!$this->allAccepted($tax)) {
                throw new DomainException('Dokumen belum lengkap/diverifikasi untuk dikirim ke Finance Approver.');
            }
            if ((string)$tax->reviewer_user_id!==(string)$actor->getKey()) {
                throw new AuthorizationException('Reviewer aktif harus mengirim hasil review miliknya.');
            }
            $real=$this->realization($doc);
            if(!in_array((string)$doc->status,['REALIZATION_SUBMITTED','FINAL_REVIEW'],true)
                ||((string)$real->classification!=='SESUAI'&&(string)$doc->status!=='FINAL_REVIEW')) {
                throw new DomainException('Selesaikan konfirmasi dana LEBIH/KURANG sebelum mengirim kajian pajak final.');
            }
            $event=$this->event($doc,$actor,'I13_TAX_SUBMIT',$key,$fp,'',[
                'tax_review_id'=>(string)$tax->id,'round'=>(int)$tax->review_round,
                'gross'=>(string)$tax->invoice_total,'ppn'=>(string)$tax->ppn_amount,'pph'=>(string)$tax->pph_amount,
            ]);
            $task=new FundRequestV2ApprovalTask();
            $task->forceFill(['request_id'=>$id,'step_code'=>'TAX_REVIEW_APPROVAL','round_no'=>(int)$tax->review_round,
                'status'=>'PENDING','assigned_role'=>'FINANCE','assigned_access_level'=>'APPROVER',
                'metadata'=>['tax_review_id'=>(string)$tax->id,'company_code'=>(string)$doc->company_code,
                    'source_chamber'=>(string)$doc->source_chamber,'gross'=>(string)$tax->invoice_total]])->save();
            DB::table('pur_v2_tax_reviews')->where('id',$tax->id)->update([
                'status'=>'PENDING_APPROVAL','current_approval_task_id'=>(string)$task->getKey(),
                'submit_event_id'=>(string)$event->getKey(),'updated_at'=>now(),
            ]);
            return $this->result($doc,$event);
        },3);
    }

    public function decide(User $actor,string $id,array $input):array
    {
        $this->enabled();[$version,$key]=$this->common($id,$input);
        $decision=strtoupper(trim((string)$input['decision']));
        $reason=trim((string)($input['reason']??''));
        if (!in_array($decision,['APPROVE','REJECT'],true)
            ||($decision==='REJECT'&&strlen($reason)<5)||strlen($reason)>2000) {
            throw new DomainException('Keputusan atau alasan penolakan tidak valid.');
        }
        $action=$decision==='APPROVE'?'I13_TAX_APPROVE':'I13_TAX_REJECT';
        $fp=$this->fingerprint([$action,$id,(string)$actor->getKey(),$reason]);
        return DB::transaction(function() use($actor,$id,$version,$key,$decision,$reason,$action,$fp):array {
            $doc=$this->locked($actor,$id,'FINAL_APPROVER_APPROVE');
            if ($old=$this->replay($doc,$actor,$key,$fp,$action)) return $old;
            $this->assertVersion($doc,$version);$real=$this->realization($doc);
            $tax=$this->current($doc,true);
            if (!$tax||(string)$tax->status!=='PENDING_APPROVAL'||!$this->allAccepted($tax)
                ||(string)$tax->company_code!==(string)$doc->company_code
                ||(string)$tax->realization_id!==(string)$real->id) {
                throw new DomainException('Review pajak belum siap disetujui.');
            }
            $amounts=Tax::numbers((string)$tax->dpp,(int)$tax->ppn_rate_bps,(int)$tax->pph_rate_bps,(string)$real->actual_total);
            if ($amounts['invoice_total']!==(string)$tax->invoice_total || $amounts['ppn_amount']!==(string)$tax->ppn_amount
                || $amounts['pph_amount']!==(string)$tax->pph_amount) {
                throw new DomainException('Snapshot PPN/PPh tidak cocok dengan realisasi; hentikan approval.');
            }
            if ((string)$tax->reviewer_user_id===(string)$actor->getKey()) {
                throw new AuthorizationException('Reviewer tidak dapat menjadi Approver pada transaksi sendiri.');
            }
            $task=FundRequestV2ApprovalTask::query()->whereKey((string)$tax->current_approval_task_id)
                ->lockForUpdate()->first();
            if (!$task || (string)$task->request_id!==$id || (string)$task->step_code!=='TAX_REVIEW_APPROVAL'
                ||(int)$task->round_no!==(int)$tax->review_round||(string)$task->status!=='PENDING'
                ||(string)$task->assigned_role!=='FINANCE'||(string)$task->assigned_access_level!=='APPROVER'
                ||($task->assigned_user_id!==null&&(string)$task->assigned_user_id!==(string)$actor->getKey())) {
                throw new DomainException('Task approval pajak tidak valid atau sudah diputuskan.');
            }
            $event=$this->event($doc,$actor,$action,$key,$fp,$reason,[
                'tax_review_id'=>(string)$tax->id,'round'=>(int)$tax->review_round,
                'decision'=>$decision,'dpp'=>(string)$tax->dpp,'ppn'=>(string)$tax->ppn_amount,
                'pph'=>(string)$tax->pph_amount,'net'=>(string)$tax->net_after_withholding,
            ]);
            $task->forceFill(['status'=>$decision==='APPROVE'?'APPROVED':'REJECTED',
                'decision'=>$decision,'decision_reason'=>$reason?:null,
                'decided_by_user_id'=>(string)$actor->getKey(),'actor_snapshot'=>$this->actor($actor),
                'decided_at'=>now()])->save();
            DB::table('pur_v2_tax_reviews')->where('id',$tax->id)->update([
                'status'=>$decision==='APPROVE'?'APPROVED':'REJECTED',
                'approver_user_id'=>(string)$actor->getKey(),'approver_note'=>$reason?:null,
                'decided_at'=>now(),'updated_at'=>now(),
            ]);
            DB::table('pur_v2_tax_approval_decisions')->insert([
                'id'=>(string)Str::ulid(),'tax_review_id'=>(string)$tax->id,
                'review_round'=>(int)$tax->review_round,'approval_task_id'=>(string)$task->getKey(),
                'decision'=>$decision,'reason'=>$reason?:null,'approver_user_id'=>(string)$actor->getKey(),
                'decision_event_id'=>(string)$event->getKey(),'decided_at'=>now(),
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            if($decision==='APPROVE'){
                // Same database transaction: failure to issue GR rolls back tax approval too.
                $approvedTax=$this->current($doc,true);
                $this->settlement->issueFromTaxApproval($actor,$doc,$approvedTax,$event);
            }
            return $this->result($doc,$event);
        },3);
    }

    /** Recovery for an approval recorded before HF01. No additional approval decision. */
    public function issuePreviouslyApproved(User $actor,string $id,array $input):array
    {
        $this->enabled();[$version]=$this->common($id,$input);
        return DB::transaction(function()use($actor,$id,$version):array {
            $doc=$this->locked($actor,$id,'FINAL_APPROVER_APPROVE');
            $tax=$this->current($doc,true);
            if(!$tax||(string)$tax->status!=='APPROVED'
                ||(string)$tax->approver_user_id!==(string)$actor->getKey()) {
                throw new AuthorizationException('Hanya Finance Approver yang menyetujui kajian dapat menuntaskan GR lama.');
            }
            $decision=DB::table('pur_v2_tax_approval_decisions')->where('tax_review_id',$tax->id)
                ->where('review_round',$tax->review_round)->first();
            $approvalEvent=$decision?FundRequestV2Event::query()->whereKey((string)$decision->decision_event_id)->first():null;
            if(!$approvalEvent)throw new DomainException('Bukti approval pajak lama belum ditemukan.');
            $existing=DB::table('pur_v2_i12_completions')->where('request_id',$id)->first();
            if($existing && (string)$doc->status==='GR_COMPLETED'){
                $grEvent=FundRequestV2Event::query()->whereKey((string)$existing->completion_event_id)->first();
                if($grEvent&&(string)$grEvent->action_code==='I12_ACCEPTANCE_COMPLETE'
                    &&(string)$grEvent->idempotency_key==='P08HF01-GR:'.(string)$approvalEvent->getKey()){
                    return $this->result($doc,$grEvent,true);
                }
                throw new DomainException('GR sudah terbit melalui alur lain.');
            }
            $this->assertVersion($doc,$version);$this->realization($doc);
            $this->settlement->issueFromTaxApproval($actor,$doc,$tax,$approvalEvent);
            $grEvent=FundRequestV2Event::query()->where('request_id',$id)
                ->where('idempotency_key','P08HF01-GR:'.(string)$approvalEvent->getKey())->firstOrFail();
            return $this->result($doc,$grEvent);
        },3);
    }

    public function privateDocument(User $actor,string $id,string $documentId):object
    {
        $this->enabled();
        $doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->assertTaxView($doc,$actor);
        $tax=$this->current($doc);
        if (!$tax) throw new DomainException('Review pajak belum tersedia.');
        $document=DB::table('pur_v2_tax_documents')->where('tax_review_id',$tax->id)->where('id',$documentId)->first();
        if (!$document||!Storage::disk('local')->exists((string)$document->storage_path)) {
            throw new DomainException('Lampiran pajak tidak tersedia.');
        }
        return $document;
    }

    private function current(FundRequestV2 $doc,bool $locked=false):?object
    {
        $query=DB::table('pur_v2_tax_reviews')->where('request_id',$doc->getKey());
        return $locked?$query->lockForUpdate()->first():$query->first();
    }
    private function lastDocument(object $tax,string $type,bool $locked=false):?object
    {
        $q=DB::table('pur_v2_tax_documents')->where('tax_review_id',$tax->id)
            ->where('review_round',$tax->review_round)->where('document_type',$type)
            ->orderByDesc('version_no');
        return $locked?$q->lockForUpdate()->first():$q->first();
    }
    private function allAccepted(object $tax):bool
    {
        $types=json_decode((string)$tax->required_document_types,true)?:[];
        foreach ($types as $type) {
            $doc=$this->lastDocument($tax,(string)$type);
            if (!$doc||(string)$doc->status!=='ACCEPTED') return false;
        }
        return true;
    }
    private function realization(FundRequestV2 $doc,bool $readCompleted=false):object
    {
        if(!$readCompleted||!in_array((string)$doc->status,['GR_COMPLETED','SETTLED'],true)){
            Tax::assertStage((string)$doc->status,(string)$doc->mode,(string)$doc->category_code);
        }
        $real=DB::table('pur_v2_realizations')->where('request_id',$doc->getKey())->first();
        $dis=DB::table('pur_v2_disbursements')->where('request_id',$doc->getKey())->first();
        if (!$real||!$dis||(string)$dis->status!=='RELEASED'||(string)$real->company_code!==(string)$doc->company_code
            ||(string)$dis->company_code!==(string)$doc->company_code
            ||!Money::equal((string)$dis->amount,(string)$real->released_amount)) {
            throw new DomainException('Realisasi dan pencairan dana tidak konsisten.');
        }
        if ((string)$real->classification==='KURANG' && (string)$doc->status==='FINAL_REVIEW') {
            if (!DB::table('pur_v2_shortfalls')->where('request_id',$doc->getKey())->where('status','CONFIRMED')->exists()) {
                throw new DomainException('Transfer tambahan belum dikonfirmasi.');
            }
        }
        if ((string)$real->classification==='LEBIH' && (string)$doc->status==='FINAL_REVIEW') {
            if (!DB::table('pur_v2_surplus_returns')->where('request_id',$doc->getKey())->where('status','VERIFIED')->exists()) {
                throw new DomainException('Pengembalian dana belum diverifikasi Finance.');
            }
        }
        return $real;
    }
    private function needsLegacyCompletion(FundRequestV2 $doc,?object $tax,User $actor):bool
    {
        $real=DB::table('pur_v2_realizations')->where('request_id',$doc->getKey())->first(['classification']);
        return $tax&&(string)$tax->status==='APPROVED'
            &&(string)$tax->approver_user_id===(string)$actor->getKey()
            &&$real&&((string)$real->classification==='SESUAI'
                ?in_array((string)$doc->status,['REALIZATION_SUBMITTED','FINAL_REVIEW'],true)
                :(string)$doc->status==='FINAL_REVIEW')
            &&!DB::table('pur_v2_i12_completions')->where('request_id',$doc->getKey())->exists();
    }
    private function locked(User $actor,string $id,string $action):FundRequestV2
    {
        $doc=FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        $this->assertTaxView($doc,$actor);
        $this->access->authorize($doc,$action,(string)$actor->getKey());
        return $doc;
    }
    private function assertTaxView(FundRequestV2 $doc,User $actor):void
    {
        $this->access->assertCanView($doc,$actor);
        $owner=(string)$doc->requester_user_id===(string)$actor->getKey()
            && $this->can($doc,$actor,'DOCUMENTS_SUPPLIED');
        if (!$owner&&!$this->can($doc,$actor,'REQUEST_TAX_DOCUMENTS')
            &&!$this->can($doc,$actor,'FINAL_APPROVER_APPROVE')) {
            throw new AuthorizationException('Dokumen pajak hanya dapat dilihat requester dan Finance berwenang.');
        }
    }
    private function can(FundRequestV2 $doc,User $actor,string $action):bool
    {
        try{$this->access->authorize($doc,$action,(string)$actor->getKey());return true;}
        catch(AuthorizationException|DomainException){return false;}
    }
    private function common(string $id,array $input):array
    {
        $version=(int)($input['expected_version']??-1);$key=(string)($input['idempotency_key']??'');
        FundRequestV2FinanceReviewerService::assertRequestInput($id,$version,$key);
        return [$version,$key];
    }
    private function assertVersion(FundRequestV2 $doc,int $expected):void
    {
        if ((int)$doc->lock_version!==$expected) throw new DomainException('Versi berubah. Muat ulang sebelum melanjutkan.');
    }
    private function fingerprint(array $values):string
    {
        return hash('sha256',json_encode($values,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }
    private function replay(FundRequestV2 $doc,User $actor,string $key,string $fp,string $action):?array
    {
        $event=FundRequestV2Event::query()->where('request_id',$doc->getKey())->where('idempotency_key',$key)->first();
        if (!$event) return null;
        if ((string)$event->action_code!==$action||(string)$event->actor_user_id!==(string)$actor->getKey()
            ||!hash_equals((string)$event->operation_fingerprint,$fp)) {
            throw new DomainException('Idempotency key dipakai ulang untuk aksi/payload berbeda.');
        }
        return $this->result($doc,$event,true);
    }
    private function event(FundRequestV2 $doc,User $actor,string $action,string $key,string $fp,string $reason,array $metadata):FundRequestV2Event
    {
        $sequence=(int)$doc->lock_version+1;
        $event=new FundRequestV2Event();
        $event->forceFill([
            'request_id'=>(string)$doc->getKey(),'sequence_no'=>$sequence,
            'action_code'=>$action,'from_status'=>(string)$doc->status,'to_status'=>(string)$doc->status,
            'actor_user_id'=>(string)$actor->getKey(),'actor_snapshot'=>$this->actor($actor),
            'reason'=>$reason?:null,'idempotency_key'=>$key,'operation_fingerprint'=>$fp,
            'metadata'=>$metadata,'occurred_at'=>now(),
        ])->save();
        $doc->forceFill(['lock_version'=>$sequence])->save(); // Preserve the parent realisation state.
        return $event;
    }
    private function actor(User $actor):array
    {
        return ['user_id'=>(string)$actor->getKey(),'name'=>(string)($actor->name??''),
            'nisj'=>(string)($actor->nisj??'')];
    }
    private function result(FundRequestV2 $doc,FundRequestV2Event $event,bool $replayed=false):array
    {
        return ['replayed'=>$replayed,'event_id'=>(string)$event->getKey(),
            'status'=>(string)$doc->status,'lock_version'=>(int)$doc->lock_version];
    }
    private function summary(FundRequestV2 $doc,object $real,?object $tax):array
    {
        return ['id'=>(string)$doc->getKey(),'request_number'=>(string)$doc->request_number,
            'requester'=>['name'=>(string)$doc->requester_name_snapshot,'nisj'=>(string)$doc->requester_nisj_snapshot],
            'company_code'=>(string)$doc->company_code,'source_chamber'=>(string)$doc->source_chamber,
            'category_code'=>(string)$doc->category_code,'status'=>(string)$doc->status,
            'lock_version'=>(int)$doc->lock_version,
            'realization'=>['classification'=>(string)$real->classification,'actual_total'=>(string)$real->actual_total,
                'released_amount'=>(string)$real->released_amount],
            'tax_status'=>$tax?(string)$tax->status:null,
        ];
    }
    private function taxSummary(object $tax):array
    {
        return ['id'=>(string)$tax->id,'status'=>(string)$tax->status,'round'=>(int)$tax->review_round,
            'vendor_name'=>(string)$tax->vendor_name,'vendor_type'=>(string)$tax->vendor_type,
            'vendor_reference'=>(string)($tax->vendor_reference??''),'vendor_address'=>(string)($tax->vendor_address??''),
            'has_npwp'=>!empty($tax->vendor_npwp_ciphertext),'has_nik'=>!empty($tax->vendor_nik_ciphertext),
            'dpp'=>(string)$tax->dpp,'ppn_rate_bps'=>(int)$tax->ppn_rate_bps,
            'ppn_amount'=>(string)$tax->ppn_amount,'pph_rate_bps'=>(int)$tax->pph_rate_bps,
            'pph_amount'=>(string)$tax->pph_amount,'invoice_total'=>(string)$tax->invoice_total,
            'net_after_withholding'=>(string)$tax->net_after_withholding,
            'reviewer_note'=>(string)($tax->reviewer_note??''),'approver_note'=>(string)($tax->approver_note??''),
            'ready_for_i14'=>(string)$tax->status==='APPROVED',
            'reviewer_user_id'=>(string)$tax->reviewer_user_id];
    }
    private function meta(UploadedFile $file):array
    {
        if (!$file->isValid()||!$file->getRealPath()||$file->getSize()<1
            ||$file->getSize()>(int)config('purchasing_v2_i13.max_document_bytes',10485760)) {
            throw new DomainException('Dokumen harus valid dan maksimal 10 MB.');
        }
        $mime=(string)$file->getMimeType();
        $ext=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??null;
        if (!$ext) throw new DomainException('Dokumen hanya PDF, JPG, PNG atau WebP.');
        $sha=hash_file('sha256',(string)$file->getRealPath());
        if (!$sha) throw new DomainException('Checksum dokumen tidak valid.');
        $name=basename(str_replace('\\','/',(string)$file->getClientOriginalName()));
        $stem=preg_replace('/[^\pL\pN ._-]+/u','_',pathinfo($name,PATHINFO_FILENAME))?:'dokumen';
        $stem=function_exists('mb_substr')?mb_substr($stem,0,170):substr($stem,0,170);
        return ['mime'=>$mime,'ext'=>$ext,'sha'=>$sha,'name'=>$stem.'.'.$ext,'size'=>(int)$file->getSize()];
    }
    private function enabled():void
    {
        if (config('purchasing_v2_i13.tax_enabled')!==true) {
            throw new AuthorizationException('Review Pajak belum diaktifkan.');
        }
    }
}
