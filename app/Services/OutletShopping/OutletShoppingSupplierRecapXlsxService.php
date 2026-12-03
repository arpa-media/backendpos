<?php

namespace App\Services\OutletShopping;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Small, self-contained OpenXML XLSX writer. No phpoffice or ext-zip required.
 * ZIP entries are STORED (uncompressed), with CRC and central directory.
 */
final class OutletShoppingSupplierRecapXlsxService
{
    public function download(
        array $rows,
        array $summary,
        array $filters,
        ?string $outletId,
        string $filename
    ): StreamedResponse {
        $bytes = $this->renderBinary($rows, $summary, $filters, $outletId);
        return response()->streamDownload(static function () use ($bytes): void {
            echo $bytes;
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Public for isolated XLSX validation without DB, Laravel or ext-zip. */
    public function renderBinary(array $rows, array $summary, array $filters, ?string $outletId): string
    {
        $headers = [
            'No', 'ID Supplier', 'Supplier (snapshot PO)', 'Jumlah PO',
            'Jumlah Outlet', 'Subtotal (IDR)', 'Pajak (IDR)', 'Ongkir (IDR)',
            'Diskon (IDR)', 'Grand Total (IDR)', 'PO Tanpa Nominal', 'Order Terakhir',
        ];
        $table = [$this->cells($headers, true)];
        foreach ($rows as $index => $entry) {
            $row = (array) $entry;
            $table[] = $this->cells([
                (int) $index + 1,
                (string) ($row['supplier_id'] ?? ''),
                (string) ($row['supplier_name'] ?? ''),
                (string) ($row['po_count'] ?? '0'),
                (string) ($row['outlet_count'] ?? '0'),
                (string) ($row['subtotal_idr'] ?? '0'),
                (string) ($row['tax_idr'] ?? '0'),
                (string) ($row['shipping_idr'] ?? '0'),
                (string) ($row['discount_idr'] ?? '0'),
                (string) ($row['total_idr'] ?? '0'),
                (string) ($row['unvalued_po_count'] ?? '0'),
                (string) ($row['last_order_date'] ?? ''),
            ], false, [0, 3, 4, 5, 6, 7, 8, 9, 10]);
        }

        $notes = [
            ['REKAP SUPPLIER - FNB PURCHASING', ''],
            ['Tanggal Dari', (string) ($filters['date_from'] ?? '')],
            ['Tanggal Sampai', (string) ($filters['date_to'] ?? '')],
            ['Outlet', $outletId === null ? 'SEMUA OUTLET (sesuai hak akses)' : $outletId],
            ['Supplier mengandung', (string) ($filters['q'] ?? '')],
            ['Basis Tanggal', 'PO.request_date, inklusif'],
            ['Status', 'completed saja'],
            ['Definisi Transaksi', '1 PO completed = 1 transaksi; tidak menghitung per item atau GR'],
            ['Definisi Nominal', 'SUM grand total PO hasil realisasi; termasuk pajak/ongkir setelah diskon'],
            ['PO Tanpa Nominal', 'Grand total NULL tetap masuk hitungan PO, tidak dimasukkan dalam nominal'],
            ['', ''],
            ['Jumlah Supplier', (string) ($summary['supplier_count'] ?? '0')],
            ['Jumlah PO', (string) ($summary['po_count'] ?? '0')],
            ['Jumlah Outlet', (string) ($summary['outlet_count'] ?? '0')],
            ['Subtotal (IDR)', (string) ($summary['subtotal_idr'] ?? '0')],
            ['Pajak (IDR)', (string) ($summary['tax_idr'] ?? '0')],
            ['Ongkir (IDR)', (string) ($summary['shipping_idr'] ?? '0')],
            ['Diskon (IDR)', (string) ($summary['discount_idr'] ?? '0')],
            ['Grand Total (IDR)', (string) ($summary['total_idr'] ?? '0')],
            ['PO Tanpa Nominal', (string) ($summary['unvalued_po_count'] ?? '0')],
        ];
        $notesRows = [];
        foreach ($notes as $index => $item) {
            $notesRows[] = $this->cells($item, $index === 0,
                $index >= 11 ? [1] : []);
        }

        return $this->zipStored([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                .'<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                .'</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                .'</Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
                .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                .'<sheets><sheet name="Rekap Supplier" sheetId="1" r:id="rId1"/>'
                .'<sheet name="Ringkasan" sheetId="2" r:id="rId2"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
                .'<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                .'</Relationships>',
            'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font>'
                .'<font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                .'<fills count="2"><fill><patternFill patternType="none"/></fill>'
                .'<fill><patternFill patternType="gray125"/></fill></fills>'
                .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                .'<cellXfs count="3">'
                .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
                .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                .'<xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
                .'</cellXfs>'
                .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
                .'</styleSheet>',
            'xl/worksheets/sheet1.xml' => $this->sheet($table, 12),
            'xl/worksheets/sheet2.xml' => $this->sheet($notesRows, 2),
        ]);
    }

    private function cells(array $values, bool $header = false, array $numbers = []): array
    {
        return array_map(static fn ($value, $index) => [
            'value' => $value,
            'bold' => $header,
            'number' => !$header && in_array($index, $numbers, true),
        ], $values, array_keys($values));
    }

    private function sheet(array $rows, int $width): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetViews><sheetView workbookViewId="0" showGridLines="0"/></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="15"/>'
            .'<cols><col min="1" max="'.$width.'" width="19" customWidth="1"/></cols>'
            .'<sheetData>';
        foreach ($rows as $i => $row) {
            $rowNumber = $i + 1;
            $xml .= '<row r="'.$rowNumber.'">';
            foreach ($row as $j => $cell) {
                $reference = $this->column($j + 1).$rowNumber;
                $raw = (string) ($cell['value'] ?? '');
                // Excel numeric precision is limited to 15 significant digits.
                if ($cell['number'] && preg_match('/^-?[0-9]{1,15}$/D', $raw)) {
                    $xml .= '<c r="'.$reference.'" s="2"><v>'.$raw.'</v></c>';
                } else {
                    // User-controlled supplier names must always be TEXT, not formulas.
                    $safe = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $raw);
                    $safe = htmlspecialchars($safe ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8');
                    $xml .= '<c r="'.$reference.'" t="inlineStr" s="'.($cell['bold'] ? 1 : 0).'">'
                        .'<is><t xml:space="preserve">'.$safe.'</t></is></c>';
                }
            }
            $xml .= '</row>';
        }
        return $xml.'</sheetData></worksheet>';
    }

    private function column(int $number): string
    {
        $result = '';
        while ($number > 0) {
            $number--;
            $result = chr(65 + $number % 26).$result;
            $number = intdiv($number, 26);
        }
        return $result;
    }

    /** Valid ZIP32 (stored entries); no PHP ZipArchive extension dependency. */
    private function zipStored(array $files): string
    {
        $body = '';
        $directory = '';
        foreach ($files as $name => $content) {
            $size = strlen($content);
            $crc = crc32($content);
            $offset = strlen($body);
            $nameLength = strlen($name);
            $body .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0,
                    $crc, $size, $size, $nameLength, 0).$name.$content;
            $directory .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20,
                0, 0, 0, 0, $crc, $size, $size, $nameLength, 0, 0, 0, 0, 0,
                $offset).$name;
        }
        $count = count($files);
        return $body.$directory.pack('VvvvvVVv', 0x06054b50, 0, 0, $count,
            $count, strlen($directory), strlen($body), 0);
    }
}
