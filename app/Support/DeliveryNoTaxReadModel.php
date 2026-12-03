<?php

namespace App\Support;

use App\Support\PaymentMethodTypes;
use App\Support\SaleRounding;
use App\Support\SalesChannels;

final class DeliveryNoTaxReadModel
{
    public static function isDeliveryChannel(?string $channel): bool
    {
        return strtoupper(trim((string) $channel)) === SalesChannels::DELIVERY;
    }

    public static function normalizeSaleArray(array $sale): array
    {
        if (!self::isDeliveryChannel($sale['channel'] ?? null)) {
            return $sale;
        }

        // V17-HF04: A canonical paid DELIVERY sale is immutable financial evidence.
        // In particular, V3 online suffix-500 pricing can intentionally have a
        // non-thousand grand_total or a rounding delta different from the legacy
        // 1000-base rounding. Never re-price an internally consistent persisted
        // snapshot in report/read-only paths.
        if (self::hasCanonicalDeliveryTotals($sale)) {
            $sale['tax_id'] = null;
            $sale['tax_name'] = (string) ($sale['tax_name'] ?? $sale['tax_name_snapshot'] ?? 'Tax');
            $sale['tax_name_snapshot'] = $sale['tax_name'];
            $sale['tax_percent'] = 0;
            $sale['tax_percent_snapshot'] = 0;
            $sale['tax_total'] = 0;
            $sale['total_before_rounding'] = max(0, (int) $sale['grand_total'] - (int) $sale['rounding_total']);

            return $sale;
        }

        // Compatibility for older non-canonical DELIVERY records which need the
        // existing no-tax normalization. No database writes occur in this model.
        $subtotal = max(0, (int) ($sale['subtotal'] ?? 0));
        $discountTotal = max(0, (int) ($sale['discount_total'] ?? $sale['discount_amount'] ?? 0));
        $serviceChargeTotal = max(0, (int) ($sale['service_charge_total'] ?? 0));

        $beforeRounding = max(0, $subtotal - $discountTotal) + $serviceChargeTotal;
        $roundingSnapshot = SaleRounding::apply($beforeRounding);
        $roundingTotal = (int) ($roundingSnapshot['rounding_total'] ?? 0);
        $grandTotal = (int) ($roundingSnapshot['after_rounding'] ?? 0);

        $oldPaidTotal = max(0, (int) ($sale['paid_total'] ?? 0));
        $oldGrandTotal = max(0, (int) ($sale['grand_total'] ?? 0));
        $paymentMethodType = strtoupper(trim((string) ($sale['payment_method_type'] ?? '')));
        $syncPaymentAmount = $paymentMethodType !== PaymentMethodTypes::CASH || $oldPaidTotal === $oldGrandTotal;

        $paidTotal = $syncPaymentAmount ? $grandTotal : $oldPaidTotal;
        $changeTotal = $syncPaymentAmount ? 0 : max(0, $paidTotal - $grandTotal);

        $sale['tax_id'] = null;
        $sale['tax_name'] = (string) ($sale['tax_name'] ?? $sale['tax_name_snapshot'] ?? 'Tax');
        $sale['tax_name_snapshot'] = $sale['tax_name'];
        $sale['tax_percent'] = 0;
        $sale['tax_percent_snapshot'] = 0;
        $sale['tax_total'] = 0;
        $sale['service_charge_total'] = $serviceChargeTotal;
        $sale['rounding_total'] = $roundingTotal;
        $sale['total_before_rounding'] = max(0, $grandTotal - $roundingTotal);
        $sale['grand_total'] = $grandTotal;
        $sale['paid_total'] = $paidTotal;
        $sale['change_total'] = $changeTotal;

        return $sale;
    }

    /**
     * Detect a complete persisted no-tax ledger without relying on a V3 version
     * column (the current sales schema does not persist pricing_rule_version).
     * A partial or inconsistent snapshot still follows the legacy read policy.
     */
    private static function hasCanonicalDeliveryTotals(array $sale): bool
    {
        foreach (['subtotal', 'grand_total', 'rounding_total', 'tax_total'] as $field) {
            if (!array_key_exists($field, $sale) || !is_numeric($sale[$field])) {
                return false;
            }
        }
        if ((int) $sale['tax_total'] !== 0) {
            return false;
        }

        $subtotal = max(0, (int) $sale['subtotal']);
        $discount = max(0, (int) ($sale['discount_total'] ?? $sale['discount_amount'] ?? 0));
        $serviceCharge = max(0, (int) ($sale['service_charge_total'] ?? 0));
        $beforeRounding = max(0, $subtotal - $discount) + $serviceCharge;

        return (int) $sale['grand_total'] === max(0, $beforeRounding + (int) $sale['rounding_total']);
    }

