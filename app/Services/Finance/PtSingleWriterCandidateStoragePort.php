<?php

namespace App\Services\Finance;

/**
 * Future atomic PT journal storage contract. Production implementations MUST
 * enforce DB locks, FKs, immutable CoA, period, user/PT scope, source callbacks
 * and one transaction; this patch only supplies an in-memory implementation.
 */
interface PtSingleWriterCandidateStoragePort
{
    public function transaction(callable $action): mixed;
    public function lockedPosting(): array;
    public function hasLegacyJournalHistory(): bool;
    public function linkForVersion(int $version): ?array;
    public function hasSourceKey(string $sourceKey): bool;
    public function assertPrePostControls(array $plan): void;
    public function beforeHooks(): void;
    public function insertHeader(array $values): string;
    public function insertLines(string $journalId, array $values): void;
    public function insertLink(array $values): void;
    public function compareAndSwapPosting(int $expectedVersion, string $expectedFingerprint, int $version): void;
    public function afterHooks(): void;
    public function journal(string $id): ?array;
}
