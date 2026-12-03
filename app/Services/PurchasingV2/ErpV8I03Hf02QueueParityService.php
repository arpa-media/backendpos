<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2V7I06QueueContract as QueueContract;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * ERP V8 I03 HF02 — read-only transport parity probe.
 * HTTP and CLI intentionally call the same ExecutiveService::queue() used by I06.
 * This is NOT an alternate queue and MUST NOT grant or broaden visibility.
 * Only aggregate counts in the actor's existing authorized PT/chamber pairs.
 */
final class ErpV8I03Hf02QueueParityService
{
    public function __construct(
        private readonly FundRequestV2V7I01MatrixIdentityResolver $identities,
        private readonly FundRequestV2V7I05ChamberApprovalGate $gate,
        private readonly FundRequestV2ExecutiveService $executive,
    ) {}

    public function report(User $actor, ?string $company = null, ?string $chamber = null, ?string $mode = 'PENGAJUAN'): array
    {
        $company = strtoupper(trim((string) $company));
        $chamber = strtoupper(trim((string) $chamber));
        $mode = QueueContract::mode($mode);
        $identity = $this->identities->resolve($actor);
        $role = strtoupper(trim((string) ($identity['role'] ?? '')));
        $level = strtoupper(trim((string) ($identity['level'] ?? '')));
        if (!(bool) $actor->is_active || !($identity['active'] ?? false)
            || !($role === 'EXECUTIVE' || ($role === 'ADMIN' && $level === 'DEFAULT'))) {
            throw new AuthorizationException('Diagnostik antrean hanya untuk Executive terotorisasi.');
        }
        if ($company !== '' && !in_array($company, ['BKJB', 'MDMF', 'APB'], true)) {
            throw new \DomainException('Filter PT tidak dikenal.');
        }
        if ($chamber !== '' && !array_key_exists($chamber, \App\Support\PurchasingV2\FundRequestV2PermissionCatalog::CHAMBERS)) {
            throw new \DomainException('Filter chamber tidak dikenal.');
        }

        $pairs = $this->gate->candidatePairs($actor, false)
            ->filter(static fn (object $p): bool => ($company === '' || $company === (string) $p->company_code)
                && ($chamber === '' || $chamber === (string) $p->chamber_code))
            ->unique(static fn (object $p): string => (string) $p->company_code . '/' . (string) $p->chamber_code)
            ->values();
        $processPairs = $this->gate->candidatePairs($actor, true)
            ->map(static fn (object $p): string => (string) $p->company_code . '/' . (string) $p->chamber_code)
            ->values()->all();

        // A non-authorized requested pair must never yield document counts.
        $canProbe = $pairs->isNotEmpty();
        $queue = $canProbe ? $this->executive->queue($actor, $company ?: null, $chamber ?: null, $mode)
            : ['items' => [], 'has_more' => false, 'scan_truncated' => false];
        $queueIds = array_map(static fn (array $row): string => (string) ($row['id'] ?? ''), (array) $queue['items']);
        sort($queueIds);

        $funnel = [
            'submitted_in_authorized_pairs' => 0,
            'non_self' => 0,
            'sampled' => 0,
            'single_pending_task' => 0,
            'task_assigned_to_actor_or_unassigned' => 0,
            'record_gate_allows_view' => 0,
            'sample_truncated' => false,
        ];
        $rowFingerprint = null;
        if ($canProbe) {
            $steps = QueueContract::steps($mode);
            $scopeQuery = FundRequestV2::query()
                ->whereIn('mode', QueueContract::modes($mode))
                ->where('status', 'SUBMITTED')
                ->where(static function ($builder) use ($pairs): void {
                    foreach ($pairs as $pair) {
                        $builder->orWhere(static fn ($sub) => $sub
                            ->where('company_code', (string) $pair->company_code)
                            ->where('source_chamber', (string) $pair->chamber_code));
                    }
                });
            $funnel['submitted_in_authorized_pairs'] = (clone $scopeQuery)->count();
            $scopeQuery->where('requester_user_id', '<>', (string) $actor->getKey());
            $funnel['non_self'] = (clone $scopeQuery)->count();
            // Bounded sample: no unbounded Eloquent task loading on a busy ERP.
            $documents = (clone $scopeQuery)->orderBy('submitted_at')->orderBy('id')
                ->limit(101)->with(['approvalTasks' => static fn ($task) => $task
                    ->whereIn('step_code', $steps)->where('status', 'PENDING')])->get();
            $funnel['sample_truncated'] = $documents->count() > 100;
            $documents = $documents->take(100);
            $funnel['sampled'] = $documents->count();
            $ids = [];
            foreach ($documents as $doc) {
                $ids[] = (string) $doc->getKey();
                $pending = $doc->approvalTasks;
                if ($pending->count() !== 1) continue;
                $funnel['single_pending_task']++;
                if (QueueContract::pendingForActor($doc, $pending, (string) $actor->getKey()) === null) continue;
                $funnel['task_assigned_to_actor_or_unassigned']++;
                try {
                    app(FundRequestV2MatrixAccessService::class)->assertCanViewExecutiveDocument($doc, $actor);
                    $funnel['record_gate_allows_view']++;
                } catch (AuthorizationException|\DomainException) {
                    // Deliberately return only aggregate counts, never denial text.
                }
            }
            sort($ids);
            $rowFingerprint = $this->signature(implode('|', $ids));
        }

        $connection = DB::connection();
        $cfg = (array) $connection->getConfig();
        $route = Route::getRoutes()->getByName('purchasing-v2.i06.queue');
        $code = [];
        foreach ([FundRequestV2ExecutiveService::class, FundRequestV2ApprovalI01QueueService::class,
            FundRequestV2V7I05ChamberApprovalGate::class] as $class) {
            $path = (new \ReflectionClass($class))->getFileName();
            $code[] = $path && is_file($path) ? hash_file('sha256', $path) : 'missing';
        }
        $result = [
            'probe' => 'ERP-V8-I03-HF02',
            'transport' => app()->runningInConsole() ? 'CLI' : 'HTTP',
            'actor_id' => (string) $actor->getKey(),
            'role' => $role,
            'level' => $level,
            'filters' => ['company_code' => $company ?: null, 'chamber_code' => $chamber ?: null, 'mode' => $mode],
            'authorized_pairs' => $pairs->map(static fn (object $p): string => (string) $p->company_code . '/' . (string) $p->chamber_code)->all(),
            'process_pairs' => array_values(array_intersect($processPairs, $pairs->map(static fn (object $p): string => (string) $p->company_code . '/' . (string) $p->chamber_code)->all())),
            'database_signature' => $this->signature(json_encode([
                $cfg['driver'] ?? '', $cfg['host'] ?? '', $cfg['port'] ?? '', $connection->getDatabaseName(),
            ], JSON_THROW_ON_ERROR)),
            'source_signature' => substr(hash('sha256', implode('|', $code)), 0, 20),
            'i06_route_action' => $route ? $route->getActionName() : 'MISSING',
            'scope_document_signature' => $rowFingerprint,
            'live_i06_service' => [
                'items_returned' => count($queueIds),
                'items_signature' => $this->signature(implode('|', $queueIds)),
                'has_more' => (bool) ($queue['has_more'] ?? false),
                'scan_truncated' => (bool) ($queue['scan_truncated'] ?? false),
            ],
            'funnel' => $funnel,
            'explanation' => $this->explanation($pairs->count(), $funnel, count($queueIds)),
        ];
        return $result;
    }

