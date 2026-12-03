<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2V8I07PayoutEvidence;
use App\Models\PurchasingV2\FundRequestV2;
use DomainException;
use Illuminate\Support\Facades\DB;

/** ERP V8 I07: DB adapter for the pure payout-evidence contract. */
final class ErpV8I07PayoutEvidenceService
{
    /** @return array{ready:bool,code:string,reason:string,mode:string} */
    public function inspect(FundRequestV2 $doc, bool $locked = false): array
    {
        // In write flows the root row was already locked before calling this.
        $taskQuery = $doc->approvalTasks()->orderBy('round_no')->orderBy('id');
        $eventQuery = $doc->events()->orderBy('sequence_no');
        if ($locked) {
            $taskQuery->lockForUpdate();
            $eventQuery->lockForUpdate();
        }
        $tasks = $taskQuery->get()->map(static fn ($task): array => $task->toArray())->all();
        $events = $eventQuery->get()->map(static fn ($event): array => $event->toArray())->all();
        $context = [];
        if ((string) $doc->mode === 'PENGAJUAN') {
            $poQuery = DB::table('pur_v2_purchase_orders')->where('request_id', $doc->getKey());
            if ($locked) $poQuery->lockForUpdate();
            $po = $poQuery->first();
            $context['purchase_order'] = $po ? (array) $po : null;
            if ($po) {
                $reviewQuery = DB::table('pur_v2_finance_reviews')
                    ->where('request_id', $doc->getKey())->where('id', (string) $po->finance_review_id);
                if ($locked) $reviewQuery->lockForUpdate();
                $review = $reviewQuery->first();
                $context['finance_review'] = $review ? (array) $review : null;
            }
        } elseif ((string) $doc->mode === 'REIMBURSE') {
            $reimQuery = DB::table('pur_v2_reimbursements')->where('request_id', $doc->getKey());
            if ($locked) $reimQuery->lockForUpdate();
            $reim = $reimQuery->first();
            $context['reimbursement'] = $reim ? (array) $reim : null;
        }
        return FundRequestV2V8I07PayoutEvidence::inspect($doc->toArray(), $tasks, $events, $context);
    }

    /** @return array{ready:bool,code:string,reason:string,mode:string} */
    public function assertReady(FundRequestV2 $doc, bool $locked = false): array
    {
        $result = $this->inspect($doc, $locked);
        if (!$result['ready']) {
            throw new DomainException('I07 handoff tidak sah ['.$result['code'].']: '.$result['reason']);
        }
        return $result;
    }
}
