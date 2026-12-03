<?php

declare(strict_types=1);

namespace App\Support\PurchasingV2;

/** Pure read-only release audit rules. Never calculates/changes journal entries. */
final class I19ReadinessRules
{
    public const MIGRATIONS = [
        '2026_10_31_180000_create_purchasing_v2_workflow_sidecar',
        '2026_10_31_190000_create_purchasing_v2_access_catalog',
        '2026_10_31_200000_create_purchasing_v2_request_attachments',
        '2026_10_31_210000_create_purchasing_v2_finance_reviews',
        '2026_10_31_220000_create_purchasing_v2_purchase_orders',
        '2026_10_31_230000_create_purchasing_v2_disbursements',
        '2026_10_31_231000_create_purchasing_v2_realizations',
        '2026_10_31_232500_create_purchasing_v2_shortfalls',
        '2026_10_31_233500_create_purchasing_v2_surplus_returns',
        '2026_10_31_234500_create_purchasing_v2_tax_reviews',
        '2026_10_31_235500_create_purchasing_v2_final_settlement',
        '2026_11_01_000500_create_purchasing_v2_ga_delegations',
        '2026_11_01_001500_create_purchasing_v2_reimbursements',
    ];

    public const TABLE_COLUMNS = [
        'pur_v2_requests' => ['id','mode','category_code','status','lock_version','requester_user_id','company_code','source_chamber'],
        'pur_v2_request_items' => ['request_id','line_no','qty','estimated_total'],
        'pur_v2_request_events' => ['request_id','sequence_no','to_status','idempotency_key'],
        'pur_v2_approval_tasks' => ['request_id','step_code','status','assigned_role'],
        'pur_v2_request_attachments' => ['request_id','storage_path'],
        'pur_v2_finance_reviews' => ['request_id'],
        'pur_v2_purchase_orders' => ['request_id','estimated_total','company_code'],
        'pur_v2_ap_liabilities' => ['request_id','purchase_order_id','provisional_amount','gl_posting_status'],
        'pur_v2_disbursements' => ['request_id','purchase_order_id','amount','company_code'],
        'pur_v2_realizations' => ['request_id','actual_total','classification','released_amount','company_code'],
        'pur_v2_realization_lines' => ['realization_id','request_item_id','actual_amount'],
        'pur_v2_realization_documents' => ['realization_id','document_type'],
        'pur_v2_shortfalls' => ['request_id','shortfall_amount','status'],
        'pur_v2_surplus_returns' => ['request_id','surplus_amount','status'],
        'pur_v2_surplus_return_proofs' => ['surplus_return_id','claimed_amount'],
        'pur_v2_surplus_reference_claims' => ['surplus_return_id','bank_transfer_reference'],
        'pur_v2_tax_reviews' => ['request_id','status'],
        'pur_v2_tax_documents' => ['tax_review_id','document_type','review_round'],
        'pur_v2_tax_approval_decisions' => ['tax_review_id','approval_task_id','decision'],
        'pur_v2_final_reviews' => ['request_id','status'],
        'pur_v2_goods_receipts' => ['request_id','purchase_order_id','actual_total','company_code'],
        'pur_v2_finance_settlements' => ['request_id','goods_receipt_id','status','actual_amount'],
        'pur_v2_settlement_legs' => ['settlement_id','source_key'],
        'pur_v2_ga_reviews' => ['request_id'],
        'pur_v2_reimbursements' => ['request_id','total_paid','claim_revision'],
        'pur_v2_reimbursement_lines' => ['request_id','paid_total'],
        'pur_v2_reimbursement_documents' => ['request_id','kind','claim_revision'],
        'pur_v2_reimbursement_payouts' => ['request_id','amount','bank_reference','gl_status'],
    ];

    /** Required uniqueness guards; checked against LIVE information_schema, not only migration filenames. */
    public const UNIQUE_COLUMNS = [
        'pur_v2_requests' => [['id']],
        'pur_v2_request_events' => [['request_id','sequence_no'],['request_id','idempotency_key']],
        'pur_v2_request_items' => [['request_id','line_no']],
        'pur_v2_purchase_orders' => [['request_id']],
        'pur_v2_ap_liabilities' => [['request_id'],['purchase_order_id'],['source_key']],
        'pur_v2_disbursements' => [['request_id'],['purchase_order_id'],['company_code','funding_treasury_account_id','bank_transfer_reference']],
        'pur_v2_realizations' => [['request_id']],
        'pur_v2_goods_receipts' => [['request_id']],
        'pur_v2_finance_settlements' => [['request_id']],
        'pur_v2_reimbursement_payouts' => [['request_id'],['company_code','treasury_account_id','bank_reference']],
        'pur_v2_reimbursement_lines' => [['request_id','line_no']],
    ];

    /** Normalize a non-negative DECIMAL(...,2) without floats or 64-bit integer overflow. */
    public static function money(?string $raw): ?string
    {
        if ($raw === null || !preg_match('/^\+?([0-9]{1,20})(?:\.([0-9]{1,2}))?$/D', trim($raw), $m)) return null;
        $integer = ltrim($m[1], '0');
        $integer = $integer === '' ? '0' : $integer;
        return $integer.'.'.str_pad($m[2] ?? '', 2, '0');
    }

