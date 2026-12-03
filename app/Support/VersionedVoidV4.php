<?php
namespace App\Support;

use Illuminate\Validation\ValidationException;

/** Pure planning, no master lookups or payment side effects. Original channel stays locked. */
final class VersionedVoidV4
{
    public static function isV4($sale): bool { return (int) ($sale->pricing_rule_version ?? 0) === 4; }
    private static function fail(string $message): never {
        throw ValidationException::withMessages(['void_items' => [$message]]);
    }
    /** Exact half-up ratio without multiplying two amounts up to 10^10 (64-bit overflow). */
    public static function proportionalDiscount(int $discount, int $remaining, int $original): int
    {
        if ($original < 0 || $original > 9999999999 || $remaining < 0 || $remaining > $original || $discount < 0 || $discount > $original) self::fail('Invalid original paid discount basis.');
        if ($original === 0) return 0;
        $q = $r = 0;
        foreach (str_split(decbin($remaining)) as $bit) {
            $r = $r * 2 + ($bit === '1' ? $discount : 0);
            $q = $q * 2 + intdiv($r, $original);
            $r %= $original;
        }
        return $q + ($r * 2 >= $original ? 1 : 0);
    }

    /** Require all fields of the original canonical V4 snapshot, not merely a plausible total. */
    private static function canonicalBasis(array $value, string $channel, int $tax): array
    {
        foreach (['subtotal','discountable_subtotal','discount_amount'] as $key) {
            if (!is_int($value[$key] ?? null) || $value[$key] < 0) self::fail('Invalid original paid pricing snapshot.');
        }
        $expected = PosPricingV4::calculate($channel,$value['subtotal'],$value['discountable_subtotal'],$value['discount_amount'],$tax);
        if (!$expected || array_diff_key($expected,$value)) self::fail('Incomplete original paid pricing snapshot.');
        foreach ($expected as $key=>$v) if ($value[$key] !== $v) self::fail('Original paid pricing snapshot mismatch.');
        return $expected;
    }

    /** Recover only from a complete, unambiguous chain of immutable HF02 approvals. No writes. */
    public static function recoverBasis(string $saleId, array $current, int $originalSubtotal, int $originalEligible, iterable $history): array
    {
        $edges = [];
        $channel = $current['channel']; $tax = $current['tax_percent'];
        foreach ($history as $record) {
            if (!is_array($record) || ($record['version'] ?? null) !== 4 || ($record['sale_id'] ?? null) !== $saleId
                || !is_array($record['before'] ?? null) || !is_array($record['after'] ?? null)) self::fail('Historical VOID financial evidence is incomplete.');
            $a = self::canonicalBasis($record['before'],$channel,$tax);
            $b = self::canonicalBasis($record['after'],$channel,$tax);
            if ($b['subtotal'] > $a['subtotal'] || $b['discountable_subtotal'] > $a['discountable_subtotal']
                || $b['grand_total'] > $a['grand_total'] || ($record['void_items_total'] ?? null) !== $a['subtotal']-$b['subtotal']
                || ($record['void_total'] ?? null) !== $a['grand_total']-$b['grand_total']) self::fail('Historical VOID financial delta mismatch.');
            $edges[] = [$a,$b];
        }
        // Walk backwards from the current paid state; consume zero-change edges before leaving a state.
        $cursor = $current;
        while ($edges) {
            $loops = []; $incoming = [];
            foreach ($edges as $i=>[$a,$b]) {
                if ($b !== $cursor) continue;
                if ($a === $b) $loops[] = $i; else $incoming[] = $i;
            }
            foreach ($loops as $i) unset($edges[$i]);
            if (!$edges) break;
            if (count($incoming) !== 1) self::fail('Historical VOID chain is missing or ambiguous; finance review required.');
            $i = $incoming[0]; $cursor = $edges[$i][0]; unset($edges[$i]);
        }
        if ($cursor['subtotal'] !== $originalSubtotal || $cursor['discountable_subtotal'] !== $originalEligible) self::fail('Original paid item basis cannot be verified; finance review required.');
        return $cursor;
    }

