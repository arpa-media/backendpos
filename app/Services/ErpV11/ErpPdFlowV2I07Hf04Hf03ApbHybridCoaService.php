<?php

namespace App\Services\ErpV11;

use RuntimeException;

/**
 * Source-preserving adapter for approved APB per-row labels. The canonical
 * I08CompanyCoaService and the immutable workbook snapshot are never edited.
 */
final class ErpPdFlowV2I07Hf04Hf03ApbHybridCoaService
{
    public const CONTRACT = 'ERP-PD-FLOW-V2-I07-HF04-HF03';
    public const WORKBOOK_SHA256 = '9825476fde1c4821ef78f8daa90a0e6798eeb51e7b978e68041080f2b0d4fd04';
    public const SNAPSHOT_SHA256 = 'cac6bc783fa44fb617f3467e4414e0ea917a9f84f009b96bc63eea758419cdeb';
    // Hard-lock the exact, reviewed hybrid resolution bytes. Do not change
    // without issuing a new patch and a new Finance approval.
    public const RESOLUTION_SHA256 = '5214b25a06b642ff7cd838ab2ebe2c95c04ad850e7c59a582a106066143e4317';

    public function prepare(I08CompanyCoaService $base): array
    {
        $sourcePath = database_path('data/erp_v11_i08_coa_source.json');
        if (! is_file($sourcePath) || hash_file('sha256', $sourcePath) !== self::SNAPSHOT_SHA256) {
            throw new RuntimeException('APB hybrid requires exact approved I08 workbook snapshot; source mismatch.');
        }

        $resolutionPath = database_path('data/erp_pd_flow_v2_i07_hf04_hf03_apb_hybrid_resolutions.json');
        if (! is_file($resolutionPath) || hash_file('sha256', $resolutionPath) !== self::RESOLUTION_SHA256) {
            throw new RuntimeException('APB hybrid resolution missing or changed; no import.');
        }
        $policy = json_decode((string) file_get_contents($resolutionPath), true, 512, JSON_THROW_ON_ERROR);
        $source = $base->source();
        if (($source['workbook_sha256'] ?? '') !== self::WORKBOOK_SHA256
            || ($policy['workbook_sha256'] ?? '') !== self::WORKBOOK_SHA256
            || ($policy['contract'] ?? '') !== self::CONTRACT
            || ($policy['company'] ?? '') !== 'APB'
            || ($policy['baseline_name_source'] ?? '') !== 'hierarchy') {
            throw new RuntimeException('APB hybrid contract/fingerprint mismatch.');
        }
        $expectedFixes = [
            'BKJB' => ['190' => '1050301', '191' => '1050302', '192' => '1050303'],
            'MDMF' => ['150' => '1050301', '151' => '1050302', '152' => '1050303'],
            'APB' => ['100' => '1050301', '101' => '1050302', '102' => '1050303'],
        ];
        foreach ($expectedFixes as $pt => $rows) {
            $actual = (array) ($policy['companies'][$pt] ?? []);
            if (array_keys($actual) !== array_keys($rows)) {
                throw new RuntimeException('Unexpected CoA code resolution rows for '.$pt);
            }
            foreach ($rows as $line => $newCode) {
                if ($actual[$line] !== ['code' => $newCode]) {
                    throw new RuntimeException('Unexpected CoA code resolution '.$pt.'/'.$line);
                }
            }
        }
        if (count($policy['companies'] ?? []) !== 3) {
            throw new RuntimeException('Hybrid CoA must contain three PT code-resolution groups.');
        }

        $expectedNames = [
            '58' => ['10402', 'Settlement Digital', 'PENDING_PARENT_REVIEW'],
            '59' => ['1040201', 'Settlement QRIS', 'PENDING_QRIS_REVIEW'],
            '60' => ['1040202', 'Settlement GoPay', 'CONFIRMED_BY_USER'],
            '61' => ['1040203', 'Settlement ShopeePay', 'CONFIRMED_BY_USER'],
            '62' => ['1040204', 'Settlement GrabPay', 'CONFIRMED_BY_USER'],
        ];
        $overrides = (array) ($policy['apb_name_overrides'] ?? []);
        if (array_keys($overrides) !== array_keys($expectedNames)) {
            throw new RuntimeException('Hybrid name override rows differ from approved scope.');
        }

        $originalNames = [];
        $seen = [];
        $effective = $source;
        foreach ($effective['companies']['APB']['accounts'] as &$row) {
            $line = (string) ($row['source_row'] ?? '');
            $hierarchy = trim((string) ($row['name_hierarchy'] ?? ''));
            $mirror = trim((string) ($row['name_mirror'] ?? ''));
            if ($mirror !== '' && $mirror !== $hierarchy) {
                $originalNames[$line] = ['code' => (string) $row['code'], 'hierarchy' => $hierarchy, 'mirror' => $mirror];
            }
            if (! isset($overrides[$line])) {
                continue;
            }
            [$code, $target, $approval] = $expectedNames[$line];
            if ((string) $row['code'] !== $code || $mirror !== $target
                || $overrides[$line] !== ['code' => $code, 'source' => 'mirror', 'expected_name' => $target, 'approval' => $approval]) {
                throw new RuntimeException('Source/name verification failed at APB row '.$line);
            }
            $row['name_hierarchy'] = $mirror; // in-memory only; canonical source untouched
            $seen[] = $line;
        }
        unset($row);
        if (count($originalNames) !== 47 || count($seen) !== 5
            || count($source['companies']['APB']['accounts']) !== 415) {
            throw new RuntimeException('APB source structure/name-difference count changed.');
        }

        // The canonical builder resolves code duplicates and infers parent,
        // postability, normal balance and account types. It remains authoritative.
        $build = $base->build($effective, 'APB', (array) $policy['companies']['APB'], 'hierarchy');
        return [
            'source' => $source,
            'build' => $build,
            'resolution_sha256' => self::RESOLUTION_SHA256,
            'original_name_differences' => 47,
            'hybrid_name_overrides' => 5,
            'remaining_hierarchy_choices' => 42,
            'review_gates' => [
                'DIGITAL_PARENT_AND_QRIS_LABEL_REVIEW_REQUIRED',
                'GOPAY_1040202_VS_10403_DUAL_PATH_REVIEW_REQUIRED',
                'BANK_AND_INVENTORY_NAMING_FINANCE_REVIEW_REQUIRED',
                'I10_GL_LEGACY_BRIDGE_NOT_VALIDATED',
            ],
        ];
    }
}
