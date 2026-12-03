<?php

declare(strict_types=1);

namespace App\Support\PurchasingV2;

/**
 * I03 Access Matrix catalog. ALL capabilities are opt-in; catalog registration is
 * NOT a grant. I04 adds the actual launcher/route without changing these codes.
 */
final class FundRequestV2PermissionCatalog
{
    public const PORTAL_CODE = 'pur-v2-fund-requests';

    public const CHAMBERS = [
        'OPERASIONAL' => ['slug' => 'operasional', 'label' => 'Operasional'],
        'HUMAN_RESOURCE' => ['slug' => 'human-resource', 'label' => 'Human Resource'],
        'FINANCE' => ['slug' => 'finance', 'label' => 'Finance'],
        'GENERAL_AFFAIR' => ['slug' => 'general-affair', 'label' => 'General Affair'],
        'PURCHASING' => ['slug' => 'purchasing', 'label' => 'Purchasing & Procurement'],
        'BRAND' => ['slug' => 'brand', 'label' => 'Brand'],
        'EXECUTIVE' => ['slug' => 'executive', 'label' => 'Executive'],
        'WAREHOUSE' => ['slug' => 'warehouse', 'label' => 'Warehouse'],
    ];

    public const ACTION_CLASSES = [
        'SUBMIT' => 'requester',
        'REVISE_REQUEST' => 'requester',
        'EXECUTIVE_APPROVE' => 'executive',
        'EXECUTIVE_REJECT' => 'executive',
        'ROUTE_TO_GA' => 'executive',
        'ROUTE_TO_FINANCE' => 'executive',
        'GA_SUBMIT' => 'ga',
        'GA_RETURN' => 'ga',
        'REVIEWER_APPROVE' => 'reviewer',
        'REVIEWER_REJECT' => 'reviewer',
        'APPROVER_APPROVE' => 'approver',
        'APPROVER_REJECT' => 'approver',
        'REVIEWER_REWORK' => 'reviewer',
        'RECORD_RELEASE' => 'release', // ERP_RA_V1_I08_INDEPENDENT_ACTION: NOT an approval permission
        'REALIZATION_SUBMIT' => 'executor',
        'CLASSIFY_EQUAL' => 'reviewer',
        'CLASSIFY_SHORTFALL' => 'reviewer',
        'CLASSIFY_SURPLUS' => 'reviewer',
        'REQUEST_TAX_DOCUMENTS' => 'reviewer',
        'SHORTFALL_RELEASE' => 'reviewer',
        'I10_BANK_VERIFY' => 'reviewer', // ERP_PD_FLOW_V2_I10_SOD_EVENT: reviewers may not approve same request
        'SHORTFALL_REJECT' => 'approver',
        'REALIZATION_CONFIRM' => 'executor',
        'APPROVE_RETURN' => 'approver',
        'RETURN_REJECT' => 'approver',
        'VERIFY_RETURN' => 'reviewer',
        'RETURN_CORRECTION' => 'reviewer',
        'DOCUMENTS_SUPPLIED' => 'executor',
        'I12_ACCEPTANCE_COMPLETE' => 'reviewer', // ERP_PD_FLOW_V2_I12_MATRIX_CLASS
        'FINAL_REVIEWER_APPROVE' => 'reviewer',
        'FINAL_REVIEWER_RETURN' => 'reviewer',
        'RESUBMIT_REALIZATION' => 'executor',
        'FINAL_APPROVER_APPROVE' => 'approver',
        'FINAL_APPROVER_REJECT' => 'approver',
        // Only I14's system settlement bridge may transition SETTLE. No human grant.
        'SETTLE' => 'system',
    ];