    public static function plan($sale, iterable $items, array $snapshot): array
    {
        if (!self::isV4($sale)) self::fail('Pricing version is not V4.');
        if ((string) ($sale->status ?? '') !== 'PAID') self::fail('Sale is no longer PAID.');
        $wanted = [];
        foreach ($snapshot as $row) {
            $id = (string) ($row['sale_item_id'] ?? $row['id'] ?? '');
            $qty = $row['void_qty'] ?? $row['qty'] ?? null;
            if ($id === '' || !is_int($qty) || $qty < 1 || isset($wanted[$id])) self::fail('Invalid or duplicate VOID item.');
            $wanted[$id] = $row;
        }
        if (!$wanted) self::fail('No VOID items.');
        $subtotal = $eligible = $removed = $removedEligible = $voidedSubtotal = $voidedEligible = 0;
        $hasPriorVoid = false;
        $seen = [];
        foreach ($items as $item) {
            if (!empty($item->voided_at)) {
                $hasPriorVoid = true;
                $qty = (int) $item->qty;
                $unit = $item->original_unit_price_before_void ?? null;
                $line = $item->original_line_total_before_void ?? null;
                $category = trim((string) ($item->category_kind_snapshot ?? ''));
                if (!is_int($unit) || !is_int($line) || $qty < 1 || $unit < 0 || $line !== $unit * $qty || $category === '') self::fail('Original VOID item snapshot is incomplete.');
                $voidedSubtotal += $line;
                if (strtoupper($category) !== 'PACKAGING') $voidedEligible += $line;
                continue;
            }
            $id = (string) $item->id;
            $qty = (int) $item->qty; $unit = (int) $item->unit_price; $line = (int) $item->line_total;
            if ($qty < 1 || $unit < 0 || $line !== $unit * $qty || isset($seen[$id])) self::fail('Invalid paid item snapshot.');
            $seen[$id] = true;
            $packaging = strtoupper(trim((string) ($item->category_kind_snapshot ?? ''))) === 'PACKAGING';
            if (trim((string) ($item->category_kind_snapshot ?? '')) === '') self::fail('Missing category snapshot.');
            $subtotal += $line; if (!$packaging) $eligible += $line;
            if (!isset($wanted[$id])) continue;
            $row = $wanted[$id];
            $voidQty = $row['void_qty'] ?? $row['qty'];
            if ($voidQty > $qty || (int) ($row['unit_price'] ?? -1) !== $unit || (int) ($row['line_total'] ?? -1) !== $unit * $voidQty
                || (isset($row['original_qty']) && (int) $row['original_qty'] !== $qty)) self::fail('VOID selection changed; refresh and request again.');
            $removed += $unit * $voidQty; if (!$packaging) $removedEligible += $unit * $voidQty;
            unset($wanted[$id]);
        }
        if ($wanted) self::fail('VOID item unavailable; refresh and request again.');
        $discount = (int) ($sale->discount_total ?? $sale->discount_amount ?? 0);
        $before = PosPricingV4::calculate((string) $sale->channel,$subtotal,$eligible,$discount,(int) $sale->tax_percent_snapshot);
        if (!$before || (int) $sale->service_charge_total !== 0 || (int) $sale->subtotal !== $subtotal
            || (int) $sale->tax_total !== $before['tax_total'] || (int) $sale->rounding_total !== $before['rounding_total']
            || (int) $sale->grand_total !== $before['grand_total']) self::fail('Stored V4 totals do not match paid items.');
        $remainingEligible = $eligible - $removedEligible;
        $storedBasis = $sale->original_paid_pricing_snapshot ?? null;
        if ($storedBasis !== null) {
            if (!is_array($storedBasis)) self::fail('Invalid original paid pricing snapshot.');
            $basis = self::canonicalBasis($storedBasis,$before['channel'],$before['tax_percent']);
            if ($basis['subtotal'] < $subtotal || $basis['discountable_subtotal'] < $eligible
                || self::proportionalDiscount($basis['discount_amount'],$eligible,$basis['discountable_subtotal']) !== $discount) self::fail('Current sale does not match original paid discount basis.');
        } elseif ($hasPriorVoid) {
            // Existing HF02 sales: actual preserved item values + approved financial chain only.
            if (!method_exists($sale,'cancelRequests')) self::fail('Original paid pricing history unavailable.');
            $history = $sale->cancelRequests()->where('request_type','VOID')->where('status','APPROVED')->get();
            $snapshots = [];
            foreach ($history as $request) $snapshots[] = $request->void_financial_snapshot;
            if (!$snapshots) self::fail('Original paid pricing history unavailable.');
            $basis = self::recoverBasis((string) $sale->id,$before,$subtotal+$voidedSubtotal,$eligible+$voidedEligible,$snapshots);
        } else {
            // Untouched V4 from HF02: current paid state is the original basis.
            $basis = $before;
        }
        $remainingDiscount = self::proportionalDiscount($basis['discount_amount'],$remainingEligible,$basis['discountable_subtotal']);
        $after = PosPricingV4::calculate((string) $sale->channel,$subtotal-$removed,$remainingEligible,min($remainingEligible,$remainingDiscount),(int) $sale->tax_percent_snapshot);
        if (!$after || $after['grand_total'] > $before['grand_total']) self::fail('Invalid remaining V4 amount.');
        return ['version'=>4,'policy'=>'ORIGINAL_PAID_BASIS','original_paid_basis'=>$basis,'sale_id'=>(string) $sale->id,
            'before'=>$before,'after'=>$after,'void_items_total'=>$removed,
            'void_total'=>$before['grand_total']-$after['grand_total'],
            'payment_method_name'=>(string) ($sale->payment_method_name ?? '')];
    }
}
