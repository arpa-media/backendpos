<?php

namespace App\Support;

/** C02 read contract. Do not use to reprice sales or mutate paid evidence. */
final class CanonicalPaymentC02
{
    private const CASH_NAMES = ['CASH', 'TUNAI', 'UANG TUNAI', 'TUNAI OUTLET'];

    public static function type(?string $snapshot, ?string $master, ?string $name): string
    {
        $type = strtoupper(trim((string) $snapshot));
        if ($type === '') $type = strtoupper(trim((string) $master));
        if ($type === 'TUNAI') return 'CASH';
        if ($type !== '') return $type;
        return in_array(strtoupper(trim((string) $name)), self::CASH_NAMES, true) ? 'CASH' : '';
    }

    /** Preserve existing display/mapping names (master first), never infer cash from a substring. */
    public static function name(object $sale, ?object $payment = null): string
    {
        foreach ([$payment?->paymentMethod?->name ?? null, $payment?->payment_method_name ?? null, $sale->payment_method_name ?? null] as $candidate) {
            if (trim((string) $candidate) !== '') return trim((string) $candidate);
        }
        return '-';
    }

    private static function rows(object $sale, ?object $payment): array
    {
        $rows = $sale->payments ?? [];
        $rows = is_iterable($rows) ? (is_array($rows) ? array_values($rows) : iterator_to_array($rows, false)) : [];
        if ($rows === [] && $payment !== null) $rows = [$payment];
        return $rows;
    }

    /** A sale-level snapshot is authoritative only for a single payment row.
     * Historical split tenders have no per-row type snapshot; use row master, audit ambiguity.
     */
    public static function rowType(object $sale, ?object $payment = null): string
    {
        $single = $payment === null || count(self::rows($sale, $payment)) === 1;
        return self::type($single ? ($sale->payment_method_type ?? null) : null,
            $payment?->paymentMethod?->type ?? null, $single ? self::name($sale, $payment) : ($payment?->paymentMethod?->name ?? $payment?->payment_method_name ?? null));
    }

    public static function amount(object $sale, ?object $payment = null): int
    {
        // Historical no-row fallback is sales.grand_total, not cash tender; audit missing evidence.
        if ($payment === null) return max(0, (int) ($sale->grand_total ?? 0));
        $amount = max(0, (int) ($payment->amount ?? 0));
        if (self::rowType($sale, $payment) !== 'CASH') return $amount;
        $change = max(0, (int) ($sale->change_total ?? 0));
        // Allocate change once across cash rows in stable ULID order; no double subtraction.
        foreach (self::rows($sale, $payment) as $other) {
            if (strcasecmp((string) ($other->id ?? ''), (string) ($payment->id ?? '')) < 0 && self::rowType($sale, $other) === 'CASH') {
                $change = max(0, $change - max(0, (int) ($other->amount ?? 0)));
            }
        }
        return max(0, $amount - $change);
    }

    // SQL fragments only accept trusted identifier aliases, never request data.
    private static function alias(string $alias): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $alias)) throw new \InvalidArgumentException('Invalid SQL alias');
        return $alias;
    }

    public static function typeSql(string $snapshot, string $master, string $name): string
    {
        // Arguments are internal SQL expressions, not user inputs.
        $t = "UPPER(COALESCE(NULLIF(TRIM($snapshot), ''), NULLIF(TRIM($master), ''), ''))";
        return "(CASE WHEN $t = 'TUNAI' THEN 'CASH' WHEN $t <> '' THEN $t WHEN UPPER(TRIM(COALESCE($name, ''))) IN ('CASH','TUNAI','UANG TUNAI','TUNAI OUTLET') THEN 'CASH' ELSE '' END)";
    }

    public static function nameSql(string $s = 's', string $pm = 'pm'): string
    {
        self::alias($s); self::alias($pm);
        return "COALESCE(NULLIF(TRIM($pm.name), ''), NULLIF(TRIM($s.payment_method_name), ''), '-')";
    }

    public static function fallbackTypeSql(string $s = 's'): string
    {
        self::alias($s);
        return self::typeSql("$s.payment_method_type", "''", "$s.payment_method_name");
    }

    public static function rowTypeSql(string $s = 's', string $sp = 'sp', string $pm = 'pm'): string
    {
        self::alias($s); self::alias($sp); self::alias($pm);
        $single = "NOT EXISTS (SELECT 1 FROM sale_payments c02_other WHERE c02_other.sale_id = $sp.sale_id AND c02_other.id <> $sp.id)";
        $snapshot = "(CASE WHEN $sp.id IS NULL OR $single THEN $s.payment_method_type ELSE '' END)";
        $name = "(CASE WHEN $sp.id IS NULL OR $single THEN ".self::nameSql($s,$pm)." ELSE $pm.name END)";
        return self::typeSql($snapshot, "$pm.type", $name);
    }

    public static function amountSql(string $s = 's', string $sp = 'sp', string $pm = 'pm'): string
    {
        $type = self::rowTypeSql($s, $sp, $pm);
        $priorType = self::rowTypeSql($s, 'c02_prev', 'c02_pm');
        $prior = "COALESCE((SELECT SUM(GREATEST(COALESCE(c02_prev.amount, 0), 0)) FROM sale_payments c02_prev LEFT JOIN payment_methods c02_pm ON c02_pm.id = c02_prev.payment_method_id WHERE c02_prev.sale_id = $sp.sale_id AND c02_prev.id < $sp.id AND $priorType = 'CASH'), 0)";
        $amount = "GREATEST(COALESCE($sp.amount, 0), 0)";
        $change = "GREATEST(COALESCE($s.change_total, 0), 0)";
        return "(CASE WHEN $sp.id IS NULL THEN GREATEST(COALESCE($s.grand_total, 0), 0) WHEN $type = 'CASH' THEN GREATEST($amount - GREATEST($change - $prior, 0), 0) ELSE $amount END)";
    }

    public static function saleTotalSql(string $s = 's'): string
    {
        self::alias($s);
        $amount = self::amountSql($s, 'c02_pay', 'c02_master');
        return "COALESCE((SELECT SUM($amount) FROM sale_payments c02_pay LEFT JOIN payment_methods c02_master ON c02_master.id = c02_pay.payment_method_id WHERE c02_pay.sale_id = $s.id), GREATEST(COALESCE($s.grand_total, 0), 0))";
    }

    public static function cashAmountSql(string $s = 's', string $sp = 'sp', string $pm = 'pm'): string
    {
        return '(CASE WHEN '.self::rowTypeSql($s,$sp,$pm)." = 'CASH' THEN ".self::amountSql($s,$sp,$pm).' ELSE 0 END)';
    }
}
