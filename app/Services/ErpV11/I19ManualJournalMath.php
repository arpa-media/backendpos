<?php

namespace App\Services\ErpV11;

use InvalidArgumentException;

/** Exact cent / basis-point arithmetic, no eval, formula parsing or float rounding. */
final class I19ManualJournalMath
{
    public static function toCents(mixed $amount): int
    {
        if (!is_string($amount) && !is_int($amount) && !is_float($amount)) throw new InvalidArgumentException('Nominal harus angka.');
        $str = trim((string)$amount);
        if (!preg_match('/^\d{1,11}(?:\.\d{1,2})?$/D', $str)) throw new InvalidArgumentException('Nominal harus positif, maksimal 2 desimal.');
        [$unit, $fraction] = array_pad(explode('.', $str, 2), 2, '');
        $cents = ((int)$unit * 100) + (int)str_pad($fraction, 2, '0');
        if ($cents <= 0 || $cents > 9999999999999) throw new InvalidArgumentException('Nominal di luar batas.');
        return $cents;
    }

    public static function percentBasisPoints(mixed $amount): int
    {
        if (!is_string($amount) && !is_int($amount) && !is_float($amount)) throw new InvalidArgumentException('Persentase harus angka.');
        $str = trim((string)$amount);
        if (!preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D', $str)) throw new InvalidArgumentException('Persentase maksimal 2 desimal.');
        [$unit, $fraction] = array_pad(explode('.', $str, 2), 2, '');
        $points = (int)$unit * 100 + (int)str_pad($fraction, 2, '0');
        if ($points < 1 || $points > 10000) throw new InvalidArgumentException('Persentase harus >0 hingga 100.');
        return $points;
    }

    /** Template entries have side DEBIT/CREDIT and percent (integer basis points as percent_bp). */
    public static function assertPercentBalance(array $lines): void
    {
        if (count($lines) < 2 || count($lines) > 40) throw new InvalidArgumentException('Template harus mempunyai 2–40 baris.');
        $total = ['DEBIT' => 0, 'CREDIT' => 0];
        foreach ($lines as $i => $line) {
            $side = (string)($line['side'] ?? '');
            $bp = $line['percent_bp'] ?? null;
            if (!array_key_exists($side, $total) || !is_int($bp) || $bp < 1 || $bp > 10000) {
                throw new InvalidArgumentException('Sisi atau persentase template tidak valid pada baris '.($i+1));
            }
            $total[$side] += $bp;
        }
        if ($total['DEBIT'] !== 10000 || $total['CREDIT'] !== 10000) throw new InvalidArgumentException('Total persentase debit dan credit masing-masing harus tepat 100%.');
    }

    public static function buildLines(array $templateLines, int $cents): array
    {
        self::assertPercentBalance($templateLines);
        if ($cents <= 0 || $cents > 9999999999999) throw new InvalidArgumentException('Nominal template tidak valid.');
        $remaining = ['DEBIT' => $cents, 'CREDIT' => $cents];
        $last = [];
        foreach ($templateLines as $i => $line) $last[$line['side']] = $i;
        $result = [];
        foreach ($templateLines as $i => $line) {
            $side = $line['side'];
            // Allocate residual to the last line of each side. No rounding leakage.
            $lineCents = $last[$side] === $i ? $remaining[$side] : intdiv($cents * $line['percent_bp'], 10000);
            $remaining[$side] -= $lineCents;
            if ($lineCents <= 0) throw new InvalidArgumentException('Nominal terlalu kecil untuk alokasi template.');
            $result[] = [
                'v11_coa_id' => (string)$line['v11_coa_id'],
                'debit' => $side === 'DEBIT' ? number_format($lineCents / 100, 2, '.', '') : '0.00',
                'credit' => $side === 'CREDIT' ? number_format($lineCents / 100, 2, '.', '') : '0.00',
                'description' => (string)($line['memo'] ?? ''),
            ];
        }
        return $result;
    }
}
