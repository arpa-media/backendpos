<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

/**
 * V7 I07: immutable proof for the CURRENT PRv2 submission cycle.
 * Read-only, no role grants or mutations. Purchase and Reimburse stay separate.
 */
final class FundRequestV2V7I07FinanceEvidence
{
    /** @return array{ready:bool,reason:string,path:string} */
    public static function inspect(array $document, array $tasks, array $events, string $stage, string $actorId = ''): array
    {
        $fail = static fn (string $reason): array => ['ready' => false, 'reason' => $reason, 'path' => ''];
        $mode = (string) ($document['mode'] ?? '');
        $status = (string) ($document['status'] ?? '');
        $category = (string) ($document['category_code'] ?? '');
        $company = (string) ($document['company_code'] ?? '');
        $chamber = (string) ($document['source_chamber'] ?? '');
        if (!in_array($mode, ['PENGAJUAN', 'REIMBURSE'], true)
            || !in_array($category, ['PURCHASE','ASSET','SERVICE','TRANSPORT_ACCOMMODATION','RESEARCH_TRAINING'], true)
            || !in_array($company, ['BKJB','MDMF','APB'], true)
            || FundRequestV2V7I01ApprovalPolicy::expectedExecutiveLevel($chamber) === null
            || (string) ($document['approval_chamber'] ?? '') !== $chamber) {
            return $fail('Identitas atau jenis PRv2 tidak memenuhi kontrak V7.');
        }
        if ($stage !== $status || !in_array($stage, ['GA_REVIEW','FINANCE_REVIEW','FINANCE_APPROVAL'], true)) {
            return $fail('Status dokumen tidak sesuai tahap pemeriksaan.');
        }
        $gaRequired = in_array($category, ['ASSET','SERVICE'], true);
        $events = array_values($events);
        usort($events, static fn (array $a, array $b): int => (int) ($a['sequence_no'] ?? -1) <=> (int) ($b['sequence_no'] ?? -1));
        if (!$events) return $fail('Audit event PRv2 kosong.');
        $last = $events[count($events)-1];
        if ((int) ($last['sequence_no'] ?? -1) !== (int) ($document['lock_version'] ?? -2)
            || (string) ($last['to_status'] ?? '') !== $status) {
            return $fail('Versi dan audit status PRv2 tidak konsisten.');
        }
        // Duplicate audit sequences are never acceptable; older systems may start at 0 or 1.
        for ($i=1; $i<count($events); $i++) {
            if ((int) ($events[$i]['sequence_no'] ?? -1) !== (int) ($events[$i-1]['sequence_no'] ?? -1) + 1) {
                return $fail('Urutan event PRv2 tidak konsisten atau duplikat.');
            }
        }
        $submit = null;
        foreach ($events as $event) {
            if (($event['action_code'] ?? '') === 'SUBMIT' && ($event['to_status'] ?? '') === 'SUBMITTED') {
                $submit = $event;
            }
        }
        if (!$submit) return $fail('Belum ada submit pada siklus PRv2.');
        $submitSeq = (int) $submit['sequence_no'];
        $active = array_values(array_filter($events, static fn (array $e): bool => (int) ($e['sequence_no'] ?? 0) > $submitSeq));
        foreach ($active as $event) {
            if (in_array(($event['action_code'] ?? ''), ['REVISE_REQUEST', 'ADMIN_OVERRIDE_EXECUTIVE'], true)) {
                return $fail('Siklus sudah direvisi atau melalui Admin Override lama.');
            }
        }
        $execEvent = self::one($active, 'EXECUTIVE_APPROVE');
        if (!$execEvent || ($execEvent['from_status'] ?? '') !== 'SUBMITTED'
            || ($execEvent['to_status'] ?? '') !== 'EXECUTIVE_APPROVED'
            || (int) $execEvent['sequence_no'] !== $submitSeq + 1) {
            return $fail('Executive approval siklus aktif tidak tersedia/ambigu.');
        }
        $execStep = $mode === 'REIMBURSE' ? 'REIMBURSE_EXECUTIVE' : 'EXECUTIVE';
        $execId = (string) (($execEvent['metadata'] ?? [])[$mode === 'REIMBURSE' ? 'task_id' : 'approval_task_id'] ?? '');
        $execTask = self::taskById($tasks, $execId);
        if (!$execTask || ($execTask['step_code'] ?? '') !== $execStep
            || ($execTask['status'] ?? '') !== 'APPROVED' || ($execTask['decision'] ?? '') !== 'APPROVE'
            || empty($execTask['decided_at'])
            || (string) ($execTask['decided_by_user_id'] ?? '') === (string) ($document['requester_user_id'] ?? '')
            || (string) ($execTask['decided_by_user_id'] ?? '') === ''
            || (string) ($execTask['decided_by_user_id'] ?? '') !== (string) ($execEvent['actor_user_id'] ?? '')) {
            return $fail('Task Executive tidak sah atau self-approval.');
        }
        if (!self::validExecutiveAssignment($document, $execTask)) {
            return $fail('Assignment Executive task tidak sesuai chamber/PT.');
        }
        foreach ($tasks as $task) {
            if (($task['step_code'] ?? '') === $execStep && ($task['status'] ?? '') === 'PENDING') {
                return $fail('Masih terdapat task Executive pending.');
            }
        }
        $routeName = $gaRequired ? 'ROUTE_TO_GA' : 'ROUTE_TO_FINANCE';
        $route = self::one($active, $routeName);
        if (!$route || (int) $route['sequence_no'] !== (int) $execEvent['sequence_no'] + 1
            || ($route['from_status'] ?? '') !== 'EXECUTIVE_APPROVED'
            || ($route['to_status'] ?? '') !== ($gaRequired ? 'GA_REVIEW' : 'FINANCE_REVIEW')) {
            return $fail('Tidak ada handoff langsung Executive ke tahap yang benar.');
        }
        if ($stage === 'GA_REVIEW' && !$gaRequired) return $fail('Kategori ini tidak memerlukan GA.');
        if ($mode === 'PENGAJUAN') {
            $initialStep = $gaRequired ? 'GA' : 'FINANCE_REVIEW';
            $initial = self::taskById($tasks, (string) (($route['metadata'] ?? [])['approval_task_id'] ?? ''));
            $meta = (array) ($initial['metadata'] ?? []);
            if (!$initial || ($initial['step_code'] ?? '') !== $initialStep
                || ($meta['origin_executive_event_id'] ?? '') !== (string) ($execEvent['id'] ?? '')
                || ($meta['company_code'] ?? '') !== $company || ($meta['source_chamber'] ?? '') !== $chamber) {
                return $fail('Task lanjutan Pengajuan tidak terkait Executive approval.');
            }
        } else {
            $initialStep = $gaRequired ? 'REIMBURSE_GA' : 'REIMBURSE_FINANCE_REVIEW';
            $matching = array_values(array_filter($tasks, static fn (array $t): bool => ($t['step_code'] ?? '') === $initialStep));
            usort($matching, static fn (array $a,array $b): int => (int)($b['round_no'] ?? 0) <=> (int)($a['round_no'] ?? 0));
            $initial = $matching[0] ?? null;
            if (!$initial || (isset($matching[1]) && (int)($matching[1]['round_no'] ?? 0) === (int)($initial['round_no'] ?? 0))
                || !self::reimburseAssignment($initial, $company, $chamber)) {
                return $fail('Task lanjutan Reimburse tidak cocok dengan identitas chamber.');
            }
        }
        if ($stage === 'GA_REVIEW') {
            $step = $gaRequired ? ($mode === 'REIMBURSE' ? 'REIMBURSE_GA' : 'GA') : '';
            if (($last['id'] ?? '') !== ($route['id'] ?? '')
                || !self::pendingExactlyOne($tasks, $step, 'GENERAL_AFFAIR', '', $actorId, false)) {
                return $fail('Review GA tidak memiliki task yang sesuai.');
            }
            return ['ready'=>true,'reason'=>'','path'=>'EXECUTIVE_TO_GA'];
        }
        if ($gaRequired) {
            $ga = self::one($active, 'GA_SUBMIT');
            $gaStep = $mode === 'REIMBURSE' ? 'REIMBURSE_GA' : 'GA';
            $gaId = (string) (($ga['metadata'] ?? [])[$mode === 'REIMBURSE' ? 'task_id' : 'ga_task_id'] ?? '');
            $gaTask = self::taskById($tasks, $gaId);
            if (!$ga || (int) $ga['sequence_no'] <= (int) $route['sequence_no']
                || ($ga['from_status'] ?? '') !== 'GA_REVIEW' || ($ga['to_status'] ?? '') !== 'FINANCE_REVIEW'
                || !$gaTask || ($gaTask['step_code'] ?? '') !== $gaStep
                || ($gaTask['status'] ?? '') !== 'APPROVED'
                || ($gaTask['decision'] ?? '') !== ($mode === 'REIMBURSE' ? 'APPROVE' : 'SUBMIT')
                || empty($gaTask['decided_at']) || (string)($gaTask['assigned_role'] ?? '') !== 'GENERAL_AFFAIR'
                || (string)($gaTask['decided_by_user_id'] ?? '') === ''
                || (string)($gaTask['decided_by_user_id'] ?? '') !== (string)($ga['actor_user_id'] ?? ''))
                return $fail('Bukti review GA siklus aktif tidak tersedia.');
        }
        if ($stage === 'FINANCE_REVIEW') {
            $step = $mode === 'REIMBURSE' ? 'REIMBURSE_FINANCE_REVIEW' : 'FINANCE_REVIEW';
            if (!self::pendingExactlyOne($tasks, $step, 'FINANCE', 'REVIEWER', $actorId, true)) {
                return $fail('Task Finance Reviewer tidak tepat satu / tidak ditugaskan ke actor.');
            }
            $allowedLast = $gaRequired ? 'GA_SUBMIT' : 'ROUTE_TO_FINANCE';
            if ($mode === 'PENGAJUAN') {
                if (!in_array(($last['action_code'] ?? ''), [$allowedLast, 'REVIEWER_REWORK'], true)) {
                    return $fail('Finance Reviewer tidak memiliki handoff aktif.');
                }
            } elseif (!in_array(($last['action_code'] ?? ''), [$allowedLast, 'APPROVER_REJECT'], true)) {
                return $fail('Finance Reviewer Reimburse tidak memiliki handoff aktif.');
            }
            if (($last['action_code'] ?? '') === 'APPROVER_REJECT') {
                $previous = self::latest($active, 'REVIEWER_APPROVE');
                $rejected = self::one($active, 'APPROVER_REJECT');
                if (!$previous || !$rejected || ($rejected['from_status'] ?? '') !== 'FINANCE_APPROVAL'
                    || ($rejected['to_status'] ?? '') !== 'FINANCE_REVIEW'
                    || !($rejectedTask=self::taskById($tasks,(string)(($rejected['metadata'] ?? [])['task_id'] ?? '')))
                    || ($rejectedTask['step_code'] ?? '') !== 'REIMBURSE_FINANCE_APPROVAL'
                    || ($rejectedTask['status'] ?? '') !== 'REJECTED' || ($rejectedTask['decision'] ?? '') !== 'REJECT') {
                    return $fail('Pengembalian Finance Approver tidak memiliki jejak reviewer.');
                }
            }
            return ['ready'=>true,'reason'=>'','path'=>$gaRequired ? 'EXECUTIVE_GA_FINANCE' : 'EXECUTIVE_FINANCE'];
        }
        $reviewerEvent = self::latest($active, 'REVIEWER_APPROVE');
        if (!$reviewerEvent || ($reviewerEvent['from_status'] ?? '') !== 'FINANCE_REVIEW'
            || ($reviewerEvent['to_status'] ?? '') !== 'FINANCE_APPROVAL'
            || ($last['id'] ?? '') !== ($reviewerEvent['id'] ?? '')) {
            return $fail('Finance Approver tidak didahului reviewer aktif.');
        }
        $reviewStep = $mode === 'REIMBURSE' ? 'REIMBURSE_FINANCE_REVIEW' : 'FINANCE_REVIEW';
        $reviewId = (string) (($reviewerEvent['metadata'] ?? [])[$mode === 'REIMBURSE' ? 'task_id' : 'approval_task_id'] ?? '');
        $reviewTask = self::taskById($tasks, $reviewId);
        if (!$reviewTask || ($reviewTask['step_code'] ?? '') !== $reviewStep
            || ($reviewTask['status'] ?? '') !== 'APPROVED' || ($reviewTask['decision'] ?? '') !== 'APPROVE'
            || empty($reviewTask['decided_at'])
            || ($reviewTask['assigned_role'] ?? '') !== 'FINANCE'
            || ($reviewTask['assigned_access_level'] ?? '') !== 'REVIEWER'
            || (string)($reviewTask['decided_by_user_id'] ?? '') === ''
            || (string)($reviewTask['decided_by_user_id'] ?? '') !== (string)($reviewerEvent['actor_user_id'] ?? '')
            || ($gaRequired && $mode === 'PENGAJUAN'
                && (empty(($reviewTask['metadata'] ?? [])['ga_review_id'])
                    || (($reviewTask['metadata'] ?? [])['company_code'] ?? '') !== $company
                    || (($reviewTask['metadata'] ?? [])['source_chamber'] ?? '') !== $chamber))) {
            return $fail('Task Finance Reviewer belum sah.');
        }
        $approvalStep = $mode === 'REIMBURSE' ? 'REIMBURSE_FINANCE_APPROVAL' : 'FINANCE_APPROVAL';
        if (!FundRequestV2I20FinanceApproverContract::exactlyOnePending($tasks, $approvalStep, $actorId)) { // ERP-PD-FIX-V1-I20
            return $fail('Task Finance Approver tidak tepat satu / tidak ditugaskan ke actor.');
        }
        if ($mode === 'PENGAJUAN') {
            $pending = self::pending($tasks, $approvalStep);
            $meta = (array) ($pending['metadata'] ?? []);
            if (($meta['review_event_id'] ?? '') !== (string) ($reviewerEvent['id'] ?? '')
                || ($meta['review_id'] ?? '') !== (string) (($reviewerEvent['metadata'] ?? [])['review_id'] ?? '')
                || ($meta['company_code'] ?? '') !== $company || ($meta['source_chamber'] ?? '') !== $chamber) {
                return $fail('Approval task Finance tidak terhubung dengan review terakhir.');
            }
        }
        return ['ready'=>true,'reason'=>'','path'=>'EXECUTIVE_REVIEWER_APPROVER'];
    }

