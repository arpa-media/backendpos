<?php

declare(strict_types=1);
namespace App\Services\Cogs\V10;

use App\Services\Finance\FinanceGeneralPostingService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/** I14 immutable preparation -> existing Unified General Posting F04 -> GL. No custom GL writer. */
final class I15HppPostingService
{
    public function __construct(
        private readonly I14HppValueReadService $read,
        private readonly I15PeriodService $period,
        private readonly I15LegacyPostingGuard $legacy,
        private readonly FinanceGeneralPostingService $general,
    ) {}
    public function assertReady(): void
    {
        $this->read->assertReady();
        foreach (['cogs_v10_i15_hpp_postings','cogs_v10_i15_posting_events','cogs_v10_i15_period_controls',
            'finance_general_postings','finance_general_posting_journals','finance_journal_entries',
            'finance_journal_entry_lines','finance_posting_templates'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('I15 prerequisite missing: '.$table);
        }
    }
    public function outlets(?string $scope): array { return $this->read->outlets($scope); }
    public function status(string $outlet,string $date): array
    {
        $this->assertReady();
        $pre=DB::table('cogs_v10_i14_posting_preparations')->where('outlet_id',$outlet)->where('business_date',$date)->first();
        if (!$pre) return ['outlet_id'=>$outlet,'business_date'=>$date,'preparation'=>null,'posting'=>null,
            'period'=>null,'can_post'=>false,'can_reverse'=>false,'blockers'=>['MISSING_I14_PREPARATION']];
        $snapshot=I15PostingPolicy::fingerprintSnapshot($pre);
        $company=(string)$pre->company_code;
        $period=$this->period->status($company,$date);
        $p=DB::table('cogs_v10_i15_hpp_postings')->where('preparation_id',$pre->id)->first();
        $block=[];
        $posting=null;
        if ($p) {
            $posting=$this->postingDetail($p);
            if (!(bool)$posting['lineage_verified']) $block[]='POSTING_GL_LINEAGE_INCONSISTENT';
        } else {
            if ((string)$pre->status!=='PREPARED') $block[]='PREPARATION_STATUS_INVALID';
            if ($period['status']!=='OPEN') $block[]='ACCOUNTING_PERIOD_LOCKED_OR_NOT_OPEN';
            $source=$this->read->preview($outlet,$date);
            if (!($source['can_prepare']??false)) $block=array_merge($block,(array)($source['blockers']??[]));
            if (!hash_equals((string)$pre->source_fingerprint,(string)$source['source_fingerprint'])) $block[]='SOURCE_FINGERPRINT_CHANGED';
            if (!hash_equals((string)$pre->idempotency_key,(string)$source['idempotency_key'])) $block[]='PREPARATION_KEY_CHANGED';
            if (I14HppValueMath::hash($snapshot['journal_preview']??[])!==I14HppValueMath::hash($source['journal_preview']??[]))
                $block[]='JOURNAL_PREVIEW_CHANGED';
            try { I15PostingPolicy::lines($snapshot); }
            catch (\Throwable $e) { $block[]=$e->getMessage(); }
            try { $this->legacy->assertNoLegacyOverlap($outlet,$date,I15PostingPolicy::sourceKey($outlet,$date,(string)$pre->id)); }
            catch (\Throwable $e) { $block[]=$e->getMessage(); }
        }
        $block=array_values(array_unique($block));sort($block,SORT_STRING);
        return ['outlet_id'=>$outlet,'business_date'=>$date,
            'preparation'=>['id'=>(string)$pre->id,'status'=>(string)$pre->status,
                'company_code'=>$company,'source_fingerprint'=>(string)$pre->source_fingerprint,
                'idempotency_key'=>(string)$pre->idempotency_key,
                'snapshot_sha256'=>(string)$pre->snapshot_sha256,
                'journal_preview'=>$snapshot['journal_preview']??null,
                'summary'=>$snapshot['summary']??null],
            'period'=>$period,'posting'=>$posting,'can_post'=>!$p && $block===[],
            'can_reverse'=>$p && (string)$p->status==='POSTED' && $block===[] && $period['status']==='OPEN',
            'blockers'=>$block,'notes'=>['Reversal menggunakan tanggal jurnal asal sesuai FinanceGeneralPostingService.']];
    }
    public function post(string $outlet,string $date,string $preId,string $fingerprint,string $key,?string $actor): array
    {
        $this->assertReady();
        return DB::transaction(function() use($outlet,$date,$preId,$fingerprint,$key,$actor):array {
            $this->legacy->lockOutlet($outlet); // serializes legacy COGS vs V10 postings.
            $pre=DB::table('cogs_v10_i14_posting_preparations')->where('id',$preId)->lockForUpdate()->first();
            if (!$pre || (string)$pre->outlet_id!==$outlet || (string)$pre->business_date!==$date)
                throw new DomainException('PREPARATION_NOT_FOUND_FOR_OUTLET_DATE');
            if (!hash_equals((string)$pre->source_fingerprint,$fingerprint) ||
                !hash_equals((string)$pre->idempotency_key,$key)) throw new DomainException('PREPARATION_IDEMPOTENCY_MISMATCH');
            $snapshot=I15PostingPolicy::fingerprintSnapshot($pre);
            $company=(string)$pre->company_code;
            $existing=DB::table('cogs_v10_i15_hpp_postings')->where('preparation_id',$preId)->lockForUpdate()->first();
            if ($existing) {
                if ((string)$existing->status==='REVERSED') throw new DomainException('REVERSED_POSTING_TERMINAL_NO_REPOST');
                $detail=$this->postingDetail($existing);
                if (!$detail['lineage_verified']) throw new DomainException('POSTING_LEDGER_LINEAGE_BROKEN');
                return $detail+['idempotent_replay'=>true];
            }
            if ((string)$pre->status!=='PREPARED') throw new DomainException('PREPARATION_NOT_ACTIVE');
            $this->period->assertOpen($company,$date);
            // Re-read live source WHILE holding the outlet and preparation locks.
            $fresh=$this->read->preview($outlet,$date);
            if (!($fresh['can_prepare']??false) || !hash_equals($fingerprint,(string)$fresh['source_fingerprint']) ||
                !hash_equals($key,(string)$fresh['idempotency_key'])) throw new DomainException('SOURCE_CHANGED_OR_PREPARATION_BLOCKED');
            if (I14HppValueMath::hash($snapshot['journal_preview']??[])!==I14HppValueMath::hash($fresh['journal_preview']??[]) ||
                I14HppValueMath::hash($snapshot['summary']??[])!==I14HppValueMath::hash($fresh['summary']??[]))
                throw new DomainException('IMMUTABLE_SNAPSHOT_MISMATCH_FRESH_SOURCE');
            if ((string)$fresh['company_code']!==$company) throw new DomainException('COMPANY_MAPPING_CHANGED');
            $journal=I15PostingPolicy::lines($snapshot);
            $sourceKey=I15PostingPolicy::sourceKey($outlet,$date,$preId);
            $this->legacy->assertNoLegacyOverlap($outlet,$date,$sourceKey);
            // Fail on any orphan source key; never adopt or mutate foreign General Posting documents.
            if (DB::table('finance_general_postings')->where('source_key',$sourceKey)->exists())
                throw new DomainException('ORPHAN_HPP_GENERAL_POSTING_SOURCE_KEY_COLLISION');
            $staged=$this->general->stageSystem([
                'source_key'=>$sourceKey,'source_code'=>'HPP_V10','source_module'=>'HPP_V10',
                'source_identity'=>$preId,'reference_no'=>'HPP-V10-'.str_replace('-','',$date).'-'.substr($preId,-6),
                'company_code'=>$company,'outlet_id'=>$outlet,'marking'=>'MARKING',
                'business_date'=>$date,'journal_date'=>$date,
                'description'=>'ERP V10 HPP '.$company.' '.$date.' · preparation '.$preId,
                'subtotal'=>$journal['total'],'payable'=>$journal['total'],
                'metadata'=>['engine'=>'ERP-V10-I15','preparation_id'=>$preId,
                    'preparation_sha256'=>(string)$pre->snapshot_sha256,
                    'source_fingerprint'=>$fingerprint,'idempotency_key'=>$key,
                    'i09_allocation_fingerprint'=>$snapshot['i09_allocation_fingerprint']??null,
                    'i13_source_fingerprint'=>$snapshot['i13_source_fingerprint']??null],
            ],$journal['lines'],$actor,true);
            $generalId=(string)($staged['general_posting_id']??'');
            $journalId=(string)($staged['journal_entry_id']??'');
            if ($generalId==='' || $journalId==='') throw new DomainException('GENERAL_POSTING_DID_NOT_CREATE_GL_JOURNAL');
            $link=DB::table('finance_general_posting_journals')->where('general_posting_id',$generalId)
                ->where('journal_entry_id',$journalId)->first();
            $entry=DB::table('finance_journal_entries')->where('id',$journalId)->first();
            if (!$link || !$entry || (string)$entry->status!=='POSTED' || (string)$entry->company_code!==$company ||
                (string)$entry->outlet_id!==$outlet || (string)$entry->business_date!==$date ||
                !hash_equals((string)$entry->source_key,'GENERAL:'.$sourceKey.':V'.(int)$link->posting_version))
                throw new DomainException('GL_LINK_OR_SCOPE_INVALID');
            if (I15PostingPolicy::toCents((string)$entry->total_debit)!==I15PostingPolicy::toCents($journal['total']) ||
                I15PostingPolicy::toCents((string)$entry->total_credit)!==I15PostingPolicy::toCents($journal['total']))
                throw new DomainException('GL_TOTAL_NOT_EQUAL_TO_HPP');
            $now=now();$postingId=(string)Str::ulid();
            DB::table('cogs_v10_i15_hpp_postings')->insert([
                'id'=>$postingId,'preparation_id'=>$preId,'outlet_id'=>$outlet,'business_date'=>$date,
                'company_code'=>$company,'status'=>'POSTED','source_fingerprint'=>$fingerprint,
                'idempotency_key'=>$key,'source_key'=>$sourceKey,'general_posting_id'=>$generalId,
                'journal_entry_id'=>$journalId,'journal_no'=>(string)$entry->journal_no,
                'hpp_total'=>$journal['total'],'posted_by_user_id'=>$actor,'posted_at'=>$now,
                'created_at'=>$now,'updated_at'=>$now,
            ]);
            $this->event($postingId,'POSTED',$actor,'Initial posting from immutable I14 snapshot',null);
            $detail=$this->postingDetail(DB::table('cogs_v10_i15_hpp_postings')->where('id',$postingId)->first());
            if (!$detail['lineage_verified']) throw new DomainException('POSTED_LINEAGE_VERIFICATION_FAILED');
            return $detail+['idempotent_replay'=>false];
        },3);
    }
    public function reverse(string $outlet,string $date,string $postingId,string $reason,?string $actor): array
    {
        if (mb_strlen(trim($reason))<12 || mb_strlen($reason)>500) throw new DomainException('REVERSAL_REASON_MIN_12_MAX_500');
        $this->assertReady();
        return DB::transaction(function() use($outlet,$date,$postingId,$reason,$actor): array {
            $this->legacy->lockOutlet($outlet);
            $p=DB::table('cogs_v10_i15_hpp_postings')->where('id',$postingId)->lockForUpdate()->first();
            if (!$p || (string)$p->outlet_id!==$outlet || (string)$p->business_date!==$date) throw new DomainException('POSTING_NOT_FOUND_FOR_SCOPE');
            $detail=$this->postingDetail($p);
            if (!$detail['lineage_verified']) throw new DomainException('POSTED_LEDGER_LINEAGE_BROKEN');
            if ((string)$p->status==='REVERSED') return $detail+['idempotent_replay'=>true];
            if ((string)$p->status!=='POSTED') throw new DomainException('POSTING_NOT_ACTIVE');
            // F04 General Posting reverses on ORIGINAL journal date; never silently backdate a locked month.
            $this->period->assertOpen((string)$p->company_code,(string)$p->business_date);
            $this->general->reopen((string)$p->general_posting_id,trim($reason),$actor);
            $link=DB::table('finance_general_posting_journals')
                ->where('general_posting_id',$p->general_posting_id)->where('journal_entry_id',$p->journal_entry_id)->first();
            if (!$link || !$link->reversal_journal_id) throw new DomainException('GENERAL_REVERSAL_LINK_MISSING');
            $now=now();
            DB::table('cogs_v10_i15_hpp_postings')->where('id',$p->id)->update([
                'status'=>'REVERSED','reversal_journal_entry_id'=>(string)$link->reversal_journal_id,
                'reversal_journal_no'=>(string)$link->reversal_journal_no,
                'reversed_by_user_id'=>$actor,'reversed_at'=>$now,'reversal_reason'=>trim($reason),'updated_at'=>$now,
            ]);
            $this->event((string)$p->id,'REVERSED',$actor,trim($reason),(string)$link->reversal_journal_id);
            $result=$this->postingDetail(DB::table('cogs_v10_i15_hpp_postings')->where('id',$p->id)->first());
            if (!$result['lineage_verified']) throw new DomainException('REVERSAL_LINEAGE_VERIFICATION_FAILED');
            return $result+['idempotent_replay'=>false];
        },3);
    }
    public function postingDetail(object $p): array
    {
        $general=DB::table('finance_general_postings')->where('id',$p->general_posting_id)->first();
        $entry=DB::table('finance_journal_entries')->where('id',$p->journal_entry_id)->first();
        $link=DB::table('finance_general_posting_journals')->where('general_posting_id',$p->general_posting_id)
            ->where('journal_entry_id',$p->journal_entry_id)->first();
        $status=(string)$p->status;
        $verified=$general && $entry && $link && (string)$general->source_key===(string)$p->source_key &&
            (string)$general->company_code===(string)$p->company_code &&
            (string)$general->outlet_id===(string)$p->outlet_id &&
            (string)$entry->company_code===(string)$p->company_code && (string)$entry->outlet_id===(string)$p->outlet_id &&
            (string)$entry->business_date===(string)$p->business_date &&
            (string)$entry->source_key==='GENERAL:'.$p->source_key.':V'.(int)$link->posting_version &&
            I15PostingPolicy::toCents((string)$entry->total_debit)===I15PostingPolicy::toCents((string)$p->hpp_total) &&
            I15PostingPolicy::toCents((string)$entry->total_credit)===I15PostingPolicy::toCents((string)$p->hpp_total);
        if ($status==='POSTED') $verified=$verified && (string)($general->status??'')==='POSTED' && (string)($entry->status??'')==='POSTED' && !$link->reversal_journal_id;
        elseif ($status==='REVERSED') {
            $reversal=$p->reversal_journal_entry_id?DB::table('finance_journal_entries')->where('id',$p->reversal_journal_entry_id)->first():null;
            $verified=$verified && (string)($entry->status??'')==='REVERSED' && (string)($general->status??'')==='DRAFT' &&
                (string)($reversal->status??'')==='POSTED' &&
                (string)($link->reversal_journal_id??'')===(string)$p->reversal_journal_entry_id &&
                (string)($reversal->reversal_of_journal_id??'')===(string)$p->journal_entry_id;
        } else $verified=false;
        return ['id'=>(string)$p->id,'status'=>$status,'company_code'=>(string)$p->company_code,
            'outlet_id'=>(string)$p->outlet_id,'business_date'=>(string)$p->business_date,
            'preparation_id'=>(string)$p->preparation_id,'source_fingerprint'=>(string)$p->source_fingerprint,
            'idempotency_key'=>(string)$p->idempotency_key,'source_key'=>(string)$p->source_key,
            'hpp_total'=>(string)$p->hpp_total,'general_posting_id'=>(string)$p->general_posting_id,
            'journal_entry_id'=>(string)$p->journal_entry_id,'journal_no'=>(string)$p->journal_no,
            'reversal_journal_entry_id'=>$p->reversal_journal_entry_id?(string)$p->reversal_journal_entry_id:null,
            'reversal_journal_no'=>$p->reversal_journal_no?(string)$p->reversal_journal_no:null,
            'reversal_reason'=>$p->reversal_reason?(string)$p->reversal_reason:null,
            'posted_at'=>$p->posted_at?(string)$p->posted_at:null,'reversed_at'=>$p->reversed_at?(string)$p->reversed_at:null,
            'lineage_verified'=>(bool)$verified];
    }
    private function event(string $id,string $action,?string $actor,string $reason,?string $reversal): void
    {
        DB::table('cogs_v10_i15_posting_events')->insert([
            'id'=>(string)Str::ulid(),'posting_id'=>$id,'action'=>$action,
            'actor_user_id'=>$actor,'reason'=>$reason,'reversal_journal_entry_id'=>$reversal,'created_at'=>now(),
        ]);
    }
}
