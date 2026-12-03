<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Exact, reviewed catalog names from I11-P01. This class only describes
 * possible Matrix rights; it NEVER grants them to a role, level or user.
 * Permission identifiers are schema constants, NEVER login identity checks.
 */
final class ErpFixV1I11P02AuthorityCatalog
{
    public const EXPECTED_DISTINCT = 68;

    // Reuse the hidden policy-only namespace handled by I10-HF01 UI + backend.
    public const PATH_PREFIX = ErpFixV1I10LegacyMatrixCatalog::PATH_PREFIX.'i11-p02/';

    public static function sourcePath(): string
    {
        return __DIR__.'/ErpFixV1I11P02AuthorityCatalog.json';
    }

    /** @return array<string,array{portal:string,domain:string,risk:string,state:string}> */
    public static function definitions(): array
    {
        $source = file_get_contents(self::sourcePath());
        if ($source === false) throw new RuntimeException('I11-P02 classification source missing.');
        $data = json_decode($source, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ($data['contract'] ?? null) !== 'ERP-FIX-V1-I11-P02'
            || ! is_array($data['groups'] ?? null)) {
            throw new RuntimeException('Invalid I11-P02 classification contract.');
        }

        $definitions = [];
        foreach ($data['groups'] as $group) {
            if (! is_array($group) || ! is_array($group['permissions'] ?? null)) {
                throw new RuntimeException('Invalid I11-P02 classification group.');
            }
            $portal = (string) ($group['portal'] ?? '');
            $domain = (string) ($group['domain'] ?? '');
            $risk = (string) ($group['risk'] ?? '');
            $state = (string) ($group['state'] ?? '');
            if (! in_array($portal, ['finance', 'human-resource', 'purchasing', 'warehouse'], true)
                || ! preg_match('/^[A-Z][A-Z_]+$/', $domain)
                || ! in_array($risk, ['HIGH', 'CRITICAL', 'REVIEW_ONLY'], true)
                || ! in_array($state, ['ACTIVE_POLICY', 'INACTIVE_REVIEW'], true)) {
                throw new RuntimeException('Unreviewed I11-P02 policy metadata.');
            }
            foreach ($group['permissions'] as $name) {
                if (! is_string($name)
                    || ! preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+$/', $name)
                    || isset($definitions[$name])
                    || $name === ErpFixV1I10LegacyMatrixCatalog::RETIRED_V17_PERMISSION) {
                    throw new RuntimeException('Duplicate/unsafe I11-P02 permission identifier.');
                }
                $definitions[$name] = compact('portal', 'domain', 'risk', 'state');
            }
        }

        if (count($definitions) !== self::EXPECTED_DISTINCT
            || ($definitions['admin.access']['state'] ?? null) !== 'INACTIVE_REVIEW'
            || ($definitions['admin.access']['risk'] ?? null) !== 'REVIEW_ONLY') {
            throw new RuntimeException('I11-P02 expected permission set or admin.access quarantine differs.');
        }
        foreach ($definitions as $name => $metadata) {
            if (($name === 'admin.access') !== ($metadata['state'] === 'INACTIVE_REVIEW')) {
                throw new RuntimeException('Only admin.access may be quarantined in I11-P02.');
            }
        }
        ksort($definitions, SORT_STRING);
        return $definitions;
    }

    /** @param array{portal:string,domain:string,risk:string,state:string} $metadata */
    public static function row(string $permission, array $metadata, int $sortOrder): array
    {
        $slug = str_replace(['.', '_'], '-', $permission);
        $domain = ucwords(strtolower(str_replace('_', ' ', $metadata['domain'])));

        return [
            'code' => 'erpfix-i11-p02-'.$slug,
            'name' => 'Policy Only · ['.$metadata['risk'].'] '.$domain.' · '.$permission,
            'path' => self::PATH_PREFIX.$slug,
            'portal_code' => $metadata['portal'],
            'sort_order' => $sortOrder,
            'permission_view' => null,
            'permission_create' => null,
            'permission_update' => $permission,
            'permission_delete' => null,
            'is_active' => $metadata['state'] === 'ACTIVE_POLICY',
        ];
    }
}
