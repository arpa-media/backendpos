<?php

declare(strict_types=1);

namespace App\Support\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as Policy;

/**
 * ERP V7 I02 catalog expansion (not authorization and not automatic grants).
 * Request menu and shared Executive queue remain untouched for compatibility.
 * Per-chamber monitor and approval menus are prepared for I03-I08 routing.
 * NO legacy PR, V17 assignment or company/chamber nomination dependencies.
 */
final class FundRequestV2V7I02MatrixCatalog
{
    public const PORTAL_CODE = 'pur-v2-fund-requests';

    /** Legacy approval menu codes RETAINED/ENABLED until I08-I09 retirement. */
    public const DEPRECATED_CODES = [
        'pur-v2-approval-admin-override',
        'pur-v2-approval-executive-cross-chamber',
    ];

    /** @return array<string,array{chamber:string,level:string,request_menu:string,request_view:string,request_create:string,monitor_menu:string,monitor_view:string,approval_menu:string,approval_view:string,approval_process:string}> */
    public static function chamberEntitlements(): array
    {
        $rows = [];
        foreach (Policy::CHAMBER_LEVEL as $chamber => $level) {
            // Use the original persisted chamber identifiers and slugs from PRv2.
            $source = FundRequestV2PermissionCatalog::CHAMBERS[$chamber] ?? null;
            if ($source === null) {
                throw new \LogicException('Unknown PRv2 chamber in V7 catalog: ' . $chamber);
            }
            $slug = (string) $source['slug'];
            $suffix = str_replace('-', '_', $slug);
            $rows[$chamber] = [
                'chamber' => $chamber,
                'level' => $level,
                'request_menu' => 'pur-v2-request-' . $slug,
                'request_view' => 'purchasing_v2.request.' . $suffix . '.view',
                'request_create' => 'purchasing_v2.request.' . $suffix . '.create',
                'monitor_menu' => 'pur-v2-monitor-' . $slug,
                'monitor_view' => 'purchasing_v2.monitor.' . $suffix . '.view',
                'approval_menu' => 'pur-v2-approval-chamber-' . $slug,
                'approval_view' => 'purchasing_v2.approval.chamber.' . $suffix . '.view',
                'approval_process' => 'purchasing_v2.approval.chamber.' . $suffix . '.process',
            ];
        }
        return $rows;
    }

    /**
     * New menu rows only. New path segments are reserved until I05-I06 UI
     * rollout. All rows start with NO grants and must not imply route access.
     * @return array<string,array{code:string,name:string,path:string,sort_order:int,permission_view:string,permission_create:?string,permission_update:?string,permission_delete:?string}>
     */
    public static function newMenus(): array
    {
        $menus = [];
        $order = 500;
        foreach (self::chamberEntitlements() as $chamber => $entry) {
            $slug = FundRequestV2PermissionCatalog::CHAMBERS[$chamber]['slug'];
            $label = FundRequestV2PermissionCatalog::CHAMBERS[$chamber]['label'];
            $basePath = $chamber === 'WAREHOUSE'
                ? '/warehouse/fund-requests'
                : '/backoffice/purchasing-v2';
            $menus[$entry['monitor_menu']] = [
                'code' => $entry['monitor_menu'],
                'name' => 'Pantau Pengajuan Saya · ' . $label . ' (V7)',
                // Reserved view; no active route until I06. Never a legacy PR route.
                'path' => $basePath . '/my-requests/' . $slug,
                'sort_order' => $order,
                'permission_view' => $entry['monitor_view'],
                'permission_create' => null,
                'permission_update' => null,
                'permission_delete' => null,
            ];
            $menus[$entry['approval_menu']] = [
                'code' => $entry['approval_menu'],
                'name' => 'Persetujuan Executive · ' . $label . ' (V7)',
                // Reserved view; I05 binds this to the existing Executive queue.
                'path' => $basePath . '/approvals/chamber/' . $slug,
                'sort_order' => $order + 1,
                'permission_view' => $entry['approval_view'],
                'permission_create' => null,
                'permission_update' => $entry['approval_process'],
                'permission_delete' => null,
            ];
            $order += 10;
        }
        return $menus;
    }

    /** @return list<string> */
    public static function newPermissions(): array
    {
        $all = [];
        foreach (self::newMenus() as $menu) {
            foreach (['permission_view', 'permission_create', 'permission_update', 'permission_delete'] as $key) {
                if ($menu[$key] !== null) $all[] = $menu[$key];
            }
        }
        return array_values(array_unique($all));
    }

    /** Role identifiers here are guidance for auditing, NEVER implicit grants. */
    public static function expectedRequesterRoles(string $chamber): array
    {
        return match ($chamber) {
            'OPERASIONAL' => ['OPERATION', 'OPERASIONAL', 'OPERATIONAL'],
            'HUMAN_RESOURCE' => ['HR', 'HUMAN_RESOURCE'],
            'FINANCE' => ['FINANCE'],
            'GENERAL_AFFAIR' => ['GA', 'GENERAL_AFFAIR'],
            'PURCHASING' => ['PURCHASING', 'PURCHASING_PROCUREMENT'],
            'BRAND' => ['BRAND'],
            'WAREHOUSE' => ['WAREHOUSE'],
            default => [],
        };
    }
}
