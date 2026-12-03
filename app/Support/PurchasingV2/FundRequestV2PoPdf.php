<?php

declare(strict_types=1);

namespace App\Support\PurchasingV2;

use DomainException;
use Throwable;

/**
 * I23: legacy-styled A4 PO, derived exclusively from the issued PRv2 PO snapshot.
 *
 * The controller/service must authorize the request, PT and document before render().
 * No legacy purchases, current vendor master, bank master or GL tables are queried.
 * This renderer does not change an approval, create a transfer or post an entry.
 */
final class FundRequestV2PoPdf
{
    private const W = 595.28;
    private const H = 841.89;
    private const L = 45.0;
    private const R = 550.0;
    private const OLIVE = '0.60 0.65 0.16';
    private const INK = '0.15 0.16 0.14';
    /** @var list<list<string>> */
    private array $pages = [];
    private int $page = 0;
    private ?string $logo = null;
    private int $logoWidth = 0;
    private int $logoHeight = 0;

    public function render(object $order): string
    {
        $items = $this->snapshot($order->item_snapshot ?? null, 'item_snapshot');
        $review = $this->snapshot($order->review_snapshot ?? null, 'review_snapshot');
        if (!array_is_list($items) || !$items) {
            throw new DomainException('Snapshot item PO tidak valid.');
        }
        if (!in_array(strtoupper(trim((string) ($order->status ?? ''))), ['ISSUED', 'RELEASED'], true)) {
            throw new DomainException('PDF PO hanya tersedia setelah PO diterbitkan.');
        }
        if (trim((string) ($order->order_number ?? '')) === '' || trim((string) ($order->company_code ?? '')) === '') {
            throw new DomainException('Identitas PO tidak lengkap.');
        }
        $company = $this->company((string) $order->company_code);
        $this->pages = [];
        $this->prepareLogo();
        $this->newPage($order, $review, $company, false);
        $y = $this->tableHeader(552.0);

        foreach ($items as $index => $item) {
            if (!is_array($item)) throw new DomainException('Baris item PO tidak valid.');
            $names = $this->wrap((string) ($item['name'] ?? '-'), 48);
            $notes = trim((string) ($item['notes'] ?? '')) !== ''
                ? $this->wrap('Catatan: ' . $item['notes'], 55) : [];
            // Very long descriptions are laid out in bounded, continued row chunks;
            // no silent truncation of the names/notes in the persisted snapshot.
            $textLines = array_merge(array_map(static fn ($s) => ['text' => $s, 'note' => false], $names),
                array_map(static fn ($s) => ['text' => $s, 'note' => true], $notes));
            if (!$textLines) $textLines = [['text' => '-', 'note' => false]];
            $part = 0;
            do {
                if ($y < 175) {
                    $this->newPage($order, $review, $company, true);
                    $y = $this->tableHeader(737.0);
                }
                $capacity = max(1, (int) floor(($y - 175 - 17) / 12));
                $chunk = array_splice($textLines, 0, $capacity);
                $height = max(29, 17 + count($chunk) * 12);
                $this->fill(self::L, $y - $height, 505, $height,
                    ($index % 2) === 0 ? '0.972 0.977 0.949' : '1 1 1');
                $this->line(self::L, $y - $height, self::R, $y - $height, '0.80 0.83 0.75', 0.45);
                $this->text(52, $y - 17, $part === 0 ? (string) ($item['line_no'] ?? ($index + 1)) : '...', 8.8);
                foreach ($chunk as $i => $line) {
                    $this->text(87, $y - 17 - 12 * $i, $line['text'], $line['note'] ? 7.8 : 8.5,
                        false, $line['note'] ? '0.40 0.43 0.38' : self::INK);
                }
                if ($part === 0) {
                    $this->right(365, $y - 17, $this->qty((string) ($item['qty'] ?? '')), 8.2);
                    $this->text(375, $y - 17, (string) ($item['uom'] ?? ''), 8.2, false);
                    $this->right(475, $y - 17, $this->money((string) ($item['unit_price'] ?? '0')), 8.1);
                    $this->right(543, $y - 17, $this->money((string) ($item['line_total'] ?? '0')), 8.1, true);
                }
                $y -= $height;
                $part++;
            } while ($textLines);
        }

        // Last page reserves room for the legacy subtotal/total and two finance approvals.
        if ($y < 303) {
            $this->newPage($order, $review, $company, true);
            $y = 729;
        }
        $this->totalsAndSignatures($order, $review, $company, $y);
        return $this->buildPdf($order);
    }

