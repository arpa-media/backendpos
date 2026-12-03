<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use DomainException;

/**
 * ERP V7 I04 - pure PRv2 Executive approval task contract.
 * Never reads legacy PR data, V17 hierarchy or a client-provided role.
 * Two historical formats are read-only compatible; all NEW tasks use V7.
 */
final class FundRequestV2V7I04ExecutiveTaskContract
{
    public const POLICY_VERSION = 'ERP_V7_I04_MATRIX_FIRST';

    /** @return array{assigned_role:string,assigned_access_level:string,metadata:array<string,string>} */
    public static function assignment(object $document): array
    {
        $chamber = (string) ($document->source_chamber ?? '');
        $level = FundRequestV2V7I01ApprovalPolicy::expectedExecutiveLevel($chamber);
        $mode = (string) ($document->mode ?? '');
        $company = (string) ($document->company_code ?? '');
        if ($level === null || !in_array($mode, ['PENGAJUAN', 'REIMBURSE'], true)
            || !in_array($company, ['BKJB', 'MDMF', 'APB'], true)
            || (string) ($document->approval_chamber ?? '') !== $chamber
            || ($chamber === 'WAREHOUSE' && $company !== 'APB')) {
            throw new DomainException('Mapping task Executive PRv2 tidak valid.');
        }
        return [
            'assigned_role' => 'EXECUTIVE',
            'assigned_access_level' => $level,
            'metadata' => [
                'mode' => $mode,
                'company_code' => $company,
                'source_chamber' => $chamber,
                'approval_chamber' => $chamber,
                'approval_level' => $level,
                'policy_version' => self::POLICY_VERSION,
            ],
        ];
    }

    public static function pendingTask(object $document, iterable $tasks): ?object
    {
        if ((string) ($document->status ?? '') !== 'SUBMITTED') return null;
        try { self::assignment($document); } catch (DomainException) { return null; }
        $step = (string) $document->mode === 'REIMBURSE' ? 'REIMBURSE_EXECUTIVE' : 'EXECUTIVE';
        $candidate = null;
        foreach ($tasks as $task) {
            if (!is_object($task) || (string) ($task->step_code ?? '') !== $step
                || (string) ($task->status ?? '') !== 'PENDING') continue;
            if ($candidate !== null) return null; // fail closed: duplicate pending
            $candidate = $task;
        }
        if ($candidate === null || (string) ($candidate->id ?? '') === ''
            || (int) ($candidate->round_no ?? 0) < 1) return null;

        $meta = (array) ($candidate->metadata ?? []);
        $chamber = (string) $document->source_chamber;
        $company = (string) $document->company_code;
        $mode = (string) $document->mode;
        $role = (string) ($candidate->assigned_role ?? '');
        $level = (string) ($candidate->assigned_access_level ?? '');

        // New V7 tasks must use exact role + chamber-level and full provenance.
        if ($role === 'EXECUTIVE' && $level !== '') {
            $expected = self::assignment($document);
            if (!FundRequestV2V7I01ApprovalPolicy::isExecutiveLevelForChamber($level, $chamber)
                || ($meta['policy_version'] ?? null) !== self::POLICY_VERSION
                || ($meta['mode'] ?? null) !== $mode
                || ($meta['company_code'] ?? null) !== $company
                || ($meta['source_chamber'] ?? null) !== $chamber
                || ($meta['approval_chamber'] ?? null) !== $chamber
                || !FundRequestV2V7I01ApprovalPolicy::isExecutiveLevelForChamber(
                    (string) ($meta['approval_level'] ?? ''), $chamber)) return null;
            return $candidate;
        }

        // Legacy PENGAJUAN: role = approval_chamber, level = EXECUTIVE.
        if ($mode === 'PENGAJUAN' && $role === $chamber && $level === 'EXECUTIVE'
            && ($meta['company_code'] ?? null) === $company
            && ($meta['source_chamber'] ?? null) === $chamber
            && !isset($meta['policy_version'])) return $candidate;

        // Legacy REIMBURSE: role = EXECUTIVE, level = null/empty.
        if ($mode === 'REIMBURSE' && $role === 'EXECUTIVE' && $level === ''
            && ($meta['mode'] ?? null) === 'REIMBURSE'
            && ($meta['company_code'] ?? null) === $company
            && ($meta['chamber'] ?? null) === $chamber
            && !isset($meta['policy_version'])) return $candidate;

        return null;
    }

    public static function assertPending(object $document, iterable $tasks): object
    {
        $task = self::pendingTask($document, $tasks);
        if ($task === null) {
            throw new DomainException('Task Executive PRv2 hilang, ambigu, atau mapping chamber tidak sesuai. Muat ulang.');
        }
        return $task;
    }
}