    /**
     * @return array<string, array{code:string, name:string, path:string,
     *     permission_view:string, permission_create:?string, permission_update:?string,
     *     permission_delete:?string, sort_order:int}>
     */
    public static function menus(): array
    {
        $result = [];
        $order = 100;
        foreach (self::CHAMBERS as $chamber => $info) {
            $slug = $info['slug'];
            $prefix = 'purchasing_v2.request.' . str_replace('-', '_', $slug);
            $result['pur-v2-request-' . $slug] = [
                'code' => 'pur-v2-request-' . $slug,
                'name' => 'Pengajuan Dana · ' . $info['label'],
                // Not yet registered as a route; I04 will introduce the Vue launcher.
                'path' => $chamber === 'WAREHOUSE' ? '/warehouse/fund-requests/warehouse' : '/backoffice/purchasing-v2/' . $slug,
                'permission_view' => $prefix . '.view',
                'permission_create' => $prefix . '.create',
                'permission_update' => null,
                'permission_delete' => null,
                'sort_order' => $order,
            ];
            $order += 10;
        }
        foreach ([
            'executive' => ['Executive per Chamber (sesuai Level)', 'purchasing_v2.approval.executive'],
            'ga' => ['General Affair', 'purchasing_v2.approval.ga'],
            'finance-reviewer' => ['Finance Reviewer', 'purchasing_v2.approval.finance_reviewer'],
            'finance-approver' => ['Finance Approver', 'purchasing_v2.approval.finance_approver'],
            'admin-override' => ['Administrator Default Override', 'purchasing_v2.approval.admin_override'],
        ] as $slug => [$label, $permissionPrefix]) {
            $result['pur-v2-approval-' . $slug] = [
                'code' => 'pur-v2-approval-' . $slug,
                'name' => 'Persetujuan Dana · ' . $label,
                'path' => '/backoffice/purchasing-v2/approvals/' . $slug,
                'permission_view' => $permissionPrefix . '.view',
                'permission_create' => null,
                'permission_update' => $permissionPrefix . '.process',
                'permission_delete' => null,
                'sort_order' => $order,
            ];
            $order += 10;
        }
        // ERP_RA_V1_I08_ACTION_MATRIX: one explicit action permission for both Finance levels.
        // This is a policy entitlement row, not a second transfer page or auto-grant.
        $result['pur-v2-finance-transfer-release'] = [
            'code' => 'pur-v2-finance-transfer-release',
            'name' => 'Transfer Dana PO / ADVANCE · Finance',
            'path' => '/purchasing/order-management?tab=purchase-order',
            'permission_view' => 'purchasing_v2.finance.release.view',
            'permission_create' => null,
            'permission_update' => 'purchasing_v2.finance.release.process',
            'permission_delete' => null,
            'sort_order' => $order + 5,
        ];
        // ERP V6 I04: independent opt-in entitlement. Never auto-grant to EXECUTIVE.
        $result['pur-v2-approval-executive-cross-chamber'] = [
            'code' => 'pur-v2-approval-executive-cross-chamber',
            'name' => 'Executive Persetujuan · Lintas Chamber (Override)',
            'path' => '/backoffice/purchasing-v2/approvals/executive?entry=executive-overview',
            'permission_view' => 'purchasing_v2.approval.executive_cross_chamber.view',
            'permission_create' => null,
            'permission_update' => 'purchasing_v2.approval.executive_cross_chamber.process',
            'permission_delete' => null,
            'sort_order' => $order + 10,
        ];
        return $result;
    }

    /** @return list<string> */
    public static function permissions(): array
    {
        $all = [];
        foreach (self::menus() as $menu) {
            foreach (['permission_view', 'permission_create', 'permission_update', 'permission_delete'] as $key) {
                if ($menu[$key] !== null) {
                    $all[] = $menu[$key];
                }
            }
        }
        return array_values(array_unique($all));
    }

    /** @return string|null */
    public static function actionClass(string $action): ?string
    {
        return self::ACTION_CLASSES[strtoupper(trim($action))] ?? null;
    }

    public static function requestPermission(string $chamber, string $verb): ?string
    {
        $entry = self::CHAMBERS[$chamber] ?? null;
        if ($entry === null || !in_array($verb, ['view', 'create'], true)) {
            return null;
        }
        return 'purchasing_v2.request.' . str_replace('-', '_', $entry['slug']) . '.' . $verb;
    }

    public static function approvalPermission(string $actorClass): ?string
    {
        $suffix = [
            'executive' => 'executive',
            'ga' => 'ga',
            'reviewer' => 'finance_reviewer',
            'approver' => 'finance_approver',
            'admin_override' => 'admin_override',
        ][$actorClass] ?? null;
        return $suffix === null ? null : 'purchasing_v2.approval.' . $suffix . '.process';
    }
}
