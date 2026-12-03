<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/** Integer-only V4. Existing V1-V3 receipts and queues never enter this contract. */
final class PosPricingV4
{
    private const MAX = 9999999999;
    private static function fail(string $field): never
    {
        throw ValidationException::withMessages([$field => ['V4 pricing snapshot mismatch; original paid snapshot must be preserved.']]);
    }
    private static function integer(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && preg_match('/^-?(?:0|[1-9][0-9]*)$/D', $value) && strlen($value) <= 12);
    }
    private static function exact(array $row, string $key, int $expected, string $prefix): void
    {
        if (!self::integer($row[$key] ?? null) || (int) $row[$key] !== $expected) self::fail($prefix.$key);
    }
    public static function requested(array $payload): bool
    {
        $s = $payload['offline_snapshot'] ?? [];
        return (int) ($payload['pricing_rule_version'] ?? 0) === 4
            || (int) ($s['pricing_rule_version'] ?? 0) === 4
            || array_key_exists('pricing_v4', is_array($s) ? $s : [])
            || ($payload['pricing_rule_kind'] ?? '') === 'FINAL_ROUNDING';
    }
    public static function calculate(string $channel, int $subtotal, int $discountable, int $discount, int $percent): ?array
    {
        if (!in_array($channel, ['DINE_IN', 'TAKEAWAY', 'MIXED', 'DELIVERY'], true)
            || $discount < 0 || $discount > $discountable || $discountable > $subtotal
            || $subtotal > self::MAX || $percent < 0 || $percent > 100) return null;
        $percent = $channel === 'DELIVERY' ? 0 : $percent;
        $tax = intdiv(($discountable - $discount) * $percent, 100);
        $before = $subtotal - $discount + $tax;
        $base = $channel === 'DELIVERY' ? 500 : 1000;
        $total = $before === 0 ? 0 : max($base, intdiv($before + intdiv($base, 2), $base) * $base);
        if ($before > self::MAX || $total > self::MAX) return null;
        return ['version'=>4, 'kind'=>'FINAL_ROUNDING', 'channel'=>$channel, 'base'=>$base,
            'subtotal'=>$subtotal, 'discountable_subtotal'=>$discountable, 'discount_amount'=>$discount,
            'tax_percent'=>$percent, 'tax_total'=>$tax, 'before_rounding'=>$before,
            'rounding_total'=>$total-$before, 'grand_total'=>$total];
    }
    /** Called before ANY rescue/live-price lookup. Missing paid fields must not be synthesized. */
    public static function assertEnvelope(array $payload): void
    {
        $s = $payload['offline_snapshot'] ?? [];
        $v = $s['pricing_v4'] ?? null;
        if (!is_array($s) || !is_array($v) || ($payload['pricing_rule_kind'] ?? '') !== 'FINAL_ROUNDING'
            || ($v['kind'] ?? '') !== 'FINAL_ROUNDING' || array_key_exists('pricing_v2',$s) || array_key_exists('pricing_v3',$s)
            || trim((string) ($payload['client_sync_id'] ?? '')) === '') self::fail('pricing_rule_version');
        self::exact($payload,'pricing_rule_version',4,'');
        self::exact($s,'pricing_rule_version',4,'offline_snapshot.');
        self::exact($v,'version',4,'offline_snapshot.pricing_v4.');
        $items = $payload['items'] ?? [];
        if (!is_array($items) || count($items) < 1 || count($items) > 200) self::fail('items');
        foreach ($items as $idx=>$row) {
            foreach (['qty','unit_price_snapshot','line_total_snapshot'] as $field) {
                $value = $row[$field] ?? null;
                if (!self::integer($value) || (int) $value < 0 || (int) $value > self::MAX) self::fail("items.$idx.$field");
            }
            $qty = (int) $row['qty'];
            if ($qty < 1 || $qty > 999 || $qty * (int) $row['unit_price_snapshot'] !== (int) $row['line_total_snapshot']) self::fail("items.$idx.line_total_snapshot");
            if (!in_array($row['channel'] ?? '', ['DINE_IN','TAKEAWAY','DELIVERY'],true)) self::fail("items.$idx.channel");
        }
        if (!self::integer($s['tax_percent_snapshot'] ?? null) || (int) $s['tax_percent_snapshot'] < 0 || (int) $s['tax_percent_snapshot'] > 100) self::fail('offline_snapshot.tax_percent_snapshot');
    }
    public static function verify(array $payload, string $channel, int $subtotal, int $discountable, int $discount, int $percent): array
    {
        self::assertEnvelope($payload);
        $s = $payload['offline_snapshot']; $v = $s['pricing_v4'];
        $expected = self::calculate($channel,$subtotal,$discountable,$discount,$percent);
        if ($expected === null || ($payload['channel'] ?? '') !== $channel || ($v['channel'] ?? '') !== $channel) self::fail('channel');
        foreach ($expected as $key=>$value) if (is_int($value)) self::exact($v,$key,$value,'offline_snapshot.pricing_v4.');
        foreach (['subtotal','discount_amount','tax_total','rounding_total','grand_total'] as $key) self::exact($s,$key,$expected[$key],'offline_snapshot.');
        self::exact($s,'tax_percent_snapshot',$expected['tax_percent'],'offline_snapshot.');
        self::exact($payload,'tax_percent',$expected['tax_percent'],'');
        return $expected;
    }
    public static function verifyPayment(array $payload, int $grand, string $methodType): void
    {
        $s = $payload['offline_snapshot']; $p = $payload['payment'] ?? [];
        $type = strtoupper(trim($methodType));
        foreach ([$s['payment_method_type'] ?? null,$p['payment_method_type_snapshot'] ?? null] as $snapshotType) {
            if ($snapshotType !== null && strtoupper(trim((string) $snapshotType)) !== $type) self::fail('payment.payment_method_type_snapshot');
        }
        $paid = $s['paid_total'] ?? null;
        if (!self::integer($paid) || (int) $paid < $grand || (int) $paid > self::MAX) self::fail('offline_snapshot.paid_total');
        if ($type !== 'CASH' && (int) $paid !== $grand) self::fail('offline_snapshot.paid_total');
        self::exact($p,'amount',(int) $paid,'payment.');
        self::exact($s,'change_total',(int) $paid - $grand,'offline_snapshot.');
    }
}
