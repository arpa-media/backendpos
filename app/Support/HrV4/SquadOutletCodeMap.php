<?php

namespace App\Support\HrV4;

use InvalidArgumentException;

/**
 * ERP V4 I04. Maps HR_squads.assignment's legacy references to an outlet code
 * for XLSX, without mutating the legacy storage contract or guessing codes.
 * The resolver is pure to make round-trip and ambiguity cases testable.
 */
final class SquadOutletCodeMap
{
    /** @var array<string, array<string, array{id: string, code: string, name: string}>> */
    private array $byReference = [];

    /** @var array<string, array{id: string, code: string, name: string}> */
    private array $outletsById = [];

    public function __construct(iterable $outlets)
    {
        foreach ($outlets as $rawOutlet) {
            $data = (array) $rawOutlet;
            $id = trim((string) ($data['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $outlet = [
                'id' => $id,
                'code' => trim((string) ($data['code'] ?? '')),
                'name' => trim((string) ($data['name'] ?? '')),
            ];
            $this->outletsById[$id] = $outlet;
            foreach (['id', 'hr_outlet_id', 'code', 'name'] as $field) {
                $key = self::key($data[$field] ?? '');
                if ($key !== '') {
                    $this->byReference[$key][$id] = $outlet;
                }
            }
        }
    }

    private static function key(mixed $value): string
    {
        return mb_strtolower(trim((string) $value));
    }

    /**
     * Returns a source-of-truth outlets.code value. Legacy text is retained
     * only for exceptional master-data gaps, so an export never silently
     * assigns the employee to another outlet.
     */
    public function codeForExport(mixed $assignment): string
    {
        $original = trim((string) $assignment);
        if ($original === '') {
            return '';
        }
        $matched = $this->byReference[self::key($original)] ?? [];
        if (count($matched) !== 1) {
            return $original; // Legacy unmatched or ambiguous: do not invent a code.
        }
        return (string) (array_values($matched)[0]['code'] ?: $original);
    }

    /**
     * Normalize a code (or legacy ID/name) to the actual outlet PK used by
     * Squad editing. When this is the same existing outlet, keep the stored
     * representation to prevent unnecessary mass updates on export/reimport.
     */
    public function forImport(mixed $value, mixed $existingAssignment = null): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $matched = $this->byReference[self::key($value)] ?? [];
        if (count($matched) !== 1) {
            $description = count($matched) > 1
                ? "Referensi outlet '{$value}' ambigu; terdapat lebih dari satu outlet."
                : "Kode/referensi outlet '{$value}' tidak ditemukan di master Outlet.";
            throw new InvalidArgumentException('I04_ASSIGNMENT_OUTLET: '.$description.' Gunakan code pada master Outlet.');
        }

        $target = array_values($matched)[0];
        if ($target['code'] === '') {
            throw new InvalidArgumentException("I04_ASSIGNMENT_OUTLET: Outlet '{$target['name']}' belum memiliki code. Lengkapi master Outlet dahulu.");
        }

        $existingReference = trim((string) $existingAssignment);
        if ($existingReference !== '') {
            $current = $this->byReference[self::key($existingReference)] ?? [];
            if (count($current) === 1 && array_key_first($current) === $target['id']) {
                return $existingReference;
            }
        }
        return $target['id'];
    }

    public function exampleCode(): string
    {
        foreach ($this->outletsById as $outlet) {
            if (mb_strtolower($outlet['name']) === 'klojen' && $outlet['code'] !== '') {
                return $outlet['code'];
            }
        }
        foreach ($this->outletsById as $outlet) {
            if ($outlet['code'] !== '') {
                return $outlet['code'];
            }
        }
        return '';
    }
}
