<?php

namespace App\Services\OutletShopping;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * I22: self-contained OpenXML writer for Outlet Shopping Rekap Order.
 *
 * - Values come from existing read-only recap query (no recalculation).
 * - All user-controlled text is written as inline strings, never as formulas.
 * - Numeric cells preserve DECIMAL precision where Excel can safely represent it.
 * - No Composer or PHP ext-zip dependency. ZIP entries are uncompressed.
 */
final class OutletShoppingOrderRecapXlsxService
{
    public function download(
        array $rows,
        ?array $summary,
        array $filters,
        string $outletId,
        string $filename
    ): StreamedResponse {
        $binary = $this->renderBinary($rows, $summary, $filters, $outletId);

        return response()->streamDownload(static function () use ($binary): void {
            echo $binary;
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Public for isolated tests without Laravel DB or route initialization.
     * $rows accept stdClass or associative arrays exactly as the recap query returns.
     */
    public function renderBinary(array $rows, ?array $summary, array $filters, string $outletId): string
    {
        $mode = ($filters['mode'] ?? 'daily') === 'line' ? 'line' : 'daily';

        $columns = ['Tanggal Request', 'Outlet', 'Supplier'];
        if ($mode === 'line') {
            $columns[] = 'Nomor PO';
        }
        array_push(
            $columns,
            'SKU', 'Nama Item', 'Qty Order', 'Satuan Order',
            'Qty Satuan Terkecil', 'Satuan Terkecil',
            'Harga / Satuan Terkecil (IDR)', 'Harga Aktual Item (IDR)',
            $mode === 'line' ? 'Status PO' : 'Jumlah PO',
            'Validasi'
        );

        $table = [$this->row(array_map(static fn ($label) => [$label, 'header'], $columns))];
        foreach ($rows as $entry) {
            $item = (array) $entry;
            $cells = [
                [$item['order_date'] ?? '', 'text'],
                [$item['outlet_name'] ?? '', 'text'],
                [$item['supplier_name'] ?? '', 'text'],
            ];
            if ($mode === 'line') {
                $cells[] = [$item['po_number'] ?? '', 'text'];
            }
            array_push(
                $cells,
                [$item['sku_code'] ?? '', 'text'],
                [$item['item_name'] ?? '', 'text'],
                [$item['qty_order'] ?? null, 'qty'],
                [$item['order_uom'] ?? '', 'text'],
                [$item['qty_base'] ?? null, 'qty'],
                [$item['base_uom'] ?? '', 'text'],
                [$item['price_per_base'] ?? null, 'price'],
                [$item['actual_total_idr'] ?? null, 'money'],
                [$mode === 'line' ? ($item['po_status'] ?? '') : ($item['po_count'] ?? 0),
                    $mode === 'line' ? 'text' : 'integer'],
                [(int) ($item['invalid_line_count'] ?? 0) > 0
                    ? 'PERLU AUDIT: qty dasar/harga tidak valid' : 'OK', 'text']
            );
            $table[] = $this->row($cells);
        }

        $notes = [
            ['REKAP ORDER - FNB PURCHASING', ''],
            ['Tanggal dari', (string) ($filters['date_from'] ?? '')],
            ['Tanggal sampai', (string) ($filters['date_to'] ?? '')],
            ['Outlet ID (scope backend)', $outletId],
            ['Mode', $mode === 'line' ? 'Detail Baris PO' : 'Rekap Harian per Item'],
            ['Status PO', (string) ($filters['status'] ?? 'completed')],
            ['Supplier ID', (string) ($filters['supplier_id'] ?? '')],
            ['Pencarian', (string) ($filters['q'] ?? '')],
            ['Sumber tanggal', 'po.request_date, termasuk batas tanggal awal dan akhir'],
            ['Jumlah baris export', (string) count($rows)],
            ['Cakupan', 'Seluruh baris sesuai filter, bukan hanya halaman pagination'],
            ['Qty dan Harga', 'Snapshot nilai PO dari DB; tidak dihitung ulang di export'],
            ['Rekap Nominal', 'Harga aktual item = actual_line_total_idr; bukan termasuk pajak/ongkir/diskon header'],
            ['Rekonsiliasi', 'Jumlah grand total/header dihitung sekali per PO; tidak dikali jumlah item'],
            ['Pencarian aktif', trim((string) ($filters['q'] ?? '')) !== ''
                ? 'Ya: total header disembunyikan karena pencarian memfilter level item'
                : 'Tidak: gunakan rekonsiliasi header PO di bawah'],
            ['', ''],
        ];

        if ($summary !== null) {
            $notes = array_merge($notes, [
                ['REKONSILIASI HEADER PO', 'NILAI'],
                ['Jumlah PO', (string) ($summary['po_count'] ?? '0')],
                ['Subtotal Item (IDR)', (string) ($summary['subtotal_idr'] ?? '0')],
                ['Pajak Header (IDR)', (string) ($summary['tax_idr'] ?? '0')],
                ['Ongkir Header (IDR)', (string) ($summary['shipping_idr'] ?? '0')],
                ['Diskon Header (IDR)', (string) ($summary['discount_idr'] ?? '0')],
                ['Grand Total PO (IDR)', (string) ($summary['grand_total_idr'] ?? '0')],
            ]);
        } else {
            $notes[] = ['REKONSILIASI HEADER PO', 'Tidak ditampilkan karena pencarian baris aktif'];
        }

        $notesRows = [];
        foreach ($notes as $i => $note) {
            $labelStyle = $i === 0 || $note[0] === 'REKONSILIASI HEADER PO'
                ? 'header' : 'text';
            $valueStyle = $note[0] === 'Jumlah baris export' || $note[0] === 'Jumlah PO'
                ? 'integer'
                : (str_ends_with($note[0], '(IDR)') ? 'money' : 'text');

            $notesRows[] = $this->row([
                [(string) $note[0], $labelStyle],
                [$note[1], $valueStyle],
            ]);
        }

        $sheet1 = $this->sheet($table, count($columns), true);
        $sheet2 = $this->sheet($notesRows, 2, false);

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
                .'<sheets><sheet name="Rekap Order" sheetId="1" r:id="rId1"/>'
                .'<sheet name="Ringkasan" sheetId="2" r:id="rId2"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
                .'<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                .'</Relationships>',
            'xl/styles.xml' => $this->styles(),
            'xl/worksheets/sheet1.xml' => $sheet1,
            'xl/worksheets/sheet2.xml' => $sheet2,
        ]);
    }

    /** @param array<int, array{0: mixed, 1: string}> $cells */
    private function row(array $cells): array
    {
        return array_map(static fn ($cell) => [
            'value' => $cell[0],
            'style' => $cell[1],
        ], $cells);
    }

    private function sheet(array $rows, int $columns, bool $filter): string
    {
        $last = max(count($rows), 1);
        $end = $this->column($columns).$last;
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<dimension ref="A1:'.$end.'"/>'
            .'<sheetViews><sheetView workbookViewId="0" showGridLines="0">'
            .($filter ? '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>' : '')
            .'</sheetView></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="17"/>'
            .'<cols><col min="1" max="'.$columns.'" width="'.($filter ? 21 : 36).'" customWidth="1"/></cols>'
            .'<sheetData>';
        foreach ($rows as $rowIndex => $row) {
            $number = $rowIndex + 1;
            $xml .= '<row r="'.$number.'"'.($rowIndex === 0 ? ' ht="25" customHeight="1"' : '').'>';
            foreach ($row as $columnIndex => $cell) {
                $ref = $this->column($columnIndex + 1).$number;
                $type = $cell['style'] ?? 'text';
                $raw = $cell['value'] === null ? '' : (string) $cell['value'];

                $style = match ($type) {
                    'header' => 1,
                    'integer' => 2,
                    'qty' => 3,
                    'money' => 4,
                    'price' => 5,
                    default => 0,
                };

                // Excel has at most 15 significant digits. Larger decimals remain TEXT.
                if ($raw !== '' && in_array($type, ['integer', 'qty', 'money', 'price'], true)
                    && $this->canBeExcelNumber($raw)) {
                    $xml .= '<c r="'.$ref.'" s="'.$style.'"><v>'.$raw.'</v></c>';
                } else {
                    // Explicit inline string prevents formulas, hyperlinks and DDE execution.
                    $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $raw) ?? '';
                    $safe = htmlspecialchars($clean, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
                    $xml .= '<c r="'.$ref.'" t="inlineStr" s="'.$style.'">'
                        .'<is><t xml:space="preserve">'.$safe.'</t></is></c>';
                }
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData>';
        if ($filter) {
            $xml .= '<autoFilter ref="A1:'.$end.'"/>';
        }
        return $xml.'</worksheet>';
    }

    private function canBeExcelNumber(string $value): bool
    {
        if (! preg_match('/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $value)) {
            return false;
        }
        $significant = ltrim(str_replace('.', '', ltrim($value, '-')), '0');
        return strlen($significant) <= 15;
    }

    private function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="3">'
            .'<numFmt numFmtId="164" formatCode="#,##0.########"/>'
            .'<numFmt numFmtId="165" formatCode="#,##0.00"/>'
            .'<numFmt numFmtId="166" formatCode="#,##0.####"/>'
            .'</numFmts>'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font>'
            .'<font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="3"><fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF1E3A8A"/><bgColor indexed="64"/></patternFill></fill>'
            .'</fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="6">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
            .'<xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="166" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';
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

    private function zipStored(array $files): string
    {
        $body = '';
        $directory = '';
        foreach ($files as $name => $content) {
            $size = strlen($content);
            $crc = crc32($content);
            $offset = strlen($body);
            $length = strlen($name);
            $body .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0,
                $crc, $size, $size, $length, 0).$name.$content;
            $directory .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0,
                0, 0, 0, $crc, $size, $size, $length, 0, 0, 0, 0, 0,
                $offset).$name;
        }
        $count = count($files);
        return $body.$directory.pack('VvvvvVVv', 0x06054b50, 0, 0,
            $count, $count, strlen($directory), strlen($body), 0);
    }
}
