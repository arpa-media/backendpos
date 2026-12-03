<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use InvalidArgumentException;
use LogicException;

/**
 * Largest-remainder apportionment using ONLY integer-string arithmetic.
 * The sorted ID tie breaker makes quantities (1e-8) and money (cents)
 * deterministic and order-independent. No float, BCMath or random rounding.
 */
final class I09ProportionalAllocator
{
    /** @param array<string,string> $weights @return array<string,string> */
    public static function split(string $total, array $weights, int $scale = 8): array
    {
        if (! in_array($scale, [2, 8], true)) throw new InvalidArgumentException('Scale must be 2 or 8.');
        $total = ExactDecimal::normalize($total, $scale);
        $amount = self::digits(str_replace('.', '', $total));
        if (count($weights) > 15000) throw new InvalidArgumentException('Too many allocation recipients.');
        ksort($weights, SORT_STRING);
        $positive = []; $sumWeights = '0';
        foreach ($weights as $id => $weight) {
            if (! is_string($id) || $id === '') throw new InvalidArgumentException('Recipient ID must be a nonempty string.');
            $unitWeight = self::digits(str_replace('.', '', ExactDecimal::normalize($weight, 8)));
            if ($unitWeight === '0') throw new InvalidArgumentException('Recipient weight cannot be zero.');
            $positive[$id] = $unitWeight;
            $sumWeights = self::add($sumWeights, $unitWeight);
        }
        if ($amount !== '0' && $sumWeights === '0') {
            throw new InvalidArgumentException('UNALLOCATABLE_NO_RECIPIENTS');
        }
        if ($sumWeights === '0') return [];
        $floors = []; $remainders = []; $used = '0';
        foreach ($positive as $id => $weight) {
            [$quotient, $remainder] = self::divmod(self::multiply($amount, $weight), $sumWeights);
            $floors[$id] = $quotient;
            $remainders[$id] = $remainder;
            $used = self::add($used, $quotient);
        }
        $leftover = (int) self::subtract($amount, $used); // necessarily < count(weights)
        if ($leftover < 0 || $leftover >= count($positive) + 1) {
            throw new LogicException('Largest remainder invariant violated.');
        }
        $order = array_keys($positive);
        usort($order, static fn (string $a, string $b): int => self::compare($remainders[$b], $remainders[$a]) ?: strcmp($a, $b));
        for ($i = 0; $i < $leftover; ++$i) $floors[$order[$i]] = self::add($floors[$order[$i]], '1');
        ksort($floors, SORT_STRING);
        $out = []; $check = '0';
        foreach ($floors as $id => $units) {
            $out[$id] = self::asDecimal($units, $scale);
            $check = self::add($check, $units);
        }
        if (self::compare($check, $amount) !== 0) throw new LogicException('Conservation check failed.');
        return $out;
    }

    private static function digits(string $value): string { return ltrim($value, '0') ?: '0'; }
    private static function compare(string $a, string $b): int
    {
        $a = self::digits($a); $b = self::digits($b);
        return (strlen($a) <=> strlen($b)) ?: strcmp($a, $b);
    }
    private static function add(string $a, string $b): string
    {
        $a = strrev(self::digits($a)); $b = strrev(self::digits($b));
        $out = ''; $carry = 0; $length = max(strlen($a), strlen($b));
        for ($i = 0; $i < $length; ++$i) {
            $sum = (int) ($a[$i] ?? 0) + (int) ($b[$i] ?? 0) + $carry;
            $out = (string) ($sum % 10).$out;
            $carry = intdiv($sum, 10);
        }
        return self::digits(($carry ? (string) $carry : '').$out);
    }
    private static function subtract(string $a, string $b): string
    {
        if (self::compare($a, $b) < 0) throw new LogicException('Negative integer subtraction.');
        $a = strrev(self::digits($a)); $b = strrev(self::digits($b));
        $out = ''; $borrow = 0;
        for ($i = 0; $i < strlen($a); ++$i) {
            $x = (int) $a[$i] - (int) ($b[$i] ?? 0) - $borrow;
            $borrow = $x < 0 ? 1 : 0;
            $out = (string) ($x < 0 ? $x + 10 : $x).$out;
        }
        return self::digits($out);
    }
    private static function multiply(string $a, string $b): string
    {
        $a = self::digits($a); $b = self::digits($b);
        if ($a === '0' || $b === '0') return '0';
        $acc = '0';
        foreach (array_reverse(str_split($b)) as $place => $digit) {
            $carry = 0; $part = '';
            foreach (array_reverse(str_split($a)) as $character) {
                $v = (int) $character * (int) $digit + $carry;
                $part = (string) ($v % 10).$part;
                $carry = intdiv($v, 10);
            }
            if ($carry) $part = (string) $carry.$part;
            $acc = self::add($acc, self::digits($part).str_repeat('0', $place));
        }
        return $acc;
    }
    /** @return array{string,string} */
    private static function divmod(string $numerator, string $denominator): array
    {
        $denominator = self::digits($denominator);
        if ($denominator === '0') throw new InvalidArgumentException('Division by zero.');
        $quotient = ''; $remainder = '0';
        foreach (str_split(self::digits($numerator)) as $digit) {
            $remainder = self::digits($remainder.$digit);
            $q = 0;
            while (self::compare($remainder, $denominator) >= 0) {
                $remainder = self::subtract($remainder, $denominator);
                if (++$q > 9) throw new LogicException('Long division error.');
            }
            $quotient .= (string) $q;
        }
        return [self::digits($quotient), $remainder];
    }
    private static function asDecimal(string $integer, int $scale): string
    {
        $integer = str_pad(self::digits($integer), $scale + 1, '0', STR_PAD_LEFT);
        return substr($integer, 0, -$scale).'.'.substr($integer, -$scale);
    }
}
