<?php

namespace App\Services\ErpCoaFinanceV1;

use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Sparse-cell-safe XLSX reader. No formulas, CSV auto-casts, external links,
 * merged header offsets, or third-party Composer dependency.
 */
final class I08SettlementMappingXlsxReader
{
    public const HEADERS = ['company_code', 'outlet_id', 'outlet_alias', 'payment_method_id',
        'payment_method_name', 'payment_type', 'receivable_coa_code', 'settlement_coa_code',
        'bank_coa_code', 'mdr_coa_code', 'admin_coa_code', 'is_active', 'notes'];
    public const MAX_ROWS = 500;

    public function read(string $path): array
    {
        if (! class_exists(ZipArchive::class) || ! class_exists(SimpleXMLElement::class)) {
            $this->fail('Import XLSX memerlukan PHP extensions zip dan simplexml pada server.');
        }
        if (! is_file($path) || filesize($path) > 2 * 1024 * 1024) $this->fail('XLSX maksimal 2MB.');
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) $this->fail('XLSX ZIP tidak valid.');
        try {
            if ($zip->numFiles > 100) $this->fail('XLSX terlalu banyak bagian ZIP.');
            $sheet = $this->firstWorksheetPath($zip);
            $strings = $this->sharedStrings($zip);
            $xml = $this->loadXml($zip, $sheet, 4 * 1024 * 1024);
            if (! ($xml instanceof SimpleXMLElement)) $this->fail('Worksheet pertama tidak valid.');
            $headers = null;
            $items = [];
            // Excel generators may emit default-namespaced tags or <x:row> tags.
            // XPath local-name preserves the cell position in both formats.
            foreach ($xml->xpath('./*[local-name()="sheetData"]/*[local-name()="row"]') ?: [] as $row) {
                $cells = [];
                foreach ($row->xpath('./*[local-name()="c"]') ?: [] as $c) {
                    $ref = (string) ($c['r'] ?? '');
                    if (! preg_match('/^([A-Z]{1,2})[0-9]{1,7}$/', $ref, $m)) $this->fail('Referensi cell XLSX tidak valid.');
                    $index = $this->column($m[1]);
                    if ($index >= count(self::HEADERS) || isset($cells[$index])) $this->fail('Kolom XLSX duplikat/di luar template.');
                    if ($c->xpath('./*[local-name()="f"]')) $this->fail('Formula Excel tidak diizinkan. Gunakan kode CoA sebagai teks.');
                    $cells[$index] = $this->cell($c, $strings);
                }
                if (!$cells || count(array_filter($cells, fn ($v) => trim($v) !== '')) === 0) continue;
                if ($headers === null) {
                    $headers = array_map(fn ($i) => trim($cells[$i] ?? ''), range(0, count(self::HEADERS) - 1));
                    if ($headers !== self::HEADERS) $this->fail('Header tidak cocok dengan export/template I08. Jangan ubah urutan/nama kolom.');
                    continue;
                }
                if (count($items) >= self::MAX_ROWS) $this->fail('Maksimal '.self::MAX_ROWS.' baris per import.');
                $entry = [];
                foreach (self::HEADERS as $i => $key) $entry[$key] = trim($cells[$i] ?? '');
                $entry['_excel_row'] = (int) ($row['r'] ?? (count($items) + 2));
                $items[] = $entry;
            }
            if ($headers === null) $this->fail('Header I08 tidak ditemukan.');
            if ($items === []) $this->fail('Tidak ada data mapping untuk dipreview.');
            return $items;
        } finally {
            $zip->close();
        }
    }

    private function firstWorksheetPath(ZipArchive $zip): string
    {
        $workbook = $this->loadXml($zip, 'xl/workbook.xml', 256000);
        $rels = $this->loadXml($zip, 'xl/_rels/workbook.xml.rels', 256000);
        $sheetNodes = $workbook?->xpath('./*[local-name()="sheets"]/*[local-name()="sheet"][1]') ?: [];
        $first = $sheetNodes[0] ?? null;
        if (! ($first instanceof SimpleXMLElement) || ! ($rels instanceof SimpleXMLElement)) {
            $this->fail('Manifest XLSX tidak lengkap.');
        }
        $rId = (string) $first->attributes('r', true)->id;
        foreach ($rels->xpath('./*[local-name()="Relationship"]') ?: [] as $rel) {
            if ((string) $rel['Id'] !== $rId) continue;
            $target = ltrim((string) $rel['Target'], '/');
            $target = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
            if (! preg_match('#^xl/worksheets/sheet[0-9]+\.xml$#', $target)) {
                $this->fail('Worksheet path tidak diizinkan.');
            }
            return $target;
        }
        $this->fail('Worksheet XLSX pertama tidak ditemukan.');
    }

    private function sharedStrings(ZipArchive $zip): array
    {
        if ($zip->locateName('xl/sharedStrings.xml') === false) return [];
        $xml = $this->loadXml($zip, 'xl/sharedStrings.xml', 2 * 1024 * 1024);
        $strings = [];
        foreach ($xml->xpath('./*[local-name()="si"]') ?: [] as $item) {
            $base = $item->xpath('./*[local-name()="t"]') ?: [];
            $value = $base ? (string) $base[0] : '';
            if ($value === '') foreach ($item->xpath('./*[local-name()="r"]/*[local-name()="t"]') ?: [] as $run) $value .= (string) $run;
            $strings[] = $value;
        }
        return $strings;
    }

    private function loadXml(ZipArchive $zip, string $part, int $maxBytes): ?SimpleXMLElement
    {
        $stats = $zip->statName($part);
        if (! $stats || (int) $stats['size'] > $maxBytes) $this->fail("Komponen XLSX {$part} tidak tersedia/terlalu besar.");
        $raw = $zip->getFromName($part);
        if (! is_string($raw) || stripos($raw, '<!DOCTYPE') !== false || stripos($raw, '<!ENTITY') !== false) {
            $this->fail('XML XLSX tidak aman.');
        }
        $xml = simplexml_load_string($raw, SimpleXMLElement::class, LIBXML_NONET);
        if (! ($xml instanceof SimpleXMLElement)) $this->fail('XML XLSX tidak valid.');
        return $xml;
    }

    private function column(string $letters): int
    {
        $index = 0;
        foreach (str_split($letters) as $letter) $index = $index * 26 + (ord($letter) - 64);
        return $index - 1;
    }

    private function cell(SimpleXMLElement $c, array $strings): string
    {
        $type = (string) ($c['t'] ?? '');
        if ($type === 'inlineStr') {
            $direct = $c->xpath('./*[local-name()="is"]/*[local-name()="t"]') ?: [];
            $s = $direct ? (string) $direct[0] : '';
            if ($s === '') foreach ($c->xpath('./*[local-name()="is"]/*[local-name()="r"]/*[local-name()="t"]') ?: [] as $run) $s .= (string) $run;
            return $s;
        }
        $rawValues = $c->xpath('./*[local-name()="v"]') ?: [];
        $raw = $rawValues ? (string) $rawValues[0] : '';
        if ($type === 's') {
            if (! ctype_digit($raw) || ! array_key_exists((int) $raw, $strings)) $this->fail('Indeks sharedStrings XLSX tidak valid.');
            return $strings[(int) $raw];
        }
        if ($type === 'e') $this->fail('Cell Excel berisi error.');
        return $raw;
    }

    private function fail(string $reason): never
    {
        throw ValidationException::withMessages(['file' => [$reason]]);
    }
}
