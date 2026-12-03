<?php

declare(strict_types=1);

namespace App\Support\PurchasingV2;

use App\Models\PurchasingV2\FundRequestV2;
use Throwable;

/**
 * I08 — A4 Purchase Requisition based on the first-generation Purchasing PR template.
 *
 * Read-only renderer. All callers MUST authorize the document before invoking render().
 * The Executive name is only shown after a persisted APPROVE decision; a missing or
 * rejected approval is never represented as a signed document.
 * Does not add a Composer dependency, write to the DB, or change workflow state.
 */
final class FundRequestV2PrPdf
{
    private const PAGE_W = 595.28;
    private const PAGE_H = 841.89;
    private const LEFT = 45.0;
    private const RIGHT = 550.0;

    /** @var list<list<string>> */
    private array $pages = [];
    private int $current = 0;
    private ?string $logoBytes = null;
    private int $logoWidth = 0;
    private int $logoHeight = 0;

    public function render(FundRequestV2 $request): string
    {
        // A single approval-task lookup. Uses the latest Executive round to avoid
        // accidentally printing an earlier signature on a later rejected round.
        $latest = $request->approvalTasks()->where('step_code', 'EXECUTIVE')
            ->orderByDesc('round_no')->orderByDesc('created_at')->first();
        $approved = $latest !== null
            && (string) $latest->status === 'APPROVED'
            && (string) $latest->decision === 'APPROVE'
            && $latest->decided_at !== null;
        $actor = $approved ? (array) ($latest->actor_snapshot ?? []) : [];
        $executiveName = $approved ? $this->flat((string) ($actor['name'] ?? ''), 39) : '';
        $executiveNisj = $approved ? $this->flat((string) ($actor['nisj'] ?? ''), 22) : '';
        $approvedAt = $approved ? $this->date($latest->decided_at, true) : '';

        $context = (array) ($request->context_snapshot ?? []);
        $company = $this->company((string) $request->company_code);
        $category = FundRequestV2Contract::category((string) $request->category_code);
        $this->pages = [];
        $this->prepareLogo();
        $this->newPage($request, $company, false);
        $y = $this->tableHeader(568);
        $totals = [];
        foreach ($request->items as $item) {
            $names = $this->wrap((string) $item->item_name, 51);
            $itemNotes = trim((string) $item->notes) !== ''
                ? $this->wrap('Catatan: ' . (string) $item->notes, 64) : [];
            $height = max(32, 18 + 12 * count($names) + 10 * count($itemNotes));
            if ($y - $height < 170) {
                $this->newPage($request, $company, true);
                $y = $this->tableHeader(738);
            }
            $this->fill(45, $y - $height, 505, $height, count($this->pages) % 2 === 0 ? '0.98 0.985 0.963' : '1 1 1');
            $this->line(45, $y - $height, 550, $y - $height, '0.81 0.83 0.75', 0.45);
            $this->text(53, $y - 18, (string) $item->line_no, 9.0, false);
            foreach ($names as $i => $name) $this->text(90, $y - 18 - 12 * $i, $name, 9.0);
            foreach ($itemNotes as $i => $note) {
                $this->text(90, $y - 18 - 12 * count($names) - 10 * $i, $note, 7.9, false, '0.41 0.43 0.39');
            }
            $this->text(400, $y - 18, $this->qty((string) $item->qty), 9, false);
            $this->text(467, $y - 18, $this->flat((string) $item->uom, 14), 9, false);
            $y -= $height;
            if ($item->estimated_total !== null) $totals[] = (string) $item->estimated_total;
        }

        $this->line(45, $y - 10, 550, $y - 10, '0.57 0.63 0.13', 1.2);
        $y -= 27;
        $estimateText = !empty($category['requester_estimate_required'])
            ? 'IDR ' . $this->money(FundRequestV2Estimate::sum($totals))
            : 'Menunggu estimasi General Affair';
        $this->text(45, $y, 'TOTAL ESTIMASI', 9.2, true);
        $this->text(167, $y, $estimateText, 9.2, true);
        $y -= 20;
        $this->text(45, $y, 'Kategori: ' . $this->flat((string) $category['label'], 40), 8.5);
        $this->text(313, $y, 'Status: ' . $this->flat((string) $request->status, 31), 8.5);
        $y -= 18;
        if (trim((string) ($context['needed_on'] ?? '')) !== '') {
            if ($y < 170) { $this->newPage($request, $company, true); $y = 716; }
            $this->text(45, $y, 'Tanggal kebutuhan: ' . $this->flat((string) $context['needed_on'], 10), 8.5, true);
            $y -= 17;
        }
        if (trim((string) ($context['ga_ticket_reference'] ?? '')) !== '') {
            $this->text(45, $y, 'Referensi GA: ' . $this->flat((string) $context['ga_ticket_reference'], 60), 8.3);
            $y -= 17;
        }

        $noteRows = $this->wrap((string) ($context['request_note'] ?? ''), 100);
        if (!$noteRows) $noteRows = ['-'];
        if ($y < 170) {
            $this->newPage($request, $company, true);
            $y = 716;
        }
        $this->text(45, $y, '* NOTE / KETERANGAN PENGAJU', 9.3, true);
        $y -= 17;
        foreach ($noteRows as $note) {
            if ($y < 175) {
                $this->newPage($request, $company, true);
                $y = 715;
                $this->text(45, $y, '* NOTE / KETERANGAN (LANJUTAN)', 9.3, true);
                $y -= 17;
            }
            $this->text(47, $y, $note, 8.6);
            $y -= 11.3;
        }

        if ($y < 235) {
            $this->newPage($request, $company, true);
            $y = 683;
        }
        $this->signatures($request, $y - 16, $approved, $executiveName, $executiveNisj, $approvedAt);
        return $this->buildPdf($request);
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
                'legal' => 'PT ' . $this->flat($code, 22), 'address' => 'Alamat mengikuti master perusahaan',
                'phone' => '-', 'email' => '-', 'brand' => 'ERP BACKOFFICE',
            ],
        };
    }

    private function prepareLogo(): void
    {
        $this->logoBytes = null;
        $path = dirname(__DIR__, 3) . '/resources/purchasing_v2/i08_finance_chamber_logo.jpg';
        if (!is_file($path)) return;
        $info = @getimagesize($path);
        if (!is_array($info) || ($info[2] ?? null) !== IMAGETYPE_JPEG) return;
        $bytes = @file_get_contents($path);
        if (!is_string($bytes) || strlen($bytes) > 180000) return;
        $this->logoBytes = $bytes;
        $this->logoWidth = (int) $info[0];
        $this->logoHeight = (int) $info[1];
    }

    private function newPage(FundRequestV2 $request, array $company, bool $continued): void
    {
        $this->current = count($this->pages);
        $this->pages[] = [];
        // Header based on PurchasingFundRequestPrintPage.vue (v1 visual template).
        if ($this->logoBytes !== null) {
            $this->command('q 176 0 0 39 43 757 cm /Im1 Do Q');
        } else {
            $this->text(45, 780, 'TOKO KOPI JAYA', 17, true, '0.58 0.63 0.11');
        }
        $this->text(355, 795, $continued ? 'PURCHASE REQUISITION' : 'PURCHASE REQUISITION', 14.1, true);
        $this->text(355, 778, $this->flat((string) $request->request_number, 38), 8.2, false, '0.31 0.33 0.29');
        $this->text(355, 764, $continued ? 'LAMPIRAN / LANJUTAN PR' : 'PENGAJUAN DANA  |  BUKAN PURCHASE ORDER', 7.8);
        $this->line(45, 743, 550, 743, '0.59 0.64 0.16', 1.15);

        if ($continued) {
            $this->text(45, 727, $company['legal'] . '  /  ' . $this->flat((string) $request->company_code, 10), 9.2, true);
            return;
        }
        $this->text(45, 724, 'PERUSAHAAN', 8.3, true, '0.50 0.54 0.22');
        $this->text(45, 708, $company['legal'], 10.3, true);
        $this->text(45, 694, $company['address'], 8.0);
        $this->text(45, 680, $company['email'] . '  |  ' . $company['phone'], 8.0);
        $this->text(362, 719, 'Tanggal Submit', 8.0, false, '0.43 0.45 0.40');
        $this->text(362, 706, $this->date($request->submitted_at, true), 9, true);
        $this->text(362, 686, 'Nomor PR', 8.0, false, '0.43 0.45 0.40');
        $this->text(362, 673, $this->flat((string) $request->request_number, 29), 8.3, true);
        $this->fill(45, 606, 505, 50, '0.953 0.960 0.930');
        $scope = strtoupper((string) $request->scope_type) === 'OUTLET'
            ? 'Outlet / ' . $this->flat((string) $request->outlet_id, 33)
            : 'Perusahaan / ' . $this->flat((string) $request->company_code, 16);
        $this->text(54, 640, 'SHIP TO / SCOPE', 7.8, true, '0.43 0.48 0.20');
        $this->text(54, 625, $scope, 9.0, true);
        $this->text(287, 640, 'CHAMBER ASAL', 7.8, true, '0.43 0.48 0.20');
        $this->text(287, 625, str_replace('_', ' ', $this->flat((string) $request->source_chamber, 27)), 9, true);
        $this->text(54, 612, 'Pemohon: ' . $this->flat((string) $request->requester_name_snapshot, 46), 7.7);
        $this->text(287, 612, 'NISJ: ' . $this->flat((string) ($request->requester_nisj_snapshot ?? '-'), 35), 7.7);
    }

    private function tableHeader(float $top): float
    {
        $this->fill(45, $top - 25, 505, 25, '0.936 0.946 0.884');
        $this->text(53, $top - 17, 'ITEM #', 9, true);
        $this->text(90, $top - 17, 'DESKRIPSI KEBUTUHAN', 9, true);
        $this->text(400, $top - 17, 'QTY', 9, true);
        $this->text(467, $top - 17, 'UOM', 9, true);
        $this->line(45, $top - 25, 550, $top - 25, '0.59 0.64 0.16', 0.9);
        return $top - 25;
    }

    private function signatures(FundRequestV2 $request, float $top, bool $approved, string $name, string $nisj, string $when): void
    {
        $this->line(45, $top, 550, $top, '0.75 0.78 0.69', 0.65);
        $this->text(45, $top - 19, 'DIAJUKAN OLEH', 9.5, true);
        $this->text(307, $top - 19, 'DISETUJUI OLEH', 9.5, true);
        $this->text(45, $top - 34, 'Requester / Pemohon', 8.1, false, '0.43 0.45 0.40');
        $this->text(307, $top - 34, 'Executive Chamber', 8.1, false, '0.43 0.45 0.40');
        $this->line(45, $top - 87, 270, $top - 87, '0.36 0.37 0.33', 0.7);
        $this->line(307, $top - 87, 550, $top - 87, '0.36 0.37 0.33', 0.7);
        $this->text(45, $top - 100, $this->flat((string) $request->requester_name_snapshot, 36), 9, true);
        $this->text(45, $top - 113, 'NISJ: ' . $this->flat((string) ($request->requester_nisj_snapshot ?? '-'), 29), 7.8);
        if ($approved) {
            $this->text(307, $top - 100, $name !== '' ? $name : 'Nama approver tidak tersedia', 9, true);
            $this->text(307, $top - 113, 'NISJ: ' . ($nisj !== '' ? $nisj : '-') . '  |  ' . $when, 7.6);
            $this->text(307, $top - 48, 'Approval tercatat di sistem', 7.8, false, '0.32 0.47 0.16');
        } else {
            $this->text(307, $top - 100, 'BELUM DISETUJUI EXECUTIVE', 8.4, true, '0.55 0.34 0.13');
            $this->text(307, $top - 113, 'Tidak ada persetujuan Executive tercatat', 7.5);
        }
        $this->text(45, $top - 132, 'Ruang tanda tangan fisik disediakan; nama/persetujuan berasal dari data sistem.', 7.6, false, '0.43 0.45 0.40');
    }

    private function text(float $x, float $y, string $value, float $size, bool $bold = false, string $rgb = '0.13 0.14 0.12'): void
    {
        $text = $this->pdfString($this->flat($value, 260));
        $this->command(sprintf('BT %s rg /%s %.2F Tf %.2F %.2F Td (%s) Tj ET',
            $rgb, $bold ? 'F2' : 'F1', $size, $x, $y, $text));
    }

    private function fill(float $x, float $y, float $w, float $h, string $rgb): void
    {
        $this->command(sprintf('q %s rg %.2F %.2F %.2F %.2F re f Q', $rgb, $x, $y, $w, $h));
    }

    private function line(float $x, float $y, float $x2, float $y2, string $rgb, float $width): void
    {
        $this->command(sprintf('q %s RG %.2F w %.2F %.2F m %.2F %.2F l S Q',
            $rgb, $width, $x, $y, $x2, $y2));
    }

    private function command(string $line): void
    {
        $this->pages[$this->current][] = $line;
    }

    /** @return list<string> */
    private function wrap(string $value, int $width): array
    {
        $flat = $this->flat($value, 5000);
        return $flat === '' ? [] : explode("\n", wordwrap($flat, $width, "\n", true));
    }

    private function flat(string $value, int $max): string
    {
        $s = (string) @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $value);
        $s = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $s) ?? '';
        $s = preg_replace('/\s+/', ' ', $s) ?? '';
        return substr(trim($s), 0, $max);
    }

    private function pdfString(string $value): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $value);
    }

    private function qty(string $text): string
    {
        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    private function money(string $value): string
    {
        [$integer, $decimal] = array_pad(explode('.', $value, 2), 2, '00');
        return preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $integer) . ',' . str_pad($decimal, 2, '0');
    }

    private function date(mixed $value, bool $time): string
    {
        if (!$value) return '-';
        try {
            $date = $value instanceof \DateTimeInterface
                ? \DateTimeImmutable::createFromInterface($value)
                : new \DateTimeImmutable((string) $value);
            return $date->setTimezone(new \DateTimeZone('Asia/Makassar'))
                ->format($time ? 'd/m/Y H:i' : 'd/m/Y') . ($time ? ' WITA' : '');
        } catch (Throwable) {
            return '-';
        }
    }

    private function buildPdf(FundRequestV2 $request): string
    {
        $total = count($this->pages);
        $images = $this->logoBytes !== null;
        $start = $images ? 6 : 5;
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        if ($images) {
            $objects[5] = '<< /Type /XObject /Subtype /Image /Width ' . $this->logoWidth
                . ' /Height ' . $this->logoHeight . ' /ColorSpace /DeviceRGB /BitsPerComponent 8'
                . ' /Filter /DCTDecode /Length ' . strlen($this->logoBytes) . " >>\nstream\n"
                . $this->logoBytes . "\nendstream";
        }
        $kids = [];
        foreach ($this->pages as $i => $commands) {
            $pageId = $start + 2 * $i;
            $contentId = $pageId + 1;
            $kids[] = $pageId . ' 0 R';
            $commands[] = sprintf('BT 0.42 0.44 0.41 rg /F1 7.5 Tf 45 43 Td (%s) Tj ET',
                $this->pdfString($this->flat((string) $request->request_number . '  |  Halaman ' . ($i + 1) . '/' . $total, 90)));
            $commands[] = 'BT 0.42 0.44 0.41 rg /F1 7.5 Tf 349 43 Td (Dokumen internal - bukan bukti transfer) Tj ET';
            $stream = implode("\n", $commands) . "\n";
            $resources = '/Font << /F1 3 0 R /F2 4 0 R >>'
                . ($images ? ' /XObject << /Im1 5 0 R >>' : '');
            $objects[$pageId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << %s >> /Contents %d 0 R >>',
                self::PAGE_W, self::PAGE_H, $resources, $contentId);
            $objects[$contentId] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream';
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $total . ' >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offset = [0 => 0];
        foreach ($objects as $id => $body) {
            $offset[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach (array_keys($objects) as $id) $pdf .= sprintf('%010d 00000 n ', $offset[$id]) . "\n";
        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n"
            . "startxref\n" . $xref . "\n%%EOF\n";
        return $pdf;
    }
}