    private static function validExecutiveAssignment(array $doc, array $task): bool
    {
        $chamber = (string) $doc['source_chamber'];
        $company = (string) $doc['company_code'];
        $mode = (string) $doc['mode'];
        $role = (string) ($task['assigned_role'] ?? '');
        $level = (string) ($task['assigned_access_level'] ?? '');
        $meta = (array) ($task['metadata'] ?? []);
        if (($meta['policy_version'] ?? '') === FundRequestV2V7I04ExecutiveTaskContract::POLICY_VERSION) {
            return $role === 'EXECUTIVE' && FundRequestV2V7I01ApprovalPolicy::isExecutiveLevelForChamber($level,$chamber)
                && ($meta['mode'] ?? '') === $mode && ($meta['company_code'] ?? '') === $company
                && ($meta['source_chamber'] ?? '') === $chamber && ($meta['approval_chamber'] ?? '') === $chamber
                && FundRequestV2V7I01ApprovalPolicy::isExecutiveLevelForChamber((string)($meta['approval_level'] ?? ''),$chamber);
        }
        // Historical tasks are read-only compatible, but only if already approved by the current policy.
        if ($mode === 'PENGAJUAN') return $role === $chamber && $level === 'EXECUTIVE'
            && ($meta['company_code'] ?? '') === $company && ($meta['source_chamber'] ?? '') === $chamber;
        return $role === 'EXECUTIVE' && $level === '' && ($meta['mode'] ?? '') === 'REIMBURSE'
            && ($meta['company_code'] ?? '') === $company && ($meta['chamber'] ?? '') === $chamber;
    }

