<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

/**
 * ERP V7 I01 — pure, deny-by-default role/level rule for PRv2 Executive.
 *
 * This is an ELIGIBILITY predicate, not a complete document authorization:
 * a caller must also validate PT/outlet integrity, active task, current state,
 * request owner, Matrix AND Spatie grants, and transaction/audit constraints.
 * No dependency on V17 assignment, nomination or hierarchy tables.
 *
 * Source chamber codes are the exact PRv2 persisted codes. Access level
 * aliases are deliberately enumerated, never inferred by fuzzy matching.
 */
final class FundRequestV2V7I01ApprovalPolicy
{
    /** @var array<string,string> Exact PRv2 chamber => canonical Executive level. */
    public const CHAMBER_LEVEL = [
        'OPERASIONAL' => 'OPERASIONAL',
        'HUMAN_RESOURCE' => 'HR',
        'FINANCE' => 'FINANCE',
        'BRAND' => 'BRAND',
        'GENERAL_AFFAIR' => 'GA', // I02-HF01: GA -> Executive GA (distinct from BRAND).
        'PURCHASING' => 'PURCHASING',
        'EXECUTIVE' => 'EXECUTIVE',
        'WAREHOUSE' => 'WAREHOUSE',
    ];

    /**
     * Allowed spellings for active access_levels.code. Never grant via ALL,
     * DEFAULT, EXECUTIVE, '*' or an unknown string.
     * @var array<string,list<string>>
     */
    private const LEVEL_ALIASES = [
        'OPERASIONAL' => ['OPERASIONAL', 'OPERATION', 'OPERATIONAL', 'OPERATIONS'],
        'HR' => ['HR', 'HRD', 'HUMAN_RESOURCE', 'HUMAN_RESOURCES'],
        'FINANCE' => ['FINANCE'],
        'BRAND' => ['BRAND'],
        'GA' => ['GA', 'GENERAL_AFFAIR'],
        'PURCHASING' => [
            'PURCHASING', 'PURCHASING_PROCUREMENT',
            'PURCHASING_AND_PROCUREMENT', 'FNB_PURCHASING',
            'FNB_PURCHASING_PROCUREMENT', 'FNB_PURCHASING_AND_PROCUREMENT',
        ],
        'EXECUTIVE' => ['EXECUTIVE'],
        'WAREHOUSE' => ['WAREHOUSE', 'GUDANG'],
    ];

    public static function expectedExecutiveLevel(string $sourceChamber): ?string
    {
        // Do not accept aliases as document source chamber: DB stores canonical codes.
        return self::CHAMBER_LEVEL[$sourceChamber] ?? null;
    }

    public static function isExecutiveLevelForChamber(string $level, string $sourceChamber): bool
    {
        $target = self::expectedExecutiveLevel($sourceChamber);
        return $target !== null && in_array(self::normalise($level), self::LEVEL_ALIASES[$target] ?? [], true);
    }

    /**
     * @param array{role?:string,level?:string,active?:bool} $identity Trusted DB identity
     * @param array{matrix_view?:bool,matrix_process?:bool,spatie_view?:bool,spatie_process?:bool} $evidence
     *        Evidence must come from current server-side Access Matrix + Spatie, not payload.
     * @param bool $process View and Process have deliberately distinct requirements.
     */
    public static function permits(
        array $identity,
        string $sourceChamber,
        array $evidence,
        bool $process = false,
        ?string $actorUserId = null,
        ?string $requesterUserId = null,
    ): bool {
        if (($identity['active'] ?? false) !== true
            || self::expectedExecutiveLevel($sourceChamber) === null
            || ($evidence['matrix_view'] ?? false) !== true
            || ($evidence['spatie_view'] ?? false) !== true) {
            return false;
        }

        $role = strtoupper(trim((string) ($identity['role'] ?? ''))); // No fuzzy aliases for privileged roles.
        $level = self::normalise((string) ($identity['level'] ?? ''));
        $eligible = ($role === 'EXECUTIVE' && self::isExecutiveLevelForChamber($level, $sourceChamber))
            || ($role === 'ADMIN' && $level === 'DEFAULT');
        if (!$eligible) return false;
        if (!$process) return true;

        if (($evidence['matrix_process'] ?? false) !== true
            || ($evidence['spatie_process'] ?? false) !== true) {
            return false;
        }
        // A decision is never allowed if either identity is absent. SoD also
        // applies to Administrator, even if the request owner is an Executive.
        $actorId = trim((string) $actorUserId);
        $requesterId = trim((string) $requesterUserId);
        return $actorId !== '' && $requesterId !== '' && !hash_equals($actorId, $requesterId);
    }

    private static function normalise(string $value): string
    {
        // Reject unlisted punctuation rather than sanitising arbitrary codes into a grant.
        if (!preg_match('/^[A-Za-z0-9_ &\-]+$/D', $value)) return '';
        $normalised = preg_replace('/[^A-Z0-9]+/', '_', strtoupper(trim($value)));
        return trim((string) $normalised, '_');
    }
}
