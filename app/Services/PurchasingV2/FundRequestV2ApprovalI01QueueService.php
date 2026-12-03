<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\PurchasingV2\FundRequestV2;
use App\Domain\PurchasingV2\FundRequestV2V7I06QueueContract as QueueContract;
use App\Models\User;
use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * ERP PRv2 Approval I01: read-only Executive queue scanner.
 *
 * A limit on candidate rows before authorization caused valid PRs behind
 * unrelated/self-owned candidates to disappear from the queue. This reader
 * applies safe coarse scope first, then scans bounded batches until it
 * finds authorized rows. Final document authorization stays in I06 service.
 *
 * No grants, approvals, tasks, documents or accounting records are mutated.
 */
final class FundRequestV2ApprovalI01QueueService
{
    /**
     * @param callable(FundRequestV2): bool $canApprove I06's existing, strict matrix + Spatie decision policy
     * @param callable(FundRequestV2): array $summarize I06's existing response serializer
     * @return array{items:array,has_more:bool,scan_truncated:bool}
     */
    public function read(User $actor, ?string $company, ?string $chamber, callable $canApprove, callable $summarize, ?string $mode = 'PENGAJUAN'): array
    {
        $company = strtoupper(trim((string) $company));
        $chamber = strtoupper(trim((string) $chamber));
        $mode = QueueContract::mode($mode);
        $steps = QueueContract::steps($mode);
        if ($company !== '' && !in_array($company, ['BKJB', 'MDMF', 'APB'], true)) {
            throw new DomainException('Kode PT tidak valid.');
        }
        if ($chamber !== '' && !array_key_exists($chamber, Catalog::CHAMBERS)) {
            throw new DomainException('Chamber tidak valid.');
        }

        $empty = ['items' => [], 'has_more' => false, 'scan_truncated' => false];
        if (!$actor->is_active) return $empty;
        // ERP_V5_I01_EXECUTIVE_QUEUE_SCOPE: same view/process intersection as the chamber monitor.
        // A role label alone is never an approval grant.
        $scope = new FundRequestV2V5I01ExecutiveScopeService();
        // I04: view-only Executive receives a read-only queue. A PROCESS
        // denial must never be mistaken for a permission to decide.
        // I05: ADMIN and EXECUTIVE both require an explicit Matrix/Spatie
        // View grant for the actual chamber, never an unrestricted admin scan.
        $pairs = $scope->queuePairs($actor, false);
        if ($pairs->isEmpty()) return $empty;
        $allowSelf = app(FundRequestV2V7I03DataScopeService::class)->isAdmin($actor)
            && (bool) config('erp_v11_i02.admin_self_approval_enabled', false);

        $query = FundRequestV2::query()
            ->whereIn('mode', QueueContract::modes($mode))
            ->where('status', 'SUBMITTED')
            // ERP V11 I02: the owner filter is applied below for all other
            // roles; admin self-decisions are still checked per document.
            ->whereHas('approvalTasks', static fn ($task) => $task
                ->whereIn('step_code', $steps)->where('status', 'PENDING'))
            ->withCount(['approvalTasks as i01_pending_executive_count' => static fn ($task) => $task
                ->whereIn('step_code', $steps)->where('status', 'PENDING')])
            // V6 I02: batch-eager-load only pending tasks so the list and locked
            // transaction validate exactly the same task/chamber contract.
            ->with(['approvalTasks' => static fn ($task) => $task
                ->whereIn('step_code', $steps)->where('status', 'PENDING')]);
        if (!(app(FundRequestV2V7I03DataScopeService::class)->isAdmin($actor)
            && (bool) config('erp_v11_i02.admin_self_approval_enabled', false))) {
            $query->where('requester_user_id', '<>', (string) $actor->getKey());
        }

        {
            // Candidate PT/chamber pairs are read-only, independently scoped.
            // The per-document gate makes the final decision for every row.
            // Final authority is checked in I06 for EVERY document.
            $query->where(static function ($group) use ($pairs): void {
                foreach ($pairs as $pair) {
                    $group->orWhere(static function ($pairQuery) use ($pair): void {
                        $pairQuery->where('company_code', (string) $pair->company_code)
                            ->where('source_chamber', (string) $pair->chamber_code);
                    });
                }
            });
        }
        if ($company !== '') $query->where('company_code', $company);
        if ($chamber !== '') $query->where('source_chamber', $chamber);

        $take = max(50, min(500, (int) config('purchasing_v2_i06.queue_scan_limit', 500)));
        $maxScanned = max($take, min(20000, (int) config('purchasing_v2_i06.i01_scan_ceiling', 10000)));
        $batchSize = min(250, $take);
        $items = [];
        $offset = 0;
        $scanned = 0;
        $truncated = false;
        $hasMore = false;

        // The original ordering remains unchanged. Only the scan boundary is
        // moved AFTER the final access checks. Batch queries are read-only.
        do {
            $remaining = $maxScanned - $scanned;
            if ($remaining <= 0) {
                $truncated = true;
                break;
            }
            $size = min($batchSize, $remaining);
            $rows = (clone $query)->orderBy('submitted_at')->orderBy('id')
                ->skip($offset)->take($size)->get();
            $found = $rows->count();
            $offset += $found;
            $scanned += $found;
            foreach ($rows as $document) {
                // A corrupted duplicate task must never look actionable.
                if ((int) $document->i01_pending_executive_count !== 1) continue;
                if (QueueContract::pendingForActor($document, $document->approvalTasks,
                    (string) $actor->getKey(), $allowSelf) === null) continue;
                if (!$canApprove($document)) continue;
                if (count($items) === $take) {
                    $hasMore = true;
                    break 2;
                }
                $items[] = $summarize($document);
            }
            if ($found < $size) break;
        } while ($scanned < $maxScanned);

        if (!$hasMore && $scanned >= $maxScanned) {
            // Don't misleadingly report an exhausted queue if the safety cap
            // was reached; the UI already displays a has_more warning.
            $truncated = (clone $query)->skip($offset)->exists();
            $hasMore = $truncated;
        }

        return ['items' => $items, 'has_more' => $hasMore, 'scan_truncated' => $truncated];
    }
}
