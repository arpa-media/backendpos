<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\PurchasingV2\FundRequestV2Event;
use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Headless I02 persistence engine. No routes, commands that write, GL, PO, GR, cash or inventory effects.
 * Even if a feature flag is accidentally enabled, authorization remains DENY by default.
 * Additional approval and financial evidence adapters are mandatory at later iterations.
 */
final class FundRequestV2WorkflowService
{
    private readonly TransitionAuthorizer $authorizer;
    private readonly TransitionEvidenceGuard $evidenceGuard;

    public function __construct(
        ?TransitionAuthorizer $authorizer = null,
        ?TransitionEvidenceGuard $evidenceGuard = null,
    ) {
        $this->authorizer = $authorizer ?? new DenyAllTransitionAuthorizer();
        $this->evidenceGuard = $evidenceGuard ?? new DenyFinancialTransitionEvidenceGuard();
    }

    /**
     * @param array<string, mixed> $actorSnapshot Must be server-derived, NOT request JSON.
     * @param array<string, mixed> $metadata Must be server-validated, NOT request JSON.
     * @return array{replayed: bool, event_id: string, event_to_status: string, current_status: string, lock_version: int}
     */
    public function transition(
        string $requestId,
        string $action,
        string $actorUserId,
        string $idempotencyKey,
        int $expectedVersion,
        ?string $reason = null,
        array $actorSnapshot = [],
        array $metadata = [],
    ): array {
        // I02 config is permanently disabled until a later explicitly reviewed patch.
        if (config('purchasing_v2.enabled', false) !== true
            || config('purchasing_v2.writes_enabled', false) !== true) {
            throw new LogicException('Purchasing V2 workflow writes are disabled.');
        }
        $action = strtoupper(trim($action));
        $reason = trim((string) $reason);
        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $requestId) !== 1
            || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $actorUserId) !== 1) {
            throw new InvalidArgumentException('Request and server-resolved actor must be valid ULIDs.');
        }
        if ($expectedVersion < 0) {
            throw new InvalidArgumentException('Expected lock version must be non-negative.');
        }
        if (preg_match('/^[A-Za-z0-9:_.-]{8,120}$/D', $idempotencyKey) !== 1) {
            throw new InvalidArgumentException('A stable idempotency key (8–120 characters) is required.');
        }
        if (in_array($action, Machine::REASON_REQUIRED_ACTIONS, true) && $reason === '') {
            throw new InvalidArgumentException('Reason is mandatory for rejection or return.');
        }

        $canonical = self::canonicalize($metadata);
        $payload = json_encode([$actorUserId, $action, $reason, $canonical], JSON_THROW_ON_ERROR);
        $fingerprint = hash('sha256', $payload);

        return DB::transaction(function () use (
            $requestId, $action, $actorUserId, $idempotencyKey,
            $expectedVersion, $reason, $actorSnapshot, $metadata, $fingerprint,
        ): array {
            /** @var FundRequestV2 $request */
            $request = FundRequestV2::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();

            // Always re-authorize: an idempotent retry must not leak old data if rights were revoked.
            $this->authorizer->authorize($request, $action, $actorUserId);

            /** @var FundRequestV2Event|null $old */
            $old = FundRequestV2Event::query()
                ->where('request_id', $request->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($old !== null) {
                if (! hash_equals((string) $old->operation_fingerprint, $fingerprint)) {
                    throw new DomainException('Idempotency key reused with a different payload.');
                }
                return [
                    'replayed' => true,
                    'event_id' => (string) $old->id,
                    'event_to_status' => (string) $old->to_status,
                    'current_status' => (string) $request->status,
                    'lock_version' => (int) $request->lock_version,
                ];
            }
            if ((int) $request->lock_version !== $expectedVersion) {
                throw new DomainException('Stale workflow version. Reload the request before acting.');
            }

            $next = Machine::next(
                (string) $request->status,
                $action,
                (string) $request->category_code,
                (string) $request->mode,
            );
            if (in_array($action, Machine::EVIDENCE_ACTIONS, true)) {
                $this->evidenceGuard->assertSatisfied($request, $action, $metadata);
            }
            $now = now();
            $previous = (string) $request->status;
            $sequence = (int) $request->lock_version + 1;

            // DB transaction + row lock + unique request/key and request/sequence indexes.
            $request->status = $next;
            $request->lock_version = $sequence;
            $request->status_changed_at = $now;
            if ($next === 'SUBMITTED') {
                $request->submitted_at = $now;
            }
            if ($next === 'SETTLED') {
                $request->closed_at = $now;
            }
            $request->save();

            $event = new FundRequestV2Event();
            $event->forceFill([
                'request_id' => $request->id,
                'sequence_no' => $sequence,
                'action_code' => $action,
                'from_status' => $previous,
                'to_status' => $next,
                'actor_user_id' => $actorUserId,
                'actor_snapshot' => $actorSnapshot,
                'reason' => $reason !== '' ? $reason : null,
                'idempotency_key' => $idempotencyKey,
                'operation_fingerprint' => $fingerprint,
                'metadata' => $metadata,
                'occurred_at' => $now,
            ]);
            $event->save();

            return [
                'replayed' => false,
                'event_id' => (string) $event->id,
                'event_to_status' => $next,
                'current_status' => $next,
                'lock_version' => $sequence,
            ];
        }, 3);
    }

    /** Canonical key order makes payload fingerprints independent of associative array order. */
    private static function canonicalize(array $input): array
    {
        if (! array_is_list($input)) {
            ksort($input, SORT_STRING);
        }
        foreach ($input as $k => $value) {
            if (is_array($value)) {
                $input[$k] = self::canonicalize($value);
            }
        }
        return $input;
    }
}