    private function signature(string $input): string
    {
        // Stable across HTTP & CLI for the same app; never expose the app key.
        return substr(hash_hmac('sha256', $input, (string) config('app.key', '')), 0, 20);
    }

    private static function explanation(int $pairCount, array $funnel, int $queueCount): string
    {
        if ($pairCount === 0) return 'NO_AUTHORIZED_PAIR';
        if ($queueCount > 0) return 'QUEUE_VISIBLE_IN_THIS_RUNTIME';
        if ($funnel['submitted_in_authorized_pairs'] === 0) return 'NO_SUBMITTED_IN_THIS_DATABASE_AND_SCOPE';
        if ($funnel['non_self'] === 0) return 'ONLY_SELF_REQUESTS';
        if ($funnel['single_pending_task'] === 0) return 'NO_SINGLE_PENDING_EXECUTIVE_TASK_IN_SAMPLE';
        if ($funnel['task_assigned_to_actor_or_unassigned'] === 0) return 'PENDING_TASK_ASSIGNED_ELSEWHERE_OR_TASK_CONTRACT_INVALID';
        if ($funnel['record_gate_allows_view'] === 0) return 'RECORD_LEVEL_AUTHORIZATION_DENIED';
        return 'QUEUE_DIFFERENCE_REQUIRES_LIVE_COMPARISON';
    }
}