    private static function reimburseAssignment(array $task, string $company, string $chamber): bool
    {
        $meta = (array) ($task['metadata'] ?? []);
        return ($meta['mode'] ?? '') === 'REIMBURSE' && ($meta['company_code'] ?? '') === $company
            && ($meta['chamber'] ?? '') === $chamber
            && ($task['assigned_role'] ?? '') === (($task['step_code'] ?? '') === 'REIMBURSE_GA' ? 'GENERAL_AFFAIR' : 'FINANCE')
            && (($task['step_code'] ?? '') === 'REIMBURSE_GA' || ($task['assigned_access_level'] ?? '') === 'REVIEWER');
    }

    private static function one(array $events, string $action): ?array
    {
        $found = array_values(array_filter($events, static fn (array $e): bool => ($e['action_code'] ?? '') === $action));
        return count($found) === 1 ? $found[0] : null;
    }
    private static function latest(array $events, string $action): ?array
    {
        $found = array_values(array_filter($events, static fn (array $e): bool => ($e['action_code'] ?? '') === $action));
        return $found ? $found[count($found)-1] : null;
    }
    private static function taskById(array $tasks, string $id): ?array
    {
        if ($id === '') return null;
        foreach ($tasks as $task) if ((string) ($task['id'] ?? '') === $id) return $task;
        return null;
    }
    private static function pending(array $tasks, string $step): ?array
    {
        foreach ($tasks as $task) if (($task['step_code'] ?? '') === $step && ($task['status'] ?? '') === 'PENDING') return $task;
        return null;
    }
    private static function pendingExactlyOne(array $tasks, string $step, string $role, string $level, string $actorId, bool $strictLevel): bool
    {
        $matching = array_values(array_filter($tasks, static fn (array $t): bool => ($t['step_code'] ?? '') === $step && ($t['status'] ?? '') === 'PENDING'));
        if (count($matching) !== 1) return false;
        $task = $matching[0];
        return ($task['assigned_role'] ?? '') === $role
            && (!$strictLevel || ($task['assigned_access_level'] ?? '') === $level)
            && ($actorId === '' || empty($task['assigned_user_id']) || (string) $task['assigned_user_id'] === $actorId);
    }
}
