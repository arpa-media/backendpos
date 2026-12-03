<?php

namespace App\Services\ErpPdFixV1;

use App\Services\ErpV11\I14FundExpensePostingService as Posting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * I27: proof-backed adjustment legs; never writes a GL entry.
 * KURANG = additional advance out, LEBIH = unused advance returned.
 * Every call is repeated by I14 before final General Posting.
 */
final class I27VarianceEvidenceService
{
    public const STAGES = ['SHORTFALL_ADVANCE', 'SURPLUS_REFUND'];

    private function ready(): void
    {
        foreach (['pur_v2_shortfalls', 'pur_v2_surplus_returns', 'pur_v2_surplus_return_proofs',
            'pur_v2_surplus_reference_claims', 'pur_v2_request_events', 'pur_v2_approval_tasks',
            'finance_treasury_accounts', 'finance_treasury_transactions'] as $table) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException("I27 requires {$table}; migration PRv2 belum lengkap.");
        }
    }

    private function checkedFile(string $requestId, string $prefix, string $path, string $sha,
        string $mime, ?int $bytes = null): void
    {
        $prefix = 'purchasing-v2/'.$prefix.'/'.$requestId.'/';
        if (!str_starts_with($path, $prefix) || str_contains($path, '..')
            || !preg_match('/^[a-f0-9]{64}$/D', $sha)
            || !in_array($mime, ['application/pdf','image/jpeg','image/png','image/webp'], true)) {
            throw new InvalidArgumentException('I27: path/hash/MIME bukti privat tidak sah.');
        }
        $file = Storage::disk('local')->path($path);
        if (!is_file($file) || is_link($file) || !Storage::disk('local')->exists($path)) {
            throw new InvalidArgumentException('I27: bukti bank tidak ditemukan di disk lokal.');
        }
        $actual = filesize($file);
        if ($actual === false || $actual < 1 || $actual > 10485760
            || ($bytes !== null && $actual !== $bytes)
            || !hash_equals($sha, (string)hash_file('sha256', $file))) {
            throw new InvalidArgumentException('I27: ukuran atau SHA-256 bukti bank berubah.');
        }
    }

    private function event(string $id, string $eventId, string $code): void
    {
        if (!$eventId || !DB::table('pur_v2_request_events')->where('id', $eventId)
            ->where('request_id', $id)->where('action_code', $code)->exists()) {
            throw new InvalidArgumentException("I27: event {$code} tidak dapat diaudit.");
        }
    }

    private function account(string $company, string $treasuryId): void
    {
        if (!DB::table('finance_treasury_accounts as t')
            ->join('finance_chart_of_accounts as coa', 'coa.id', '=', 't.finance_coa_id')
            ->where('t.id', $treasuryId)->where('t.company_code', $company)
            ->where('t.account_type', 'BANK')->where('t.is_active', true)
            ->where('coa.is_active', true)->where('coa.is_postable', true)
            ->where('coa.account_type', 'ASSET')->exists()) {
            throw new InvalidArgumentException('I27: rekening Bank/CoA bukan bank aktif pada PT ini.');
        }
    }

    private function treasuryConflict(string $company, string $reference): void
    {
        if (!$reference || DB::table('finance_treasury_transactions')
            ->where('company_code', $company)->where('reference_number', $reference)
            ->whereIn('transaction_type', ['bank_in', 'bank_out', 'book_transfer'])
            ->whereNotIn('status', ['CANCELLED','REJECTED'])->exists()) {
            throw new InvalidArgumentException('I27: referensi bank kosong atau sudah dibukukan Treasury; reconcile dahulu.');
        }
    }

    public function snapshot(string $id, string $stage, object $request, array $base): array
    {
        $this->ready();
        if (!in_array($stage, self::STAGES, true) || $request->mode !== 'PENGAJUAN'
            || $request->status !== 'GR_COMPLETED') {
            throw new InvalidArgumentException('I27 hanya untuk realisasi Pengajuan Dana yang telah GR_COMPLETED.');
        }
        $real=DB::table('pur_v2_realizations')->where('request_id', $id)->first();
        $disb=DB::table('pur_v2_disbursements')->where('request_id', $id)->first();
        $gr=DB::table('pur_v2_goods_receipts')->where('request_id', $id)->first();
        $final=DB::table('pur_v2_final_reviews')->where('request_id', $id)->first();
        $settlement=DB::table('pur_v2_finance_settlements')->where('request_id', $id)->first();
        $tax=DB::table('pur_v2_tax_reviews')->where('request_id', $id)->first();
        if (!$real || !$disb || !$gr || !$final || !$settlement || !$tax
            || $disb->status !== 'RELEASED' || $gr->status !== 'COMPLETED'
            || $final->status !== 'APPROVED' || $tax->status !== 'APPROVED'
            || $settlement->status !== 'PENDING_POSTING'
            || $gr->realization_id !== $real->id || $final->realization_id !== $real->id
            || $settlement->goods_receipt_id !== $gr->id
            || $gr->snapshot_sha256 !== $final->snapshot_sha256) {
            throw new InvalidArgumentException('I27: dokumen GR, final approval, pajak, dan settlement tidak konsisten.');
        }
        foreach ([$real,$disb,$gr,$settlement] as $row) {
            if ($row->company_code !== $request->company_code) {
                throw new InvalidArgumentException('I27: PT dokumen sumber tidak konsisten.');
            }
        }
        $released=Posting::cents((string)$disb->amount, false);
        $actual=Posting::cents((string)$real->actual_total, false);
        $kind=$stage === 'SHORTFALL_ADVANCE' ? 'KURANG' : 'LEBIH';
        $difference=$stage === 'SHORTFALL_ADVANCE' ? $actual-$released : $released-$actual;
        if ($real->classification !== $kind || $difference <= 0
            || Posting::cents((string)$real->released_amount) !== $released
            || Posting::cents((string)$real->difference_amount) !== $difference
            || Posting::cents((string)$gr->actual_total) !== $actual
            || Posting::cents((string)$settlement->actual_amount) !== $actual) {
            throw new InvalidArgumentException('I27: klasifikasi/selisih dan nominal realisasi tidak cocok.');
        }
        if (Posting::cents((string)$tax->pph_amount) !== 0) {
            throw new InvalidArgumentException('I27: withholding PPH memerlukan jurnal pajak terpisah.');
        }
        $table=$stage==='SHORTFALL_ADVANCE'?'pur_v2_shortfalls':'pur_v2_surplus_returns';
        $row=DB::table($table)->where('request_id', $id)->orderByDesc('round_no')->first();
        if (!$row || (string)$row->status !== ($stage==='SHORTFALL_ADVANCE'?'CONFIRMED':'VERIFIED')
            || (string)$row->realization_id !== (string)$real->id
            || (string)$row->company_code !== (string)$request->company_code) {
            throw new InvalidArgumentException('I27: transfer tambahan/pengembalian belum diselesaikan dan diverifikasi.');
        }
        // Earlier rounds are allowed only when rejected; any second active round is a stop.
        if (DB::table($table)->where('request_id', $id)->where('status','<>','REJECTED')->count()!==1) {
            throw new InvalidArgumentException('I27: beberapa round aktif pada pengajuan yang sama; audit manual.');
        }
        $column=$stage==='SHORTFALL_ADVANCE'?'shortfall_amount':'surplus_amount';
        if (Posting::cents((string)$row->{$column})!==$difference
            || Posting::cents((string)$row->initial_released_amount)!==$released
            || Posting::cents((string)$row->realization_actual_total)!==$actual) {
            throw new InvalidArgumentException('I27: nominal selisih tidak cocok.');
        }
        $task=DB::table('pur_v2_approval_tasks')->where('id', $row->approval_task_id)
            ->where('request_id', $id)->first();
        if($stage==='SURPLUS_REFUND' && $task && (string)$task->step_code==='SURPLUS_BANK_SELECTION'){
            $event=DB::table('pur_v2_request_events')->where('id',(string)$row->propose_event_id)
                ->where('request_id',$id)->where('action_code','CLASSIFY_SURPLUS')->first();
            $selectionMeta=json_decode((string)($task->metadata??'{}'),true)?:[];
            if((string)$task->status!=='COMPLETED'
                ||(string)$task->assigned_role!=='FINANCE'
                ||(string)$task->assigned_access_level!=='REVIEWER'
                ||(int)$task->round_no!==(int)$row->round_no
                ||(string)$task->decision!=='SELECT_BANK'
                ||(string)$task->decided_by_user_id!==(string)$row->proposed_by_user_id
                ||(string)($selectionMeta['surplus_id']??'')!==(string)$row->id
                ||(string)($selectionMeta['company_code']??'')!==(string)$request->company_code
                ||!$event||(string)$event->actor_user_id!==(string)$row->proposed_by_user_id
                ||!$task->decided_at||$row->approved_by_user_id||$row->decision_event_id){
                throw new InvalidArgumentException('I27: pilihan rekening Reviewer tidak memiliki jejak audit sah.');
            }
        }else if(!$task||(string)$task->status!=='APPROVED'
            ||(string)$task->decided_by_user_id!==(string)$row->approved_by_user_id
            ||!$row->approved_by_user_id||!$row->decision_event_id){
            throw new InvalidArgumentException('I27: task persetujuan Finance selisih belum sah.');
        }
        if ($stage==='SHORTFALL_ADVANCE') {
            if (!$row->release_event_id || !$row->confirmation_event_id
                || Posting::cents((string)$row->confirmed_amount)!==$difference) {
                throw new InvalidArgumentException('I27: tambahan dana belum dikonfirmasi penerima.');
            }
            $this->event($id,(string)$row->release_event_id,'SHORTFALL_RELEASE');
            $this->event($id,(string)$row->confirmation_event_id,'REALIZATION_CONFIRM');
            $path=(string)$row->proof_storage_path;
            if (!str_starts_with($path,'purchasing-v2/shortfall/'.$id.'/transfer/'))
                throw new InvalidArgumentException('I27: lokasi bukti transfer tambahan tidak valid.');
            $this->checkedFile($id,'shortfall',$path,(string)$row->proof_sha256,
                (string)$row->proof_mime_type,(int)$row->proof_size_bytes);
            $accountId=(string)$row->funding_treasury_account_id;
            $bankReference=(string)$row->bank_transfer_reference;
            $bankDate=(string)$row->transferred_on;
            $evidence=(string)$row->release_event_id;
            $proof=(string)$row->proof_sha256;
        } else {
            if (!$row->verify_event_id || !$row->latest_proof_id
                || Posting::cents((string)$row->verified_amount)!==$difference) {
                throw new InvalidArgumentException('I27: dana kembali belum diverifikasi terhadap mutasi bank.');
            }
            $this->event($id,(string)$row->verify_event_id,'VERIFY_RETURN');
            $proofRow=DB::table('pur_v2_surplus_return_proofs')
                ->where('id',$row->latest_proof_id)->where('surplus_return_id',$row->id)
                ->where('status','VERIFIED')->first();
            if (!$proofRow || Posting::cents((string)$proofRow->claimed_amount)!==$difference
                || (string)$proofRow->company_code!==(string)$request->company_code
                || (string)$proofRow->receiving_treasury_account_id!==(string)$row->receiving_treasury_account_id
                || (string)$proofRow->transferred_on > (string)$row->received_on
                || !$proofRow->upload_event_id) {
                throw new InvalidArgumentException('I27: proof pengembalian tidak cocok dengan rekening atau nominal.');
            }
            $this->event($id,(string)$proofRow->upload_event_id,'SURPLUS_UPLOAD_PROOF');
            if (!DB::table('pur_v2_surplus_reference_claims')
                ->where('surplus_return_id',$row->id)
                ->where('company_code',$request->company_code)
                ->where('receiving_treasury_account_id',$row->receiving_treasury_account_id)
                ->where('bank_transfer_reference',$proofRow->bank_transfer_reference)->exists()) {
                throw new InvalidArgumentException('I27: klaim referensi bank dari bukti pengembalian tidak sah.');
            }
            $this->checkedFile($id,'surplus',(string)$proofRow->storage_path,
                (string)$proofRow->sha256,(string)$proofRow->mime_type,(int)$proofRow->size_bytes);
            $accountId=(string)$row->receiving_treasury_account_id;
            $bankReference=(string)$row->bank_statement_reference;
            $bankDate=(string)$row->received_on;
            $evidence=(string)$row->verify_event_id;
            $proof=(string)$proofRow->sha256;
            // A separate statement reference must not mask a duplicate bank-in by transfer reference.
            $this->treasuryConflict((string)$request->company_code,(string)$proofRow->bank_transfer_reference);
        }
        $this->account((string)$request->company_code,$accountId);
        $this->treasuryConflict((string)$request->company_code,$bankReference);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$bankDate)) {
            throw new InvalidArgumentException('I27: tanggal transaksi bank tidak sah.');
        }
        return $base+['amount'=>Posting::money($difference),'business_date'=>$bankDate,
            'source_id'=>(string)$row->id,'treasury_account_id'=>$accountId,
            'bank_reference'=>$bankReference,'proof_sha256'=>$proof,
            'proof_event_id'=>$evidence,'realization_id'=>(string)$real->id,
            'bank_proof_reference'=>$stage==='SURPLUS_REFUND'?(string)$proofRow->bank_transfer_reference:$bankReference,
            'classification'=>$kind,'released_amount'=>Posting::money($released),
            'actual_total'=>Posting::money($actual)];
    }

    public function assertReimburseProof(object $payment, string $id): void
    {
        $path=(string)$payment->proof_path;
        if ((string)$payment->proof_disk!=='local'
            || !str_starts_with($path,'purchasing-v2/reimburse/'.$id.'/payout-')) {
            throw new InvalidArgumentException('I27: bukti Reimburse bukan dokumen privat milik pengajuan ini.');
        }
        $this->checkedFile($id,'reimburse',$path,(string)$payment->proof_sha256,
            (string)$payment->proof_mime);
        $this->event($id,(string)$payment->release_event_id,'RECORD_RELEASE');
        $this->ready();
        $this->account((string)$payment->company_code,(string)$payment->treasury_account_id);
        $this->treasuryConflict((string)$payment->company_code,(string)$payment->bank_reference);
    }
}
