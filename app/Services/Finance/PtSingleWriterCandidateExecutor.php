<?php

namespace App\Services\Finance;

use LogicException;

/**
 * Executable memory-only rehearsal of the future atomic writer.
 * It deliberately accepts ONLY PtSingleWriterCandidateMemoryStore, not a DB
 * connection or generic persistence adapter. Production posting is locked.
 */
final class PtSingleWriterCandidateExecutor
{
    public function __construct(private readonly PtSingleWriterTransactionBlueprint $blueprint)
    {
    }

    /**
     * @return array{blueprint: array, first_attempt: array, replay_attempt: array, state: array}
     */
    public function simulate(array $gp, array $draft, bool $legacyLinkPresent = false, ?string $faultStage = null): array
    {
        $plan = $this->validatedPlan($gp, $draft);
        $memory = new PtSingleWriterCandidateMemoryStore($gp, $legacyLinkPresent, $faultStage);
        $first = $this->execute($memory, $plan);
        $replay = $this->execute($memory, $plan);

        return [
            'contract' => 'ERP-COA-UNIFIED-PT-I04-P08',
            'mode' => 'MEMORY_ONLY_ATOMIC_TRANSACTION_REHEARSAL',
            'status' => 'SIMULATED_SINGLE_WRITER_PRODUCTION_LOCKED',
            'blueprint_sha256' => $plan['snapshot_sha256'],
            'first_attempt' => $first,
            'replay_attempt' => $replay,
            'state' => $memory->snapshot(),
            'real_finance_callbacks_invoked' => false,
            'runtime_authorization_verified' => false,
            'production_writer_enabled' => false,
            'database_writes' => 0,
        ];
    }

    /** Unit-test seam: rolls back everything when a simulated stage fails. */
    public function attemptInMemory(PtSingleWriterCandidateMemoryStore $memory, array $gp, array $draft): array
    {
        $plan = $this->validatedPlan($gp, $draft);
        return $this->execute($memory, $plan);
    }

    /** Always fails BEFORE any database access. No switch flag, no DB code. */
    public function postToProduction(): never
    {
        (new PtSingleWriterCutoverLockedGate())->assertCanSwitchWriter();
    }

    private function validatedPlan(array $gp, array $draft): array
    {
        $plan = $this->blueprint->build($gp, $draft);
        // The P07 output hashes the source fingerprint but does not expose it.
        // Retain the validated value for subsequent compare-and-swap checks.
        $plan['source_fingerprint'] = (string) $gp['source_fingerprint'];
        return $plan;
    }

    private function execute(PtSingleWriterCandidateStoragePort $memory, array $plan): array
    {
        return $memory->transaction(function () use ($memory, $plan): array {
            $gp = $memory->lockedPosting();
            if ((string) ($gp['id'] ?? '') !== $plan['general_posting_id']
                || strtoupper((string) ($gp['company_code'] ?? '')) !== $plan['company_code']) {
                throw new LogicException('GP/PT ownership changed during simulated lock.');
            }
            // Even when the same GP version exists in the PT ledger, any legacy
            // journal history makes cutover replay unsafe without reconciliation.
            if ($memory->hasLegacyJournalHistory()) {
                throw new LogicException('Legacy GP journal history present; never dual post.');
            }
            $version = (int) $plan['next_posting_version'];
            $link = $memory->linkForVersion($version);

            if ((string) ($gp['status'] ?? '') === 'POSTED') {
                if ((int) ($gp['posting_version'] ?? -1) !== $version || !$link) {
                    throw new LogicException('POSTED GP has no matching PT ledger version.');
                }
                $entry = $memory->journal((string) $link['journal_entry_id']);
                if (!$entry || (string) ($entry['source_key'] ?? '') !== $plan['journal_source_key']
                    || !hash_equals((string) ($entry['snapshot_sha256'] ?? ''), $plan['snapshot_sha256'])
                    || !hash_equals((string) ($gp['source_fingerprint'] ?? ''), $plan['source_fingerprint'])
                    || !hash_equals((string) ($link['source_snapshot_sha256'] ?? ''), $plan['snapshot_sha256'])) {
                    throw new LogicException('Existing PT journal is not identical; manual reconciliation required.');
                }
                return ['status' => 'POSTED', 'idempotent' => true, 'posting_version' => $version, 'journal_entry_id' => (string) $link['journal_entry_id']];
            }

            if ((string) ($gp['status'] ?? '') !== 'DRAFT'
                || (int) ($gp['posting_version'] ?? -1) !== $plan['expected_current_version']
                || !hash_equals((string) ($gp['source_fingerprint'] ?? ''), $plan['source_fingerprint'])) {
                throw new LogicException('GP draft version/fingerprint drift; abort.');
            }
            if ($link || $memory->hasSourceKey($plan['journal_source_key'])) {
                throw new LogicException('PT journal source key/version collision; abort.');
            }
            // The future SQL adapter MUST enforce caller permission/outlet scope,
            // period lock, CoA activity and source approvals here. The memory
            // implementation is explicitly not authoritative for these checks.
            $memory->assertPrePostControls($plan);
            // Hooks are ordered exactly like the legacy writer but NO actual
            // I11–I18 callback is called: they still assume legacy journal IDs.
            $memory->beforeHooks();
            $journalId = $memory->insertHeader([
                'company_code' => $plan['company_code'],
                'source_type' => 'GENERAL',
                'source_id' => $plan['general_posting_id'],
                'source_key' => $plan['journal_source_key'],
                'snapshot_sha256' => $plan['snapshot_sha256'],
                'total_debit' => $plan['debit'],
                'total_credit' => $plan['credit'],
                'status' => 'POSTED',
            ]);
            $memory->insertLines($journalId, $plan['lines']);
            $memory->insertLink([
                'company_code' => $plan['company_code'],
                'general_posting_id' => $plan['general_posting_id'],
                'posting_version' => $version,
                'journal_entry_id' => $journalId,
                'source_key' => $plan['journal_source_key'],
                'source_snapshot_sha256' => $plan['snapshot_sha256'],
            ]);
            $memory->compareAndSwapPosting((int) $plan['expected_current_version'], $plan['source_fingerprint'], $version);
            $memory->afterHooks();

            return ['status' => 'POSTED', 'idempotent' => false, 'posting_version' => $version, 'journal_entry_id' => $journalId];
        });
    }
}
