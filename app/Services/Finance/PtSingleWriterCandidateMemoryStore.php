<?php

namespace App\Services\Finance;

use LogicException;
use RuntimeException;

/**
 * Deliberately in-memory: exercises one atomic GP->PT journal transaction.
 * No database adapter exists in this patch. It must not be used as proof that
 * existing ERP callbacks accept finance_pt_journal_entries IDs.
 */
final class PtSingleWriterCandidateMemoryStore implements PtSingleWriterCandidateStoragePort
{
    private const HOOK_MODULES = [
        'I11SalesReconciliationService',
        'I12SettlementService',
        'I13PayrollAccrualService',
        'I14FundExpensePostingService',
        'I15StockRequestIntercompanyService',
        'I16OutletShoppingPostingService',
        'I17HppCategoryPostingService',
        'I18PettyCashPostingService',
    ];

    private array $posting;
    private array $journals = [];
    private array $lines = [];
    private array $links = [];
    private array $hookEvents = [];
    private bool $legacyLinkPresent;
    private ?string $faultStage;

    public function __construct(array $posting, bool $legacyLinkPresent = false, ?string $faultStage = null)
    {
        $this->posting = $posting;
        $this->legacyLinkPresent = $legacyLinkPresent;
        $this->faultStage = $faultStage;
    }

    /** Full snapshot rollback of every simulated table and callback event. */
    public function transaction(callable $action): mixed
    {
        $snapshot = [$this->posting, $this->journals, $this->lines, $this->links, $this->hookEvents];
        try {
            return $action();
        } catch (\Throwable $error) {
            [$this->posting, $this->journals, $this->lines, $this->links, $this->hookEvents] = $snapshot;
            throw $error;
        }
    }

    public function lockedPosting(): array
    {
        // Memory-only stand-in for SELECT ... FOR UPDATE; never an HTTP/DB lock.
        return $this->posting;
    }

    public function hasLegacyJournalHistory(): bool
    {
        return $this->legacyLinkPresent;
    }

    public function linkForVersion(int $version): ?array
    {
        return $this->links[$version] ?? null;
    }

    public function hasSourceKey(string $sourceKey): bool
    {
        foreach ($this->journals as $journal) {
            if ($journal['source_key'] === $sourceKey) return true;
        }
        return false;
    }

    /** Simulated no-op only. Never counts as permission, period or tax clearance. */
    public function assertPrePostControls(array $plan): void
    {
        if (!isset($plan['snapshot_sha256'], $plan['company_code'])) {
            throw new LogicException('Missing atomic writer plan integrity.');
        }
    }

    /** Simulates callbacks only; real legacy ERP callbacks are never called. */
    public function beforeHooks(): void
    {
        foreach (self::HOOK_MODULES as $module) {
            $this->hookEvents[] = 'before:'.$module;
        }
    }

    public function insertHeader(array $values): string
    {
        // Fixed, valid ULID-shaped fixture ID; production generation is NOT implemented.
        $journalId = '01M82B3DBZX0M1QR7WN9KC5AA1';
        if ($this->journals !== []) throw new LogicException('Simulated duplicate PT journal.');
        $this->journals[$journalId] = $values + ['id' => $journalId];
        return $journalId;
    }

    public function insertLines(string $journalId, array $values): void
    {
        if (!isset($this->journals[$journalId])) throw new LogicException('PT journal header missing.');
        if (count($values) < 2 || count($values) > 100) throw new LogicException('Invalid PT journal line count.');
        $this->lines[$journalId] = $values;
        $this->failAt('AFTER_LINES');
    }

    public function insertLink(array $values): void
    {
        $version = (int) $values['posting_version'];
        if (isset($this->links[$version]) || !isset($this->journals[$values['journal_entry_id']])) {
            throw new LogicException('Duplicate or orphan PT GP link.');
        }
        $this->links[$version] = $values;
        $this->failAt('AFTER_LINK');
    }

    public function compareAndSwapPosting(int $expectedVersion, string $expectedFingerprint, int $version): void
    {
        if ((string) ($this->posting['status'] ?? '') !== 'DRAFT'
            || (int) ($this->posting['posting_version'] ?? -1) !== $expectedVersion
            || !hash_equals((string) ($this->posting['source_fingerprint'] ?? ''), $expectedFingerprint)) {
            throw new LogicException('GP compare-and-swap failed (concurrent edit).');
        }
        $this->posting['status'] = 'POSTED';
        $this->posting['posting_version'] = $version;
        $this->failAt('AFTER_GP_UPDATE');
    }

    public function afterHooks(): void
    {
        foreach (self::HOOK_MODULES as $module) {
            $this->hookEvents[] = 'after:'.$module;
        }
        $this->failAt('AFTER_CALLBACKS');
    }

    public function journal(string $id): ?array
    {
        return $this->journals[$id] ?? null;
    }

    public function snapshot(): array
    {
        return [
            'posting_status' => (string) ($this->posting['status'] ?? ''),
            'posting_version' => (int) ($this->posting['posting_version'] ?? -1),
            'journal_count' => count($this->journals),
            'line_count' => array_sum(array_map('count', $this->lines)),
            'gp_link_count' => count($this->links),
            'before_hook_simulations' => count(array_filter($this->hookEvents, static fn (string $v): bool => str_starts_with($v, 'before:'))),
            'after_hook_simulations' => count(array_filter($this->hookEvents, static fn (string $v): bool => str_starts_with($v, 'after:'))),
            'hook_order' => $this->hookEvents,
            'legacy_journal_writes' => 0,
            'database_writes' => 0,
        ];
    }

    private function failAt(string $stage): void
    {
        if ($this->faultStage === $stage) throw new RuntimeException('SIMULATED_FAULT_'.$stage);
    }
}
