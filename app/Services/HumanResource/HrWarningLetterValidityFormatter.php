<?php

namespace App\Services\HumanResource;

/**
 * Display adapter for HR configured SP validity; the backend validityWindow()
 * is authoritative for start, end and days. No migration is required.
 */
final class HrWarningLetterValidityFormatter
{
    public static function describe(array $window): array
    {
        $days = (int) ($window['days'] ?? 0);
        if ($days < 1 || !isset($window['start'], $window['end'])) {
            throw new \InvalidArgumentException('Periode Surat Peringatan tidak valid.');
        }
        $wholeMonths = $days % 30 === 0;
        $amount = $wholeMonths ? intdiv($days, 30) : $days;
        $unit = $wholeMonths ? 'bulan' : 'hari';
        $start = $window['start']->copy()->locale('id')->translatedFormat('d F Y');
        $end = $window['end']->copy()->locale('id')->translatedFormat('d F Y');

        return [
            'days' => $days,
            'period' => sprintf('%d (%s) %s', $amount, self::say($amount), $unit),
            'start' => $start,
            'end' => $end,
        ];
    }

    public static function fillLegacySentence(string $body, array $display): string
    {
        $replacement = sprintf(
            'Surat Peringatan ini berlaku selama %s terhitung mulai tanggal %s s/d %s.',
            $display['period'], $display['start'], $display['end']
        );
        return preg_replace(
            '/Surat Peringatan ini berlaku selama\s*_{3,}\s*\(_{3,}\)\s*bulan\s*terhitung mulai tanggal\s*_{3,}\s*s\/d\s*_{3,}\./iu',
            $replacement,
            $body,
            1
        ) ?? $body;
    }

    private static function say(int $n): string
    {
        $words = [0 => 'nol', 1 => 'satu', 2 => 'dua', 3 => 'tiga', 4 => 'empat',
            5 => 'lima', 6 => 'enam', 7 => 'tujuh', 8 => 'delapan', 9 => 'sembilan',
            10 => 'sepuluh', 11 => 'sebelas'];
        if (isset($words[$n])) return $words[$n];
        if ($n < 20) return self::say($n - 10) . ' belas';
        if ($n < 100) return self::say(intdiv($n, 10)) . ' puluh' . ($n % 10 ? ' ' . self::say($n % 10) : '');
        if ($n < 200) return 'seratus' . ($n > 100 ? ' ' . self::say($n - 100) : '');
        if ($n < 1000) return self::say(intdiv($n, 100)) . ' ratus' . ($n % 100 ? ' ' . self::say($n % 100) : '');
        if ($n < 2000) return 'seribu' . ($n > 1000 ? ' ' . self::say($n - 1000) : '');
        if ($n < 1000000) return self::say(intdiv($n, 1000)) . ' ribu' . ($n % 1000 ? ' ' . self::say($n % 1000) : '');
        return (string) $n;
    }
}