    private static function sqlHasCanonicalDeliveryTotals(string $alias): string
    {
        $base = self::sqlDeliveryBaseAmount($alias);
        return '(' . $alias . '.grand_total IS NOT NULL'
            . ' AND ' . $alias . '.rounding_total IS NOT NULL'
            . ' AND ' . $alias . '.tax_total = 0'
            . ' AND ' . $alias . '.grand_total = GREATEST(' . $base
            . ' + ' . $alias . '.rounding_total, 0))';
    }

    public static function sqlTaxTotal(string $alias = 's'): string
    {
        return 'CASE WHEN ' . self::sqlIsDelivery($alias) . ' THEN 0 ELSE COALESCE(' . $alias . '.tax_total, 0) END';
    }

    public static function sqlTaxPercent(string $alias = 's'): string
    {
        return 'CASE WHEN ' . self::sqlIsDelivery($alias) . ' THEN 0 ELSE COALESCE(' . $alias . '.tax_percent_snapshot, 0) END';
    }

    public static function sqlTaxName(string $alias = 's'): string
    {
        return "CASE WHEN " . self::sqlIsDelivery($alias) . " THEN 'Tax' ELSE COALESCE(" . $alias . ".tax_name_snapshot, 'Tax') END";
    }

    public static function sqlRoundingTotal(string $alias = 's'): string
    {
        return 'CASE WHEN ' . self::sqlIsDelivery($alias)
            . ' THEN CASE WHEN ' . self::sqlHasCanonicalDeliveryTotals($alias)
            . ' THEN COALESCE(' . $alias . '.rounding_total, 0)'
            . ' ELSE ' . self::sqlDeliveryRoundingTotal($alias) . ' END'
            . ' ELSE COALESCE(' . $alias . '.rounding_total, 0) END';
    }

    public static function sqlGrandTotal(string $alias = 's'): string
    {
        return 'CASE WHEN ' . self::sqlIsDelivery($alias)
            . ' THEN CASE WHEN ' . self::sqlHasCanonicalDeliveryTotals($alias)
            . ' THEN COALESCE(' . $alias . '.grand_total, 0)'
            . ' ELSE ' . self::sqlDeliveryGrandTotal($alias) . ' END'
            . ' ELSE COALESCE(' . $alias . '.grand_total, 0) END';
    }

    public static function sqlNetSales(string $alias = 's'): string
    {
        return 'GREATEST(COALESCE(' . $alias . '.subtotal, 0) - COALESCE(' . $alias . '.discount_total, 0), 0)';
    }

    private static function sqlIsDelivery(string $alias): string
    {
        return "UPPER(COALESCE(" . $alias . ".channel, '')) = '" . SalesChannels::DELIVERY . "'";
    }

    private static function sqlDeliveryBaseAmount(string $alias): string
    {
        return '(' . self::sqlNetSales($alias) . ' + COALESCE(' . $alias . '.service_charge_total, 0))';
    }

    private static function sqlDeliveryRoundingTotal(string $alias): string
    {
        $base = self::sqlDeliveryBaseAmount($alias);
        $remainder = 'MOD(' . $base . ', ' . SaleRounding::BASE . ')';
        $half = (int) ceil(SaleRounding::BASE / 2);

        return '(CASE '
            . 'WHEN ' . $remainder . ' = 0 THEN 0 '
            . 'WHEN ' . $remainder . ' >= ' . $half . ' THEN ' . SaleRounding::BASE . ' - ' . $remainder . ' '
            . 'ELSE -1 * ' . $remainder . ' '
            . 'END)';
    }

    private static function sqlDeliveryGrandTotal(string $alias): string
    {
        $base = self::sqlDeliveryBaseAmount($alias);
        $rounding = self::sqlDeliveryRoundingTotal($alias);

        return 'GREATEST(' . $base . ' + ' . $rounding . ', 0)';
    }
}
