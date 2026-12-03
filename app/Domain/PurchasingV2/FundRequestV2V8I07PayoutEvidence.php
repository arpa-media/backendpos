<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

/**
 * ERP V8 I07: pure, read-only evidence contract for disbursement readiness.
 * Inputs are projections taken under the locked PRv2 root row on writes.
 * No DB access, no permission grants, no state changes in this class.
 */
final class FundRequestV2V8I07PayoutEvidence
{
    /** @return array{ready:bool,code:string,reason:string,mode:string} */
    public static function inspect(array $document, array $tasks, array $events, array $context = []): array
    {
        $mode = strtoupper((string) ($document['mode'] ?? ''));
        $fail = static fn (string $code, string $reason): array => [
            'ready' => false, 'code' => $code, 'reason' => $reason, 'mode' => $mode,
        ];
        if (!in_array($mode, ['PENGAJUAN', 'REIMBURSE'], true)) {
            return $fail('MODE_INVALID', 'Mode dokumen tidak dikenal.');
        }
        $expected = $mode === 'PENGAJUAN' ? 'PO_ISSUED' : 'APPROVED_FOR_PAYMENT';
        if ((string) ($document['status'] ?? '') !== $expected) {
            return $fail('STAGE_INVALID', 'Dokumen belum dalam tahap siap pencairan.');
        }
        $company = (string) ($document['company_code'] ?? '');
        $requestId = (string) ($document['id'] ?? '');
        $chamber = (string) ($document['source_chamber'] ?? '');
        if ($requestId === '' || !in_array($company, ['BKJB', 'MDMF', 'APB'], true) || $chamber === ''
            || (string) ($document['approval_chamber'] ?? '') !== $chamber) {
            return $fail('SCOPE_INVALID', 'PT/chamber dokumen tidak lengkap atau tidak konsisten.');
        }
        usort($events, static fn (array $a, array $b): int =>
            (int) ($a['sequence_no'] ?? -1) <=> (int) ($b['sequence_no'] ?? -1));
        if (!$events) return $fail('EVENT_MISSING', 'Audit transisi tidak tersedia.');
        $last = $events[count($events) - 1];
        if ((int) ($last['sequence_no'] ?? -1) !== (int) ($document['lock_version'] ?? -2)
            || (string) ($last['to_status'] ?? '') !== $expected
            || (string) ($last['action_code'] ?? '') !== 'APPROVER_APPROVE'
            || (string) ($last['from_status'] ?? '') !== 'FINANCE_APPROVAL') {
            return $fail('APPROVER_EVENT_MISMATCH', 'Event terakhir tidak membuktikan approval Finance yang aktif.');
        }
        for ($i = 1; $i < count($events); $i++) {
            if ((int) ($events[$i]['sequence_no'] ?? -1) !== (int) ($events[$i - 1]['sequence_no'] ?? -1) + 1) {
                return $fail('EVENT_SEQUENCE_GAP', 'Nomor urut audit event terputus atau duplikat.');
            }
        }
        $lastSubmit = null;
        foreach ($events as $event) {
            if (($event['action_code'] ?? '') === 'SUBMIT' && ($event['to_status'] ?? '') === 'SUBMITTED'
                && (int) ($event['sequence_no'] ?? 0) < (int) $last['sequence_no']) {
                $lastSubmit = $event;
            }
        }
        if (!$lastSubmit) return $fail('SUBMIT_MISSING', 'Submit dalam siklus aktif tidak terbukti.');
        $active = array_values(array_filter($events, static fn (array $event): bool =>
            (int) ($event['sequence_no'] ?? 0) > (int) ($lastSubmit['sequence_no'] ?? 0)));
        foreach ($active as $event) {
            if (in_array((string) ($event['action_code'] ?? ''), ['REVISE_REQUEST', 'ADMIN_OVERRIDE_EXECUTIVE'], true)) {
                return $fail('CYCLE_AMBIGUOUS', 'Siklus persetujuan telah berubah atau melewati override lama.');
            }
        }
        $executive = self::latest($active, 'EXECUTIVE_APPROVE', (int) $last['sequence_no']);
        if (!$executive || ($executive['from_status'] ?? '') !== 'SUBMITTED'
            || ($executive['to_status'] ?? '') !== 'EXECUTIVE_APPROVED'
            || (int) ($executive['sequence_no'] ?? 0) !== (int) ($lastSubmit['sequence_no'] ?? 0) + 1) {
            return $fail('EXECUTIVE_CHAIN_INVALID', 'Approval Executive siklus aktif tidak valid.');
        }
        $execStep = $mode === 'PENGAJUAN' ? 'EXECUTIVE' : 'REIMBURSE_EXECUTIVE';
        $execId = (string) (($executive['metadata'] ?? [])[$mode === 'PENGAJUAN' ? 'approval_task_id' : 'task_id'] ?? '');
        $execTask = self::byId($tasks, $execId);
        if (!self::approvedTask($execTask, $execStep, (string) ($executive['actor_user_id'] ?? ''))
            || (string) ($executive['actor_user_id'] ?? '') === (string) ($document['requester_user_id'] ?? '')) {
            return $fail('EXECUTIVE_TASK_INVALID', 'Keputusan/task Executive tidak cocok atau self-approval.');
        }
        $ga = in_array((string) ($document['category_code'] ?? ''), ['ASSET', 'SERVICE'], true);
        $routeName = $ga ? 'ROUTE_TO_GA' : 'ROUTE_TO_FINANCE';
        $route = self::latest($active, $routeName, (int) $last['sequence_no']);
        if (!$route || (int) ($route['sequence_no'] ?? 0) !== (int) ($executive['sequence_no'] ?? 0) + 1
            || ($route['from_status'] ?? '') !== 'EXECUTIVE_APPROVED'
            || ($route['to_status'] ?? '') !== ($ga ? 'GA_REVIEW' : 'FINANCE_REVIEW')) {
            return $fail('ROUTE_INVALID', 'Handoff Executive ke GA/Finance tidak sesuai kategori.');
        }
        $afterRoute = (int) ($route['sequence_no'] ?? 0);
        if ($ga) {
            $gaEvent = self::latest($active, 'GA_SUBMIT', (int) $last['sequence_no']);
            $gaStep = $mode === 'PENGAJUAN' ? 'GA' : 'REIMBURSE_GA';
            $gaTaskId = (string) (($gaEvent['metadata'] ?? [])[$mode === 'PENGAJUAN' ? 'ga_task_id' : 'task_id'] ?? '');
            $gaTask = self::byId($tasks, $gaTaskId);
            if (!$gaEvent || (int) ($gaEvent['sequence_no'] ?? 0) <= $afterRoute
                || ($gaEvent['from_status'] ?? '') !== 'GA_REVIEW'
                || ($gaEvent['to_status'] ?? '') !== 'FINANCE_REVIEW'
                || !self::approvedTask($gaTask, $gaStep, (string) ($gaEvent['actor_user_id'] ?? ''),
                    $mode === 'PENGAJUAN' ? 'SUBMIT' : 'APPROVE')) {
                return $fail('GA_HANDOFF_INVALID', 'Review GA Aset/Service tidak membuktikan penyerahan ke Finance.');
            }
            $afterRoute = (int) $gaEvent['sequence_no'];
        }
        $reviewEvent = self::latest($active, 'REVIEWER_APPROVE', (int) $last['sequence_no']);
        $reviewStep = $mode === 'PENGAJUAN' ? 'FINANCE_REVIEW' : 'REIMBURSE_FINANCE_REVIEW';
        $reviewTask = self::byId($tasks, (string) (($reviewEvent['metadata'] ?? [])[
            $mode === 'PENGAJUAN' ? 'approval_task_id' : 'task_id'] ?? ''));
        if (!$reviewEvent || (int) ($reviewEvent['sequence_no'] ?? 0) <= $afterRoute
            || ($reviewEvent['from_status'] ?? '') !== 'FINANCE_REVIEW'
            || ($reviewEvent['to_status'] ?? '') !== 'FINANCE_APPROVAL'
            || !self::approvedTask($reviewTask, $reviewStep, (string) ($reviewEvent['actor_user_id'] ?? ''))
            || ($reviewTask['assigned_role'] ?? '') !== 'FINANCE'
            || ($reviewTask['assigned_access_level'] ?? '') !== 'REVIEWER') {
            return $fail('REVIEWER_CHAIN_INVALID', 'Keputusan Finance Reviewer tidak terhubung ke tahap Approver.');
        }
        $approverStep = $mode === 'PENGAJUAN' ? 'FINANCE_APPROVAL' : 'REIMBURSE_FINANCE_APPROVAL';
        $approverTask = self::byId($tasks, (string) (($last['metadata'] ?? [])[
            $mode === 'PENGAJUAN' ? 'approval_task_id' : 'task_id'] ?? ''));
        // ERP_RA_V1_I18C_HF04_HF02_APPROVER_CONTRACT: I20 authorizes EXECUTIVE/APPROVER; FINANCE/APPROVER is legacy evidence.
        if (!self::approvedTask($approverTask, $approverStep, (string) ($last['actor_user_id'] ?? ''))
            || !FundRequestV2I20FinanceApproverContract::pendingTask(
                (string) ($approverTask['assigned_role'] ?? ''),
                (string) ($approverTask['assigned_access_level'] ?? ''))) {
            return $fail('APPROVER_TASK_INVALID', 'Task Finance Approver tidak cocok dengan keputusan approval.');
        }
        if ((string) ($last['actor_user_id'] ?? '') === (string) ($reviewEvent['actor_user_id'] ?? '')) {
            return $fail('REVIEWER_APPROVER_SOD', 'Finance Reviewer dan Approver harus dilakukan oleh dua user berbeda.');
        }
        foreach ($tasks as $task) {
            if (($task['status'] ?? '') === 'PENDING' && in_array((string) ($task['step_code'] ?? ''), [
                $execStep, $ga ? ($mode === 'PENGAJUAN' ? 'GA' : 'REIMBURSE_GA') : '',
                $reviewStep, $approverStep,
            ], true)) {
                return $fail('PENDING_TASK_REMAINS', 'Masih ada task approval dari tahap sebelumnya yang pending.');
            }
        }
        if ($mode === 'PENGAJUAN') {
            $po = (array) ($context['purchase_order'] ?? []);
            $review = (array) ($context['finance_review'] ?? []);
            if (!$po || !$review
                || (string) ($po['request_id'] ?? '') !== $requestId
                || (string) ($po['company_code'] ?? '') !== $company
                || (string) ($po['status'] ?? '') !== 'ISSUED'
                || (string) ($po['id'] ?? '') !== (string) (($last['metadata'] ?? [])['po_id'] ?? '')
                || (string) ($po['issue_event_id'] ?? '') !== (string) ($last['id'] ?? '')
                || (string) ($po['approval_task_id'] ?? '') !== (string) ($approverTask['id'] ?? '')
                || (string) ($po['finance_review_id'] ?? '') !== (string) ($review['id'] ?? '')
                || (string) ($review['request_id'] ?? '') !== $requestId
                || (string) ($review['decision'] ?? '') !== 'APPROVE'
                || (string) ($review['approval_task_id'] ?? '') !== (string) ($reviewTask['id'] ?? '')
                || (string) ($review['decision_event_id'] ?? '') !== (string) ($reviewEvent['id'] ?? '')
                || (string) ($review['reviewer_user_id'] ?? '') !== (string) ($reviewEvent['actor_user_id'] ?? '')) {
                return $fail('PO_REVIEW_MISMATCH', 'PO, Approver, dan hasil review Finance tidak cocok.');
            }
        } else {
            $r = (array) ($context['reimbursement'] ?? []);
            $snapshot = $r['finance_review_snapshot'] ?? null;
            if (is_string($snapshot)) $snapshot = json_decode($snapshot, true);
            if (!$r || !is_array($snapshot) || empty($r['approved_at'])
                || (string) ($r['request_id'] ?? '') !== $requestId
                || (string) ($r['finance_reviewer_user_id'] ?? '') !== (string) ($reviewEvent['actor_user_id'] ?? '')
                || (string) ($r['finance_approver_user_id'] ?? '') !== (string) ($last['actor_user_id'] ?? '')
                || (string) ($snapshot['reviewer_id'] ?? '') !== (string) ($reviewEvent['actor_user_id'] ?? '')
                || (string) ($snapshot['total'] ?? '') !== (string) ($r['total_paid'] ?? '')
                || (string) ($snapshot['treasury_account_id'] ?? '') !== (string) ($r['finance_treasury_account_id'] ?? '')) {
                return $fail('REIMBURSE_FINANCE_MISMATCH', 'Data pembayaran Reimburse tidak cocok dengan persetujuan Finance.');
            }
        }
        return ['ready' => true, 'code' => 'READY', 'reason' => '', 'mode' => $mode];
    }

    private static function latest(array $events, string $action, int $before): ?array
    {
        $found = null;
        foreach ($events as $event) {
            if (($event['action_code'] ?? '') === $action && (int) ($event['sequence_no'] ?? 0) < $before) {
                $found = $event;
            }
        }
        return $found;
    }

    private static function byId(array $tasks, string $id): ?array
    {
        if ($id === '') return null;
        foreach ($tasks as $task) {
            if ((string) ($task['id'] ?? '') === $id) return $task;
        }
        return null;
    }

    private static function approvedTask(?array $task, string $step, string $actorId, string $decision = 'APPROVE'): bool
    {
        return $task !== null && $actorId !== '' && ($task['step_code'] ?? '') === $step
            && ($task['status'] ?? '') === 'APPROVED' && ($task['decision'] ?? '') === $decision
            && !empty($task['decided_at'])
            && (string) ($task['decided_by_user_id'] ?? '') === $actorId
            && (($task['assigned_user_id'] ?? null) === null
                || (string) $task['assigned_user_id'] === $actorId);
    }
}
