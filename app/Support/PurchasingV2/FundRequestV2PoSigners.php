<?php

declare(strict_types=1);

namespace App\Support\PurchasingV2;

use Illuminate\Support\Facades\DB;

/** Read historical approval snapshots for an already authorized PO. No writes. */
final class FundRequestV2PoSigners
{
    /** @return array<string,array{name:string,nisj:string}> */
    public function forOrder(object $order): array
    {
        $review = json_decode((string) ($order->review_snapshot ?? '{}'), true);
        $review = is_array($review) ? $review : [];
        $signers = [
            'requester' => $this->person([
                'name' => $review['requester_name'] ?? '',
                'nisj' => $review['requester_nisj'] ?? '',
            ]),
            'executive' => $this->person([]),
            'reviewer' => $this->person([]),
            'approver' => $this->person([]),
        ];
        if (empty($order->issue_event_id) || empty($order->request_id)) return $signers;

        $issue = DB::table('pur_v2_request_events')
            ->where('id', (string) $order->issue_event_id)
            ->where('request_id', (string) $order->request_id)
            ->where('action_code', 'APPROVER_APPROVE')
            ->first(['id', 'sequence_no', 'actor_user_id', 'actor_snapshot', 'metadata']);
        if (!$issue) return $signers;
        $meta = $this->data($issue->metadata);
        if ((string) ($meta['po_id'] ?? '') !== (string) ($order->id ?? '')) return $signers;

        $events = DB::table('pur_v2_request_events')
            ->where('request_id', (string) $order->request_id)
            ->where('sequence_no', '<=', (int) $issue->sequence_no)
            ->orderByDesc('sequence_no')
            ->limit(300)
            ->get(['action_code', 'actor_user_id', 'actor_snapshot', 'metadata']);
        foreach ($events as $event) {
            $action = (string) $event->action_code;
            if (in_array($action, ['SUBMIT', 'RESUBMIT'], true)) break;
            $role = match ($action) {
                'EXECUTIVE_APPROVE' => 'executive',
                'REVIEWER_APPROVE' => 'reviewer',
                'APPROVER_APPROVE' => 'approver',
                default => null,
            };
            if ($role === null || $signers[$role]['name'] !== '-') continue;
            if ($role === 'approver' && (string) $event->actor_user_id !== (string) ($order->approver_user_id ?? '')) continue;
            if ($role === 'reviewer') {
                $eventMeta = $this->data($event->metadata);
                if ((string) ($eventMeta['review_id'] ?? '') !== (string) ($order->finance_review_id ?? '')) continue;
            }
            $snapshot = $this->data($event->actor_snapshot);
            if ((string) ($snapshot['user_id'] ?? '') !== (string) $event->actor_user_id) continue;
            $signers[$role] = $this->person($snapshot);
        }
        return $signers;
    }

    /** @return array<string,mixed> */
    private function data(mixed $value): array
    {
        if (is_array($value)) return $value;
        $parsed = json_decode((string) $value, true);
        return is_array($parsed) ? $parsed : [];
    }

    /** @param array<string,mixed> $data @return array{name:string,nisj:string} */
    private function person(array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        $nisj = trim((string) ($data['nisj'] ?? ''));
        return ['name' => $name !== '' ? $name : '-', 'nisj' => $nisj !== '' ? $nisj : '-'];
    }
}
