<?php

namespace App\Services\OutletShopping;

use Symfony\Component\HttpFoundation\StreamedResponse;

/** Minimal two-sheet OpenXML writer, matching the existing FnB XLSX exports. */
final class OutletShoppingItemSupplierRecapXlsxService
{
    public function download(array $rows, array $summary, array $filters, ?string $outletId,
        string $filename): StreamedResponse
    {
        $bytes = $this->renderBinary($rows, $summary, $filters, $outletId);
        return response()->streamDownload(static function () use ($bytes): void { echo $bytes; },
            $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ]);
    }

    /** Public to permit isolated XLSX integrity and formula-injection tests. */
    public function renderBinary(array $rows, array $summary, array $filters, ?string $outletId): string
    {
        $detail = ($filters['mode'] ?? 'summary') === 'detail';
        $headers = ['Supplier', 'ID Supplier', 'Outlet', 'SKU', 'Nama Item',
            'Satuan', 'Status PO', 'Jumlah PO', 'Qty Order', 'Qty GR Tercatat',
            'Nominal Aktual Item (IDR)', 'Baris Belum Dinilai',
            'Tanggal PO Awal', 'Tanggal PO Terakhir'];
        if ($detail) array_splice($headers, 7, 0, ['Nomor PO']);
        $table = [$this->cells($headers, true)];
        foreach ($rows as $entry) {
            $r = (array) $entry;
            $values = [
                (string) ($r['supplier_name'] ?? ''), (string) ($r['supplier_id'] ?? ''),
                (string) ($r['outlet_name'] ?? ''), (string) ($r['sku_code'] ?? ''),
                (string) ($r['item_name'] ?? ''), (string) ($r['order_uom'] ?? ''),
                (string) ($r['po_status'] ?? ''),
            ];
            if ($detail) $values[] = (string) ($r['po_number'] ?? '');
            array_push($values,
                (string) ($r['po_count'] ?? '0'), (string) ($r['qty_order'] ?? '0'),
                (string) ($r['qty_received'] ?? '0'),
                $r['actual_total_idr'] === null ? '' : (string) $r['actual_total_idr'],
                (string) ($r['unpriced_lines'] ?? '0'),
                (string) ($detail ? ($r['order_date'] ?? '') : ($r['first_order_date'] ?? '')),
                (string) ($detail ? ($r['order_date'] ?? '') : ($r['last_order_date'] ?? ''))
            );
            $table[] = $this->cells($values, false,
                $detail ? [8, 9, 10, 11, 12] : [7, 8, 9, 10, 11],
                $detail ? [9, 10] : [8, 9]);
        }
        $notes = [
            ['REKAP PER ITEM - FNB PURCHASING', ''],
            ['Periode Dari', (string) ($filters['date_from'] ?? '')],
            ['Periode Sampai', (string) ($filters['date_to'] ?? '')],
            ['Scope Outlet', $outletId === null ? 'SEMUA OUTLET (scope backend)' : $outletId],
            ['Status PO', (string) ($filters['status'] ?? 'all')],
            ['Mode', $detail ? 'Detail PO per item' : 'Ringkasan per item/supplier/outlet/status'],
            ['Supplier ID', (string) ($filters['supplier_id'] ?? '')],
            ['SKU ID', (string) ($filters['sku_id'] ?? '')],
            ['Pencarian', (string) ($filters['q'] ?? '')],
            ['Basis Tanggal', 'po.request_date (inklusif)'],
            ['Kuantitas', 'Qty Order dan Qty GR tercatat mengikuti satuan baris PO; tidak menjumlahkan antar-SKU/satuan'],
            ['Qty GR Tercatat', 'Berdasarkan fnb_os_goods_receipt_items; staging belum difinalisasi tidak dihitung'],
            ['Nilai Item', 'SUM actual_line_total_idr; belum termasuk pajak/ongkir/diskon header PO'],
            ['Total Tanpa Harga', 'NULL tetap dibedakan dari nilai nol'],
            ['Jumlah Baris XLSX', (string) count($rows)],
            ['', ''],
            ['Supplier', (string) ($summary['supplier_count'] ?? 0)],
            ['SKU', (string) ($summary['sku_count'] ?? 0)],
            ['Outlet', (string) ($summary['outlet_count'] ?? 0)],
            ['Jumlah PO', (string) ($summary['po_count'] ?? 0)],
            ['Jumlah Line Item', (string) ($summary['line_count'] ?? 0)],
            ['Baris Belum Dinilai', (string) ($summary['unpriced_lines'] ?? 0)],
            ['Total Aktual Item (IDR)', $summary['actual_total_idr'] === null ? 'BELUM ADA HARGA' : (string) $summary['actual_total_idr']],
        ];
        $notesRows = [];
        foreach ($notes as $i => $note) $notesRows[] = $this->cells($note, $i === 0,
            in_array($i, [16, 17, 18, 19, 20, 21, 22], true) && $i !== 22 ? [1] : []);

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
                .'<sheets><sheet name="Rekap per Item" sheetId="1" r:id="rId1"/>'
                .'<sheet name="Keterangan" sheetId="2" r:id="rId2"/></sheets></workbook>',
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
                .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/></cellStyleXfs>'
                .'<cellXfs count="4">'
                .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
                .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                .'<xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
                .'<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
                .'</cellXfs>'
                .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
                .'</styleSheet>',
            'xl/worksheets/sheet1.xml' => $this->sheet($table, count($headers)),
            'xl/worksheets/sheet2.xml' => $this->sheet($notesRows, 2),
        ]);
    }

    private function cells(array $values, bool $header = false, array $numbers = [], array $decimals = []): array
    {
        return array_map(static fn ($value, $index) => [
            'value' => $value,
            'bold' => $header,
            'number' => !$header && in_array($index, $numbers, true),
            'decimal' => !$header && in_array($index, $decimals, true),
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
                if ($cell['number'] && preg_match('/^-?(?:[0-9]+)(?:\.[0-9]+)?$/D', $raw)
                    && strlen(preg_replace('/[^0-9]/', '', $raw)) <= 15) {
                    $style = !empty($cell['decimal']) ? 3 : 2;
                    $xml .= '<c r="'.$reference.'" s="'.$style.'"><v>'.$raw.'</v></c>';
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