    /** Pure invariant checker with a bounded, redacted record snapshot. */
    public static function evaluate(array $doc, array $facts): array
    {
        $issues = [];
        $mode = strtoupper((string)($doc['mode'] ?? ''));
        $status = strtoupper((string)($doc['status'] ?? ''));
        $version = (int)($doc['lock_version'] ?? 0);
        $last = $facts['last_event'] ?? null;
        if ($version > 0 && $last === null) $issues[] = 'EVENT_MISSING_FOR_VERSION';
        if ($last !== null) {
            if ((int)$last['sequence_no'] !== $version) $issues[] = 'EVENT_SEQUENCE_DRIFT';
            if (strtoupper((string)$last['to_status']) !== $status) $issues[] = 'EVENT_STATUS_DRIFT';
        }
        if ($mode === 'REIMBURSE') {
            if (empty($facts['reimbursement'])) $issues[] = 'REIMBURSE_HEADER_MISSING';
            foreach (['po','ap','release','realization','gr','settlement'] as $key) {
                if (!empty($facts[$key])) $issues[] = 'REIMBURSE_CROSS_FLOW_'.$key;
            }
            if ($status === 'PAID' && empty($facts['payout'])) $issues[] = 'REIMBURSE_PAID_WITHOUT_PAYOUT';
            if (!empty($facts['payout']) && !empty($facts['reimbursement'])) {
                $x = self::money((string)($facts['payout']['amount'] ?? ''));
                $y = self::money((string)($facts['reimbursement']['total_paid'] ?? ''));
                if ($x === null || $y === null || $x !== $y) $issues[] = 'REIMBURSE_PAYOUT_AMOUNT_MISMATCH';
            }
            return array_values(array_unique($issues));
        }
        if ($mode !== 'PENGAJUAN') { $issues[] = 'UNKNOWN_REQUEST_MODE'; return $issues; }
        $poRequired = ['PO_ISSUED','FUNDS_RELEASED','REALIZATION_SUBMITTED','SHORTFALL_APPROVAL','SHORTFALL_RELEASED',
            'SURPLUS_RETURN_PENDING','SURPLUS_RETURN_VERIFICATION','FINAL_REVIEW','FINAL_APPROVAL',
            'GR_COMPLETED','SETTLED','REALIZATION_CORRECTION_REQUIRED'];
        $releaseRequired = array_slice($poRequired, 1);
        $realRequired = array_slice($poRequired, 2);
        if (in_array($status,$poRequired,true) && empty($facts['po'])) $issues[] = 'PO_REQUIRED_BY_STATUS';
        if (in_array($status,$releaseRequired,true) && empty($facts['release'])) $issues[] = 'RELEASE_REQUIRED_BY_STATUS';
        if (in_array($status,$realRequired,true) && empty($facts['realization'])) $issues[] = 'REALIZATION_REQUIRED_BY_STATUS';
        if (!empty($facts['po']) && empty($facts['ap'])) $issues[] = 'PO_WITHOUT_PROVISIONAL_AP';
        if (!empty($facts['po']) && !empty($facts['ap'])) {
            $a = self::money((string)($facts['po']['estimated_total'] ?? ''));
            $b = self::money((string)($facts['ap']['provisional_amount'] ?? ''));
            if ($a === null || $a !== $b) $issues[] = 'PO_AP_AMOUNT_MISMATCH';
        }
        if (!empty($facts['po']) && !empty($facts['release'])) {
            $a = self::money((string)($facts['po']['estimated_total'] ?? ''));
            $b = self::money((string)($facts['release']['amount'] ?? ''));
            if ($a === null || $a !== $b) $issues[] = 'PO_RELEASE_AMOUNT_MISMATCH';
        }
        foreach (['po','ap','release','realization','gr'] as $key) {
            if (!empty($facts[$key]) && isset($facts[$key]['company_code'])
                && (string)$facts[$key]['company_code'] !== (string)($doc['company_code'] ?? '')) {
                $issues[] = 'CROSS_COMPANY_'.$key;
            }
        }
        if (!empty($facts['realization'])) {
            $class = strtoupper((string)($facts['realization']['classification'] ?? ''));
            if (!in_array($class,['KURANG','LEBIH','SESUAI'],true)) $issues[] = 'REALIZATION_UNKNOWN_CLASSIFICATION';
        }
        if (in_array($status,['GR_COMPLETED','SETTLED'],true)) {
            if (empty($facts['gr'])) $issues[] = 'GR_REQUIRED_BY_STATUS';
            if (empty($facts['settlement'])) $issues[] = 'SETTLEMENT_REQUIRED_BY_STATUS';
            if (empty($facts['final_review']) || ($facts['final_review']['status'] ?? '') !== 'APPROVED') $issues[] = 'FINAL_APPROVAL_EVIDENCE_MISSING';
            if (empty($facts['tax_review']) || ($facts['tax_review']['status'] ?? '') !== 'APPROVED') $issues[] = 'TAX_APPROVAL_EVIDENCE_MISSING';
        }
        if ($status === 'SETTLED' && !empty($facts['settlement']) && (string)$facts['settlement']['status'] !== 'POSTED') {
            $issues[] = 'SETTLED_WITHOUT_POSTED_SETTLEMENT';
        }
        if ($status === 'SETTLED' && !empty($facts['ap']) && (string)($facts['ap']['status'] ?? '') !== 'ADVANCE_CLOSED') {
            $issues[] = 'SETTLED_AP_NOT_CLOSED';
        }
        if (!empty($facts['gr']) && !empty($facts['realization'])) {
            $a = self::money((string)($facts['gr']['actual_total'] ?? ''));
            $b = self::money((string)($facts['realization']['actual_total'] ?? ''));
            if ($a === null || $a !== $b) $issues[] = 'GR_REALIZATION_AMOUNT_MISMATCH';
        }
        if (!empty($facts['payout']) || !empty($facts['reimbursement'])) $issues[] = 'FUND_REQUEST_CROSS_FLOW_REIMBURSE';
        return array_values(array_unique($issues));
    }

    public static function uniqueIndexMatches(array $actualOrderedColumns, array $wantedColumns): bool
    {
        return $actualOrderedColumns === $wantedColumns;
    }
}
