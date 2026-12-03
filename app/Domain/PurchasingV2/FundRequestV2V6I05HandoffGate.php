<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

/**
 * ERP V6 I05: immutable, read-only proof that the ACTIVE PRv2 approval cycle
 * has arrived at Finance Reviewer. Does not grant any user permission.
 *
 * Data must be read server-side from pur_v2_requests / approval_tasks / events.
 * Old approvals before REVISE_REQUEST or Admin Override are never sufficient.
 */
final class FundRequestV2V6I05HandoffGate
{
    /** @return array{ready:bool,path:string,reason:string} */
    public static function inspect(array $request, array $tasks, array $events, string $actorId = ''): array
    {
        $deny = static fn (string $reason): array => ['ready' => false, 'path' => '', 'reason' => $reason];
        $mode = strtoupper((string) ($request['mode'] ?? ''));
        $status = strtoupper((string) ($request['status'] ?? ''));
        $category = strtoupper((string) ($request['category_code'] ?? ''));
        $company = strtoupper((string) ($request['company_code'] ?? ''));
        $chamber = strtoupper((string) ($request['source_chamber'] ?? ''));
        $gaRequired = in_array($category, ['ASSET', 'SERVICE'], true);
        if ($mode !== 'PENGAJUAN' || $status !== 'FINANCE_REVIEW') {
            return $deny('Hanya PRv2 berstatus FINANCE_REVIEW dapat masuk antrean Finance Reviewer.');
        }
        if (!in_array($category, ['PURCHASE', 'ASSET', 'SERVICE', 'TRANSPORT_ACCOMMODATION', 'RESEARCH_TRAINING'], true)) {
            return $deny('Kategori PRv2 tidak dikenal.');
        }
        if ($company === '' || $chamber === '') return $deny('Identitas PT atau chamber PRv2 tidak lengkap.');
        $pending = array_values(array_filter($tasks, static fn (array $t): bool =>
            ($t['step_code'] ?? '') === 'FINANCE_REVIEW' && ($t['status'] ?? '') === 'PENDING'));
        if (count($pending) !== 1) return $deny('Task Finance Review pending tidak tepat satu.');
        $finance = $pending[0];
        if (($finance['assigned_role'] ?? '') !== 'FINANCE' || ($finance['assigned_access_level'] ?? '') !== 'REVIEWER'
            || (($finance['assigned_user_id'] ?? null) !== null && $actorId !== ''
                && (string) $finance['assigned_user_id'] !== $actorId)) {
            return $deny('Task Finance Review bukan untuk reviewer yang terotorisasi.');
        }
        $financeMeta = (array) ($finance['metadata'] ?? []);
        if (($financeMeta['company_code'] ?? '') !== $company || ($financeMeta['source_chamber'] ?? '') !== $chamber) {
            return $deny('Metadata PT/chamber task Finance Review tidak sesuai.');
        }
        if (count(array_filter($tasks, static fn (array $t): bool =>
            ($t['step_code'] ?? '') === 'EXECUTIVE' && ($t['status'] ?? '') === 'PENDING')) > 0) {
            return $deny('Masih ada task Executive yang pending.');
        }
        $executiveTasks = array_values(array_filter($tasks, static fn (array $t): bool => ($t['step_code'] ?? '') === 'EXECUTIVE'));
        usort($executiveTasks, static fn (array $a, array $b): int => (int) ($b['round_no'] ?? 0) <=> (int) ($a['round_no'] ?? 0));
        $executive = $executiveTasks[0] ?? null;
        if (!$executive || ($executive['status'] ?? '') !== 'APPROVED' || ($executive['decision'] ?? '') !== 'APPROVE'
            || empty($executive['decided_at'])) {
            return $deny('Approval Executive pada siklus aktif belum sah.');
        }
        usort($events, static fn (array $a, array $b): int => (int) ($a['sequence_no'] ?? 0) <=> (int) ($b['sequence_no'] ?? 0));
        $last = $events[count($events) - 1] ?? null;
        if (!$last || (int) ($last['sequence_no'] ?? -1) !== (int) ($request['lock_version'] ?? -2)
            || ($last['to_status'] ?? '') !== 'FINANCE_REVIEW') {
            return $deny('Audit transisi ke Finance Review tidak cocok dengan versi aktif.');
        }
        $resetAt = 0;
        foreach ($events as $event) {
            if (in_array($event['action_code'] ?? '', ['REVISE_REQUEST', 'ADMIN_OVERRIDE_EXECUTIVE'], true)) {
                $resetAt = max($resetAt, (int) $event['sequence_no']);
            }
        }
        $approvals = array_values(array_filter($events, static fn (array $event): bool =>
            ($event['action_code'] ?? '') === 'EXECUTIVE_APPROVE'
            && (string) (($event['metadata'] ?? [])['approval_task_id'] ?? '') === (string) ($executive['id'] ?? '')
            && ($event['to_status'] ?? '') === 'EXECUTIVE_APPROVED'));
        $approval = $approvals[count($approvals) - 1] ?? null;
        $approvalSequence = (int) ($approval['sequence_no'] ?? 0);
        if (!$approval || $approvalSequence <= $resetAt || $approvalSequence >= (int) $last['sequence_no']) {
            return $deny('Event persetujuan Executive pada siklus aktif tidak tersedia.');
        }
        $route = null;
        foreach ($events as $event) {
            if (($event['action_code'] ?? '') === ($gaRequired ? 'ROUTE_TO_GA' : 'ROUTE_TO_FINANCE')
                && (int) ($event['sequence_no'] ?? 0) > $approvalSequence
                && ($event['from_status'] ?? '') === 'EXECUTIVE_APPROVED'
                && ($event['to_status'] ?? '') === ($gaRequired ? 'GA_REVIEW' : 'FINANCE_REVIEW')) {
                $route = $event;
            }
        }
        if (!$route || (int) $route['sequence_no'] !== $approvalSequence + 1) {
            return $deny('Tidak ada routing langsung dari approval Executive ke tahap berikutnya.');
        }
        $initialTask = self::byId($tasks, (string) (($route['metadata'] ?? [])['approval_task_id'] ?? ''));
        if (!$initialTask || ($initialTask['step_code'] ?? '') !== ($gaRequired ? 'GA' : 'FINANCE_REVIEW')) {
            return $deny('Routing Executive tidak merujuk task downstream yang cocok.');
        }
        $initialMeta = (array) ($initialTask['metadata'] ?? []);
        if (($initialMeta['origin_executive_event_id'] ?? '') !== (string) ($approval['id'] ?? '')
            || ($initialMeta['company_code'] ?? '') !== $company
            || ($initialMeta['source_chamber'] ?? '') !== $chamber) {
            return $deny('Task downstream tidak terhubung dengan approval Executive/PT/chamber aktif.');
        }
        $gaEvent = null;
        if ($gaRequired) {
            foreach ($events as $event) {
                if (($event['action_code'] ?? '') === 'GA_SUBMIT'
                    && (int) ($event['sequence_no'] ?? 0) > (int) $route['sequence_no']
                    && (int) ($event['sequence_no'] ?? 0) <= (int) $last['sequence_no']) {
                    $gaEvent = $event;
                }
            }
            if (!$gaEvent || ($gaEvent['from_status'] ?? '') !== 'GA_REVIEW'
                || ($gaEvent['to_status'] ?? '') !== 'FINANCE_REVIEW'
                || (string) (($gaEvent['metadata'] ?? [])['ga_task_id'] ?? '') !== (string) ($initialTask['id'] ?? '')
                || ($initialTask['status'] ?? '') !== 'APPROVED'
                || ($initialTask['decision'] ?? '') !== 'SUBMIT' || empty($initialTask['decided_at'])) {
                return $deny('Review GA pada siklus aktif belum disetujui atau auditnya tidak cocok.');
            }
        }
        $isRework = ($last['action_code'] ?? '') === 'REVIEWER_REWORK';
        if ($isRework) {
            $reworkId = (string) (($last['metadata'] ?? [])['rework_task_id'] ?? '');
            $reworkTask = self::byId($tasks, $reworkId);
            if (($last['from_status'] ?? '') !== 'REJECTED_BY_APPROVER'
                || !$reworkTask || ($reworkTask['step_code'] ?? '') !== 'FINANCE_REWORK'
                || ($reworkTask['status'] ?? '') !== 'APPROVED'
                || ($reworkTask['decision'] ?? '') !== 'ACK_REWORK'
                || (string) ($financeMeta['rework_event_id'] ?? '') !== (string) ($last['id'] ?? '')) {
                return $deny('Finance rework tidak mempunyai task dan audit yang cocok.');
            }
            $reviewApproved = false; $approverRejected = false;
            foreach ($events as $event) {
                $seq = (int) ($event['sequence_no'] ?? 0);
                if ($seq <= (int) $route['sequence_no'] || $seq >= (int) $last['sequence_no']) continue;
                if (($event['action_code'] ?? '') === 'REVIEWER_APPROVE') $reviewApproved = true;
                if (($event['action_code'] ?? '') === 'APPROVER_REJECT') $approverRejected = true;
            }
            if (!$reviewApproved || !$approverRejected) return $deny('Finance rework tidak mengikuti review dan penolakan approver.');
            $initialReviewTask = $gaRequired
                ? self::firstFinanceTaskFromGa($tasks, $company, $chamber)
                : $initialTask;
            if (!$initialReviewTask || ($gaRequired && empty(($initialReviewTask['metadata'] ?? [])['ga_review_id']))) {
                return $deny('Siklus Finance Review sebelum rework tidak terbukti.');
            }
        } elseif ($gaRequired) {
            if ((string) ($last['id'] ?? '') !== (string) ($gaEvent['id'] ?? '')
                || empty($financeMeta['ga_review_id'])) {
                return $deny('Finance Review Aset/Service belum diturunkan dari review GA terakhir.');
            }
        } else {
            if (($last['action_code'] ?? '') !== 'ROUTE_TO_FINANCE'
                || (string) ($initialTask['id'] ?? '') !== (string) ($finance['id'] ?? '')
                || (int) ($route['sequence_no'] ?? 0) !== (int) ($last['sequence_no'] ?? -1)) {
                return $deny('Task Finance belum diturunkan dari approval Executive yang valid.');
            }
        }
        return ['ready' => true, 'path' => $isRework ? 'REWORK' : ($gaRequired ? 'EXECUTIVE_GA' : 'EXECUTIVE'), 'reason' => ''];
    }

    private static function firstFinanceTaskFromGa(array $tasks, string $company, string $chamber): ?array
    {
        foreach ($tasks as $task) {
            $meta = (array) ($task['metadata'] ?? []);
            if (($task['step_code'] ?? '') === 'FINANCE_REVIEW'
                && !empty($meta['ga_review_id'])
                && ($meta['company_code'] ?? '') === $company
                && ($meta['source_chamber'] ?? '') === $chamber) return $task;
        }
        return null;
    }

    private static function byId(array $tasks, string $id): ?array
    {
        if ($id === '') return null;
        foreach ($tasks as $task) if ((string) ($task['id'] ?? '') === $id) return $task;
        return null;
    }
}
