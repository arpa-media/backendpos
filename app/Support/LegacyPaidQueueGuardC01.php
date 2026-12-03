<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

final class LegacyPaidQueueGuardC01
{
    private static function fail(string $field): never
    {
        throw ValidationException::withMessages([$field => ['C01: snapshot transaksi dibayar tidak lengkap atau bertentangan; pertahankan queue dan rekonsiliasi bukti struk.']]);
    }
    private static function money(mixed $value, string $field, bool $signed = false): int
    {
        if ((!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/D', $value))) || (!$signed && (int)$value < 0) || abs((float)$value) > 9999999999) self::fail($field);
        return (int)$value;
    }
    public static function applies(array $payload): bool
    {
        if (PosPricingV4::requested($payload)) return false;
        $s = $payload['offline_snapshot'] ?? [];
        if (!is_array($s)) return false;
        foreach (['grand_total','subtotal','paid_total','change_total','tax_total','discount_amount','rounding_total'] as $key) if (array_key_exists($key,$s)) return true;
        return false;
    }
    public static function requirePaidEvidence(array $payload): void
    {
        if (!PosPricingV4::requested($payload) && !self::applies($payload)) self::fail('offline_snapshot.grand_total');
    }
    public static function beforeRescue(array $payload): void
    {
        if (!self::applies($payload)) return;
        $s = $payload['offline_snapshot'];
        self::money($s['grand_total'] ?? null, 'offline_snapshot.grand_total');
        self::money($s['subtotal'] ?? null, 'offline_snapshot.subtotal');
        foreach ($payload['items'] ?? [] as $i => $row) {
            $unit = $row['unit_price_snapshot'] ?? null; $line = $row['line_total_snapshot'] ?? null;
            $qty = self::money($row['qty'] ?? null, "items.$i.qty");
            if ($qty < 1 || ($unit === null && $line === null)) self::fail("items.$i.unit_price_snapshot");
            if ($unit !== null) $unit = self::money($unit,"items.$i.unit_price_snapshot");
            if ($line !== null) $line = self::money($line,"items.$i.line_total_snapshot");
            if ($unit !== null && $line !== null && $unit*$qty !== $line) self::fail("items.$i.line_total_snapshot");
            if ($unit === null && $line % $qty !== 0) self::fail("items.$i.line_total_snapshot");
        }
    }
    public static function validate(array $payload, array $actual, string $type, int $inputPaid): ?array
    {
        if (!self::applies($payload)) return null;
        $s = $payload['offline_snapshot'];
        foreach (['subtotal','discount_amount','tax_total','rounding_total','grand_total'] as $key) {
            if (array_key_exists($key,$s) && $s[$key] !== null && self::money($s[$key],"offline_snapshot.$key",$key==='rounding_total') !== $actual[$key]) self::fail("offline_snapshot.$key");
        }
        $grand = $actual['grand_total'];
        $type = strtoupper(trim($type));
        if (!in_array($type,PaymentMethodTypes::ALL,true)) self::fail('offline_snapshot.payment_method_type');
        $other = strtoupper(trim((string)($payload['payment']['payment_method_type_snapshot'] ?? '')));
        if ($other !== '' && $other !== $type) self::fail('payment.payment_method_type_snapshot');
        $paid = isset($s['paid_total']) ? self::money($s['paid_total'],'offline_snapshot.paid_total') : $inputPaid;
        if ($paid !== $inputPaid || $paid < $grand || ($type !== PaymentMethodTypes::CASH && $paid !== $grand)) self::fail('payment.amount');
        $change = $type === PaymentMethodTypes::CASH ? $paid-$grand : 0;
        if (isset($s['change_total']) && self::money($s['change_total'],'offline_snapshot.change_total') !== $change) self::fail('offline_snapshot.change_total');
        return ['paid_total'=>$paid,'change_total'=>$change];
    }
}