    /** @return array<mixed> */
    private function snapshot(mixed $data, string $name): array
    {
        if (is_array($data)) return $data;
        try {
            $result = json_decode((string) $data, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            throw new DomainException('Snapshot PO tidak valid: ' . $name, previous: $e);
        }
        if (!is_array($result)) throw new DomainException('Snapshot PO tidak valid: ' . $name);
        return $result;
    }

    /** @return array{legal:string,address:string,phone:string,email:string,brand:string} */
    private function company(string $code): array
    {
        return match (strtoupper(trim($code))) {
            'BKJB' => [
                'legal' => 'PT. Bhinneka Karya Jaya Bersama',
                'address' => 'Jl. Candi Penataran No. 43C, Malang, Jawa Timur',
                'phone' => '+62822 3461 7007', 'email' => 'jayagroupcompany@gmail.com', 'brand' => 'TOKO KOPI JAYA',
            ],
            'MDMF' => [
                'legal' => 'PT. Minuman Dan Makanan Favoritmu',
                'address' => 'Jl. Candi Penataran No. 43C, Malang, Jawa Timur',
                'phone' => '+62822 3461 7007', 'email' => 'ptmdmf@gmail.com', 'brand' => 'TOKO KOPI JAYA',
            ],
            default => [
                'legal' => 'PT ' . $this->flat($code, 24), 'address' => 'Alamat mengikuti master perusahaan',
                'phone' => '-', 'email' => '-', 'brand' => 'ERP BACKOFFICE',
            ],
        };
    }

    private function prepareLogo(): void
    {
        $this->logo = null;
        $path = dirname(__DIR__, 3) . '/resources/purchasing_v2/i23_finance_chamber_logo.jpg';
        if (!is_file($path)) return;
        $image = @getimagesize($path);
        if (!is_array($image) || ($image[2] ?? null) !== IMAGETYPE_JPEG) return;
        $content = @file_get_contents($path);
        if (!is_string($content) || strlen($content) > 220000) return;
        $this->logo = $content;
        $this->logoWidth = (int) $image[0];
        $this->logoHeight = (int) $image[1];
    }

    /** @param array<mixed> $review */
    private function newPage(object $order, array $review, array $company, bool $continued): void
    {
        $this->page = count($this->pages);
        $this->pages[] = [];
        if ($this->logo !== null) {
            $this->command('q 177 0 0 39 45 760 cm /Im1 Do Q');
        } else {
            $this->text(46, 787, $company['brand'], 16.5, true, self::OLIVE);
        }
        $title = match (strtoupper((string) ($order->category_code ?? ''))) {
            'SERVICE' => 'SERVICE ORDER',
            'TRANSPORT_ACCOMMODATION' => 'TRANSPORT ORDER',
            'RESEARCH_TRAINING' => 'TRAINING ORDER',
            default => 'PURCHASE ORDER',
        };
        $this->text(358, 792, $title, 14, true);
        $this->text(358, 773, (string) $order->order_number, 8.5, true);
        $this->text(358, 757, $continued ? 'LANJUTAN / ITEM PO' : 'PO PRv2  |  FINANCE APPROVED', 7.8);
        $this->line(self::L, 748, self::R, 748, self::OLIVE, 1.15);
        if ($continued) {
            $this->text(45, 731, $company['legal'] . '  |  PT: ' . (string) $order->company_code, 8.9, true);
            return;
        }

        // Legacy PO's company/date/PO/PR metadata grid.
        $this->text(45, 730, 'PERUSAHAAN', 8.2, true, '0.46 0.50 0.23');
        $this->text(45, 713, $company['legal'], 10.0, true);
        $this->text(45, 698, $company['address'], 8.0);
        $this->text(45, 684, $company['phone'] . '  |  ' . $company['email'], 7.9);
        $this->text(357, 729, 'TANGGAL TERBIT', 8.1, false, '0.43 0.45 0.40');
        $this->text(357, 715, $this->date($order->issued_at ?? null), 9.2, true);
        $this->text(357, 693, 'REFERENSI PR', 8.0, false, '0.43 0.45 0.40');
        $this->text(357, 679, (string) ($review['request_number'] ?? '-'), 8.4, true);

        $this->fill(45, 609, 505, 56, '0.951 0.959 0.924');
        $this->text(53, 649, 'VENDOR / PENYEDIA', 8, true, '0.42 0.46 0.19');
        // No supplier/vendor exists in the issued PO snapshot: do not invent one.
        $this->text(53, 634, 'Belum ditetapkan pada snapshot PO', 8.5, true);
        $this->text(53, 620, 'Dokumen internal Pengajuan Dana PRv2', 7.7);
        $this->text(290, 649, 'SHIP TO / SCOPE', 8, true, '0.42 0.46 0.19');
        $scope = strtoupper((string) ($review['scope_type'] ?? 'COMPANY')) === 'OUTLET'
            ? 'Outlet ID: ' . (string) ($review['outlet_id'] ?? '-')
            : 'Perusahaan: ' . (string) $order->company_code;
        $this->text(290, 634, $scope, 8.6, true);
        $this->text(290, 620, 'Chamber: ' . str_replace('_', ' ', (string) ($order->source_chamber ?? '-')), 8.0);

        // Legacy's shipping/terms strip adapted to fields actually present in PRv2.
        $this->text(46, 592, 'TANGGAL DIBUTUHKAN', 7.7);
        $this->text(46, 578, $this->date($review['needed_on'] ?? null), 8.4, true);
        $this->text(236, 592, 'ESTIMASI PEMBAYARAN', 7.7);
        $this->text(236, 578, $this->date($review['estimated_payment_on'] ?? null), 8.4, true);
        $this->text(430, 592, 'MATA UANG / STATUS', 7.7);
        $this->text(430, 578, 'IDR / ' . (string) $order->status, 8.4, true);
    }

    private function tableHeader(float $top): float
    {
        $this->fill(45, $top - 27, 505, 27, '0.932 0.943 0.880');
        $this->text(51, $top - 17, 'ITEM #', 8.4, true);
        $this->text(87, $top - 17, 'DESKRIPSI', 8.4, true);
        $this->right(365, $top - 17, 'QTY', 8.4, true);
        $this->text(375, $top - 17, 'UOM', 8.4, true);
        $this->right(475, $top - 17, 'HARGA UNIT', 8.4, true);
        $this->right(543, $top - 17, 'TOTAL', 8.4, true);
        $this->line(45, $top - 27, 550, $top - 27, self::OLIVE, 1.0);
        return $top - 27;
    }

    /** @param array<mixed> $review */
    private function totalsAndSignatures(object $order, array $review, array $company, float $top): void
    {
        $this->line(45, $top - 9, 550, $top - 9, self::OLIVE, 0.9);
        $this->text(352, $top - 28, 'Subtotal estimasi', 8.4);
        $this->right(542, $top - 28, $this->money((string) $order->estimated_total), 9.3, true);
        $this->text(352, $top - 45, 'Pajak / pengiriman', 8.1);
        $this->right(542, $top - 45, 'Belum dirinci', 8.1);
        $this->fill(350, $top - 83, 200, 29, '0.937 0.949 0.895');
        $this->text(358, $top - 73, 'TOTAL PO (IDR)', 8.8, true);
        $this->right(542, $top - 73, $this->money((string) $order->estimated_total), 10.0, true);

        $fund = is_array($review['funding_account'] ?? null) ? $review['funding_account'] : [];
        $this->text(45, $top - 37, 'SUMBER DANA / COA', 8.0, true, '0.42 0.46 0.19');
        $this->text(45, $top - 51, (string) ($fund['name'] ?? '-'), 8.2);
        $this->text(45, $top - 65, 'COA: ' . (string) ($fund['finance_coa_code'] ?? '-'), 8.0);
        $this->text(45, $top - 80, 'Pemohon: ' . (string) ($review['requester_name'] ?? '-'), 8.0);
        $this->text(45, $top - 93, 'NISJ: ' . (string) ($review['requester_nisj'] ?? '-'), 7.9);

        // ERP_RA_V1_I19A: four approvers, display names/NISJ, never user ULIDs.
        $signY = $top - 119;
        $this->line(45, $signY + 4, 550, $signY + 4, '0.80 0.82 0.76', 0.65);
        $signers = is_array($order->i19_signers ?? null) ? $order->i19_signers : [];
        $columns = [
            [45, 'DIAJUKAN OLEH', 'Requester / Pemohon', 'requester'],
            [172, 'DISETUJUI OLEH', 'Executive Chamber', 'executive'],
            [299, 'DIREVIEW OLEH', 'Finance Reviewer', 'reviewer'],
            [426, 'DIAPPROVE OLEH', 'Finance Approver', 'approver'],
        ];
        foreach ($columns as [$x, $title, $position, $role]) {
            $person = is_array($signers[$role] ?? null) ? $signers[$role] : [];
            if ($role === 'requester' && !$person) {
                $person = ['name' => $review['requester_name'] ?? '-', 'nisj' => $review['requester_nisj'] ?? '-'];
            }
            $this->text($x, $signY - 12, $title, 7.55, true);
            $this->text($x, $signY - 25, $position, 7.25);
            $this->line($x, $signY - 78, $x + 118, $signY - 78, '0.39 0.41 0.37', 0.7);
            $name = trim((string) ($person['name'] ?? '-'));
            $nameLines = $this->wrap($name !== '' ? $name : '-', 25);
            $this->text($x, $signY - 91, $nameLines[0] ?? '-', 7.3, true);
            if (count($nameLines) > 1) {
                $this->text($x, $signY - 102, $this->flat(implode(' ', array_slice($nameLines, 1)), 26), 7.0);
            }
            $this->text($x, $signY - 114, 'NISJ: ' . (string) ($person['nisj'] ?? '-'), 7.15);
        }
        $footer = $signY - 146;
        if ($footer > 67) {
            $this->line(45, $footer + 6, 550, $footer + 6, '0.75 0.78 0.68', 0.5);
            $this->text(45, $footer - 8, $company['legal'], 8.0, true);
            $this->text(45, $footer - 21, $company['address'], 7.4);
            $this->text(350, $footer - 8, $company['phone'], 7.8);
            $this->text(350, $footer - 21, $company['email'], 7.5);
        }
    }

    private function command(string $cmd): void { $this->pages[$this->page][] = $cmd; }
    private function fill(float $x, float $y, float $w, float $h, string $rgb): void
    {
        $this->command(sprintf('q %s rg %.2F %.2F %.2F %.2F re f Q', $rgb, $x, $y, $w, $h));
    }
    private function line(float $x1, float $y1, float $x2, float $y2, string $rgb, float $w): void
    {
        $this->command(sprintf('q %s RG %.2F w %.2F %.2F m %.2F %.2F l S Q', $rgb, $w, $x1, $y1, $x2, $y2));
    }
    private function text(float $x, float $y, string $label, float $size, bool $bold = false,
        string $rgb = self::INK): void
    {
        $this->command(sprintf('BT %s rg /%s %.2F Tf %.2F %.2F Td (%s) Tj ET',
            $rgb, $bold ? 'F2' : 'F1', $size, $x, $y, $this->escape($this->flat($label, 180))));
    }
    private function right(float $right, float $y, string $label, float $size, bool $bold = false): void
    {
        // Approximate Helvetica advance for numerals and simple currency labels.
        // Keep within its fixed numeric column and right-edge even at 18-digit values.
        $label = $this->flat($label, 40);
        $width = 0.0;
        foreach (str_split($label) as $ch) {
            $width += (str_contains('0123456789', $ch) ? 0.556 :
                (str_contains(' .,:', $ch) ? 0.28 : 0.58)) * $size;
        }
        $this->text(max(40, $right - $width), $y, $label, $size, $bold);
    }
    private function wrap(string $text, int $width): array
    {
        $value = $this->flat($text, 10000);
        return $value === '' ? [] : explode("\n", wordwrap($value, $width, "\n", true));
    }
    private function flat(string $text, int $max): string
    {
        $value = (string) @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        $value = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value) ?? '';
        return substr(trim((string) (preg_replace('/\s+/', ' ', $value) ?? '')), 0, $max);
    }
    private function escape(string $value): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $value);
    }
    private function qty(string $value): string
    {
        $raw = trim($value);
        return str_contains($raw, '.') ? rtrim(rtrim($raw, '0'), '.') : $raw;
    }
    private function money(string $value): string
    {
        if (!preg_match('/^\d{1,18}(?:\.\d{1,2})?$/D', trim($value))) return '-';
        [$whole, $decimal] = array_pad(explode('.', $value, 2), 2, '');
        return (preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $whole) ?? $whole)
            . ',' . str_pad($decimal, 2, '0');
    }
    private function date(mixed $value): string
    {
        if ($value === null || trim((string) $value) === '') return '-';
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', (string) $value)) {
            return substr((string) $value, 8, 2) . '/' . substr((string) $value, 5, 2)
                . '/' . substr((string) $value, 0, 4);
        }
        try {
            return (new \DateTimeImmutable((string) $value))
                ->setTimezone(new \DateTimeZone('Asia/Jakarta'))->format('d/m/Y');
        } catch (Throwable) {
            return '-';
        }
    }

    private function buildPdf(object $order): string
    {
        $withImage = $this->logo !== null;
        $first = $withImage ? 6 : 5;
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        if ($withImage) {
            $objects[5] = '<< /Type /XObject /Subtype /Image /Width ' . $this->logoWidth
                . ' /Height ' . $this->logoHeight . ' /ColorSpace /DeviceRGB /BitsPerComponent 8'
                . ' /Filter /DCTDecode /Length ' . strlen($this->logo) . " >>\nstream\n"
                . $this->logo . "\nendstream";
        }
        $kids = [];
        $total = count($this->pages);
        foreach ($this->pages as $i => $commands) {
            $pageId = $first + $i * 2;
            $contentId = $pageId + 1;
            $kids[] = $pageId . ' 0 R';
            $commands[] = sprintf('BT 0.43 0.45 0.41 rg /F1 7.5 Tf 45 42 Td (%s) Tj ET',
                $this->escape($this->flat((string) $order->order_number . '  |  Halaman ' . ($i + 1) . '/' . $total, 70)));
            $commands[] = 'BT 0.43 0.45 0.41 rg /F1 7.2 Tf 350 42 Td (PO internal - bukan bukti transfer / jurnal GL) Tj ET';
            $stream = implode("\n", $commands) . "\n";
            $resource = '/Font << /F1 3 0 R /F2 4 0 R >>'
                . ($withImage ? ' /XObject << /Im1 5 0 R >>' : '');
            $objects[$pageId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << %s >> /Contents %d 0 R >>',
                self::W, self::H, $resource, $contentId);
            $objects[$contentId] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "endstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $total . ' >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];
        foreach ($objects as $id => $obj) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $obj . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach (array_keys($objects) as $id) $pdf .= sprintf('%010d 00000 n ', $offsets[$id]) . "\n";
        return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n"
            . "startxref\n" . $xref . "\n%%EOF\n";
    }
}
