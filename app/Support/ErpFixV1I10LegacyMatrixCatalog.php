<?php

declare(strict_types=1);

namespace App\Support;

/**
 * I10-HF01 catalog metadata ONLY. This code never creates entitlements.
 * Policy-only rows use Edit as the action grant; View/Create/Delete are never
 * used and the reserved path must never be treated as a navigable card.
 */
final class ErpFixV1I10LegacyMatrixCatalog
{
    public const PATH_PREFIX = '/__matrix_policy/erp-fix-v1-i10/';
    public const RETIRED_V17_PERMISSION = 'v17.chamber_approval.approve';
    public const RETIRED_V17_MENU_CODE = 'v17-chamber-approval';

    /** V17 was deliberately deactivated by the ERP V7 I09 retirement migration. */
    public static function retiredPermissions(): array
    {
        return [self::RETIRED_V17_PERMISSION];
    }

    /** @return array<string,array{portal:string,label:string}> */
    public static function permissions(): array
    {
        return [
            'purchasing.fund_request.approve_ceo' => ['portal' => 'purchasing', 'label' => 'Fund Request Legacy · CEO Approval'],
            'purchasing.fund_request.approve_chamber' => ['portal' => 'purchasing', 'label' => 'Fund Request Legacy · Chamber Approval'],
            'purchasing.fund_request.approve_executive' => ['portal' => 'purchasing', 'label' => 'Fund Request Legacy · Executive Approval'],
            'purchasing.fund_request.approve_stock' => ['portal' => 'purchasing', 'label' => 'Fund Request Legacy · SPV Stock Approval'],
            'purchasing.fund_request.review_ga' => ['portal' => 'purchasing', 'label' => 'Fund Request Legacy · General Affair Review'],
            'purchasing.purchase_order.approve_finance_1' => ['portal' => 'purchasing', 'label' => 'Purchase Order · Finance Reviewer 1'],
            'purchasing.purchase_order.approve_finance_2' => ['portal' => 'purchasing', 'label' => 'Purchase Order · Finance Approver 2'],
            'purchasing.reimburse_order.approve_finance_1' => ['portal' => 'purchasing', 'label' => 'Reimburse Order · Finance Reviewer 1'],
            'purchasing.reimburse_order.approve_finance_2' => ['portal' => 'purchasing', 'label' => 'Reimburse Order · Finance Approver 2'],
            'purchasing.service_order.approve_finance_1' => ['portal' => 'purchasing', 'label' => 'Service Order · Finance Reviewer 1'],
            'purchasing.service_order.approve_finance_2' => ['portal' => 'purchasing', 'label' => 'Service Order · Finance Approver 2'],
            // NEVER resurrect v17-chamber-approval as a policy menu.
            // Its historical permission remains available for audit only.
            'warehouse.fulfillment.task.override' => ['portal' => 'warehouse', 'label' => 'Warehouse Fulfillment · Task Override'],
            'warehouse.procurement.purchase.override' => ['portal' => 'warehouse', 'label' => 'Warehouse Procurement · Buyer Override'],
            'warehouse.production.checker.override' => ['portal' => 'warehouse', 'label' => 'Warehouse Production · Checker Override'],
            'warehouse.stock_in.keeper.override' => ['portal' => 'warehouse', 'label' => 'Warehouse Stock In · Keeper Override'],
            'warehouse.transfer.checker.override' => ['portal' => 'warehouse', 'label' => 'Warehouse Transfer · Checker Override'],
        ];
    }

    /** @return array{code:string,name:string,path:string,portal_code:string,sort_order:int,permission_view:null,permission_create:null,permission_update:string,permission_delete:null,is_active:bool} */
    public static function row(string $permission, array $definition, int $sortOrder): array
    {
        $slug = str_replace(['.', '_'], '-', strtolower($permission));
        return [
            'code' => 'erpfix-i10-policy-'.$slug,
            'name' => 'Policy Only · '.$definition['label'],
            'path' => self::PATH_PREFIX.$slug,
            'portal_code' => $definition['portal'],
            'sort_order' => $sortOrder,
            'permission_view' => null,
            'permission_create' => null,
            'permission_update' => $permission,
            'permission_delete' => null,
            'is_active' => true,
        ];
    }

    public static function isPolicyPath(?string $path): bool
    {
        return str_starts_with(strtolower(trim((string) $path)), self::PATH_PREFIX);
    }
}
