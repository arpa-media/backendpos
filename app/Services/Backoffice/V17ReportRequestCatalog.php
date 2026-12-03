<?php

namespace App\Services\Backoffice;

/**
 * V17-R04 report gateways. This registry NEVER grants a legacy destination.
 * Both the chamber-specific matrix entry and the destination's existing
 * matrix view grant are mandatory, as is the existing Report portal grant.
 */
final class V17ReportRequestCatalog
{
    public const ITEMS = [
        'operational' => [
            ['code' => 'overhandle', 'name' => 'Overhandle Report', 'path' => '/report/overhandle'],
            ['code' => 'omzet', 'name' => 'Omzet Report', 'path' => '/omzet-report/report'],
            ['code' => 'sales', 'name' => 'Sales Report', 'path' => '/sales-report/report'],
        ],
        'human-resources' => [
            ['code' => 'kpi-squad', 'name' => 'KPI Squad', 'path' => '/report/kpi-squad'],
        ],
        'finance' => [
            ['code' => 'petty-cash', 'name' => 'Petty Cash', 'path' => '/report/expense-request'],
            ['code' => 'fund-requests', 'name' => 'Pengajuan Dana', 'path' => '/report/fund-requests'],
            ['code' => 'finance-overview', 'name' => 'Finance Overview', 'path' => '/finance/overview'],
        ],
        'general-affair' => [
            ['code' => 'ticketing', 'name' => 'Ticketing Request', 'path' => '/report/general-affair/ticketing'],
            ['code' => 'cctv', 'name' => 'Request CCTV', 'path' => '/report/general-affair/cctv'],
        ],
        'purchasing-procurement' => [
            ['code' => 'fund-requests', 'name' => 'Pengajuan Dana', 'path' => '/report/fund-requests'],
        ],
        'brand' => [
            ['code' => 'sales', 'name' => 'Sales Report', 'path' => '/sales-report/report'],
        ],
        'executive' => [
            ['code' => 'owner-overview', 'name' => 'Owner Overview', 'path' => '/owner-overview'],
            ['code' => 'omzet', 'name' => 'Omzet Report', 'path' => '/omzet-report/report'],
            ['code' => 'sales', 'name' => 'Sales Report', 'path' => '/sales-report/report'],
        ],
    ];

    public static function menuCode(string $chamber, string $item): string
    {
        return 'v17rr-' . $chamber . '-' . $item;
    }

    public static function menuPath(string $chamber, string $item): string
    {
        return '/backoffice/tkj/chambers/' . $chamber . '/report-request/' . $item;
    }

    public function forChamber(array $access, string $chamberCode): array
    {
        // FnBPP-I02: Retired for ALL Chamber codes, regardless of legacy grants.
        // ITEMS remains only for migration/audit compatibility; the shared
        // Report portal and its destination permissions are untouched.
        return [
            'name' => 'Report & Request',
            'can_view' => false,
            'status' => 'retired',
            'items' => [],
        ];
    }
}
