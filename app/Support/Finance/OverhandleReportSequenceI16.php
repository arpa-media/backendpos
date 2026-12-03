<?php

namespace App\Support\Finance;

/**
 * I16: Non-destructive adapter for four reports and historical opening/over/closing.
 * Historical shift_type values remain stored unchanged, to preserve old consumers.
 * Inherited notes are COMPUTED at read time: later reports never duplicate earlier notes.
 */
final class OverhandleReportSequenceI16
{
    public const KEYS = ['report_1', 'report_2', 'report_3', 'report_4'];

    private const OLD_TO_NEW = [
        'opening' => 'report_1',
        'over' => 'report_2',
        'closing' => 'report_4',
    ];

    public static function canonical(string $key): string
    {
        return self::OLD_TO_NEW[$key] ?? $key;
    }

    public static function oldKey(string $key): ?string
    {
        return array_search($key, self::OLD_TO_NEW, true) ?: null;
    }

    public static function label(string $key): string
    {
        return match (self::canonical($key)) {
            'report_1' => 'Report 1',
            'report_2' => 'Report 2',
            'report_3' => 'Report 3',
            'report_4' => 'Report 4',
            default => $key,
        };
    }

    public static function isValid(string $key): bool
    {
        return in_array(self::canonical($key), self::KEYS, true);
    }

    private static function combine(string $prior, string $own): string
    {
        $prior = trim($prior);
        $own = trim($own);
        if ($prior === '') return $own;
        if ($own === '' || $own === $prior) return $prior;
        return $prior."\n".$own;
    }

    public static function paymentKey(string $name): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower(trim($name)) : strtolower(trim($name));
    }

    /** @param array<int, array<string, mixed>> $entries */
    public static function decorate(array $entries): array
    {
        $byKey = [];
        foreach ($entries as $entry) {
            $stored = (string) ($entry['shift_type'] ?? '');
            $canonical = self::canonical($stored);
            if (! in_array($canonical, self::KEYS, true)) continue;
            // Canonical records take precedence if mixed data was imported.
            if (! isset($byKey[$canonical]) || $stored === $canonical) {
                $entry['storage_shift_type'] = $stored;
                $entry['shift_type'] = $canonical;
                $entry['report_name'] = trim((string) ($entry['report_name'] ?? '')) ?: self::label($canonical);
                $byKey[$canonical] = $entry;
            }
        }

        $carriedReportNote = '';
        $carriedPayments = [];
        $output = [];
        foreach (self::KEYS as $key) {
            if (! isset($byKey[$key])) continue;
            $entry = $byKey[$key];
            $entry['inherited_note'] = $carriedReportNote;
            $entry['effective_note'] = self::combine($carriedReportNote, (string) ($entry['note'] ?? ''));
            $carriedReportNote = $entry['effective_note'];
            $rows = [];
            foreach ($entry['payment_methods'] ?? [] as $method) {
                $name = self::paymentKey((string) ($method['payment_method'] ?? ''));
                if ($name === '') continue;
                $prior = $carriedPayments[$name] ?? '';
                $method['inherited_note'] = $prior;
                $method['effective_note'] = self::combine($prior, (string) ($method['note'] ?? ''));
                $carriedPayments[$name] = $method['effective_note'];
                $rows[] = $method;
            }
            $entry['payment_methods'] = $rows;
            $output[] = $entry;
        }
        return $output;
    }

    /**
     * Returns inherited notes BEFORE a chosen report, not including the report's own notes.
     * Handles gaps (e.g. only Report 1 + Report 4) and recomputes after edits.
     */
    public static function inheritedBefore(array $decorated, string $reportKey): array
    {
        $target = array_search(self::canonical($reportKey), self::KEYS, true);
        if ($target === false) return ['note' => '', 'payment_methods' => []];
        $note = '';
        $payments = [];
        foreach ($decorated as $entry) {
            $position = array_search((string) ($entry['shift_type'] ?? ''), self::KEYS, true);
            if ($position === false || $position >= $target) continue;
            $note = (string) ($entry['effective_note'] ?? '');
            foreach ($entry['payment_methods'] ?? [] as $method) {
                $name = self::paymentKey((string) ($method['payment_method'] ?? ''));
                if ($name !== '') $payments[$name] = (string) ($method['effective_note'] ?? '');
            }
        }
        return ['note' => $note, 'payment_methods' => $payments];
    }
}
