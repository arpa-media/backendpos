<?php

namespace App\Services\Finance;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * FZ01: XLSX and printable GL sourced ONLY from the posted PT V11 ledger.
 * A bounded, single-account query avoids recursive UI drill-down and N+1 calls.
 */
final class FinanceFz01LedgerExportService
{
    private const MAX_ROWS = 15000;

    public function xlsx(array $filters): BinaryFileResponse
    {
        $report = $this->report($filters);
        $account = $report['account'];
        $period = ($filters['date_from'] ?? 'AWAL').'_'.($filters['date_to'] ?? 'AKHIR');
        $fileName = 'GL_'.$account->company_code.'_'.preg_replace('/[^A-Za-z0-9_-]/', '', (string) $account->code).'_'.$period.'.xlsx';
        $money = static fn (mixed $v): array => FinanceOpenXmlXlsxWriter::cell((float) $v, FinanceOpenXmlXlsxWriter::STYLE_NUMBER, 'n');
        $rows = [
            ['cells' => [FinanceOpenXmlXlsxWriter::cell('GENERAL LEDGER / BUKU BESAR', FinanceOpenXmlXlsxWriter::STYLE_TITLE)]],
            ['cells' => [FinanceOpenXmlXlsxWriter::cell('PT'), FinanceOpenXmlXlsxWriter::cell($account->company_code), FinanceOpenXmlXlsxWriter::cell('Akun'), FinanceOpenXmlXlsxWriter::cell($account->code.' · '.$account->name)]],
            ['cells' => [FinanceOpenXmlXlsxWriter::cell('Outlet'), FinanceOpenXmlXlsxWriter::cell($report['outlet_label']), FinanceOpenXmlXlsxWriter::cell('Tanggal'), FinanceOpenXmlXlsxWriter::cell(($filters['date_from'] ?? 'Awal').' s.d. '.($filters['date_to'] ?? 'Terakhir'))]],
            ['cells' => [FinanceOpenXmlXlsxWriter::cell('Marking'), FinanceOpenXmlXlsxWriter::cell($filters['marking'] ?? 'ALL'), FinanceOpenXmlXlsxWriter::cell('Basis'), FinanceOpenXmlXlsxWriter::cell($filters['date_basis'] ?? 'BUSINESS')]],
            ['cells' => []],
            ['cells' => array_map(static fn ($v) => FinanceOpenXmlXlsxWriter::cell($v, FinanceOpenXmlXlsxWriter::STYLE_HEADER), ['Tanggal Jurnal', 'Tanggal Bisnis', 'No. Jurnal', 'Referensi', 'Sumber', 'Outlet', 'Keterangan', 'Keterangan Baris', 'Marking', 'Debit', 'Kredit', 'Saldo Berjalan'])],
            ['cells' => ['', '', '', '', '', '', FinanceOpenXmlXlsxWriter::cell('SALDO AWAL', FinanceOpenXmlXlsxWriter::STYLE_SUBTOTAL_TEXT), '', '', $money(0), $money(0), $money($report['opening'])]],
        ];
        foreach ($report['items'] as $item) {
            $rows[] = ['cells' => [
                $item['journal_date'], $item['business_date'], $item['journal_no'], $item['reference_no'],
                $item['source_type'], $item['outlet_name'], $item['journal_description'], $item['line_description'],
                $item['marking'], $money($item['debit']), $money($item['credit']), $money($item['running_balance']),
            ]];
        }
        $rows[] = ['cells' => ['', '', '', '', '', '', FinanceOpenXmlXlsxWriter::cell('TOTAL MUTASI / SALDO AKHIR', FinanceOpenXmlXlsxWriter::STYLE_TOTAL_TEXT), '', '',
            FinanceOpenXmlXlsxWriter::cell((float) $report['debit'], FinanceOpenXmlXlsxWriter::STYLE_TOTAL_NUMBER, 'n'),
            FinanceOpenXmlXlsxWriter::cell((float) $report['credit'], FinanceOpenXmlXlsxWriter::STYLE_TOTAL_NUMBER, 'n'),
            FinanceOpenXmlXlsxWriter::cell((float) $report['closing'], FinanceOpenXmlXlsxWriter::STYLE_TOTAL_NUMBER, 'n')]];
        $temp = tempnam(sys_get_temp_dir(), 'fz01_gl_');
        if ($temp === false) throw new RuntimeException('File temporary export tidak tersedia.');
        try {
            (new FinanceOpenXmlXlsxWriter())->write($temp, 'GL '.$account->code, $rows, [], [1=>15,2=>15,3=>23,4=>23,5=>19,6=>23,7=>48,8=>38,9=>16,10=>19,11=>19,12=>22], 6);
        } catch (\Throwable $error) { @unlink($temp); throw $error; }
        return response()->download($temp, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
        ])->deleteFileAfterSend(true);
    }

    public function printable(array $filters): Response
    {
        $data = $this->report($filters);
        $a = $data['account'];
        $esc = static fn (mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $amount = static fn (mixed $v): string => number_format((float) $v, 2, ',', '.');
        $html = '<!doctype html><html lang="id"><head><meta charset="utf-8"><title>GL '.$esc($a->code).'</title><style>'
            .'body{font-family:Arial,sans-serif;color:#172033;margin:20mm 12mm;font-size:11px}'
            .'h1{font-size:21px;margin:0 0 8px}.meta{margin-bottom:16px;line-height:1.7}'
            .'table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccd5df;padding:6px;vertical-align:top}'
            .'th{background:#eaf0f7;text-align:left}td.num{text-align:right;white-space:nowrap}'
            .'tfoot td{font-weight:700;background:#eef2f7}@page{size:A4 landscape;margin:10mm}'
            .'tr{break-inside:avoid}</style></head><body><h1>General Ledger / Buku Besar</h1><div class="meta">'
            .'PT '.$esc($a->company_code).' · '.$esc($a->code).' — '.$esc($a->name).'<br>'
            .'Outlet: '.$esc($data['outlet_label']).' · '. $esc(($filters['date_from'] ?? 'Awal').' s.d. '.($filters['date_to'] ?? 'Terakhir'))
            .' · Marking: '.$esc($filters['marking'] ?? 'ALL').'</div>'
            .'<table><thead><tr><th>Tanggal</th><th>No. Jurnal</th><th>Outlet</th><th>Keterangan</th><th>Debit</th><th>Kredit</th><th>Saldo</th></tr></thead><tbody>'
            .'<tr><td colspan="6">Saldo Awal</td><td class="num">'.$amount($data['opening']).'</td></tr>';
        foreach ($data['items'] as $r) {
            $html .= '<tr><td>'.$esc($r['journal_date']).'</td><td>'.$esc($r['journal_no']).'</td><td>'.$esc($r['outlet_name']).'</td><td>'.$esc($r['journal_description']).'</td>'
                .'<td class="num">'.$amount($r['debit']).'</td><td class="num">'.$amount($r['credit']).'</td><td class="num">'.$amount($r['running_balance']).'</td></tr>';
        }
        $html .= '</tbody><tfoot><tr><td colspan="4">Total Mutasi / Saldo Akhir</td><td class="num">'.$amount($data['debit']).'</td><td class="num">'.$amount($data['credit']).'</td><td class="num">'.$amount($data['closing']).'</td></tr></tfoot></table></body></html>';
        return response($html)->header('Content-Type', 'text/html; charset=UTF-8')->header('Cache-Control','no-store, private');
    }

    private function report(array $filters): array
    {
        foreach (['finance_v11_company_coas', 'finance_pt_journal_entries', 'finance_pt_journal_lines'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('FZ01 memerlukan tabel V11: '.$table);
        }
        $accountId = (string) ($filters['account_id'] ?? '');
        $account = DB::table('finance_v11_company_coas')->where('id', $accountId)
            ->whereIn('company_code', ['BKJB', 'MDMF'])
            ->first(['id', 'company_code', 'code', 'name', 'normal_balance']);
        if (!$account || ($filters['company_code'] ?? $account->company_code) !== $account->company_code) {
            throw new InvalidArgumentException('Akun V11 tidak ditemukan pada PT yang dipilih.');
        }
        $date = ($filters['date_basis'] ?? 'BUSINESS') === 'JOURNAL' ? 'j.journal_date' : 'j.business_date';
        $base = DB::table('finance_pt_journal_lines as l')
            ->join('finance_pt_journal_entries as j', fn ($join) => $join->on('j.id', '=', 'l.journal_entry_id')->on('j.company_code', '=', 'l.company_code'))
            ->leftJoin('outlets as o', 'o.id', '=', 'j.outlet_id')
            ->where('l.company_coa_id', $accountId)->where('j.company_code', $account->company_code)->where('j.status', 'POSTED');
        if (!empty($filters['outlet_id'])) $base->where('j.outlet_id', $filters['outlet_id']);
        if (!empty($filters['source_type'])) $base->where('j.source_type', $filters['source_type']);
        if (!empty($filters['marking']) && $filters['marking'] !== 'ALL') $base->where('j.marking', $filters['marking']);
        $opening = 0;
        if (!empty($filters['date_from'])) {
            $v = (clone $base)->where($date, '<', $filters['date_from'])
                ->selectRaw('COALESCE(SUM(l.debit),0) as debit, COALESCE(SUM(l.credit),0) as credit')->first();
            $opening = (self::cents($v->debit) - self::cents($v->credit)) * ($account->normal_balance === 'CREDIT' ? -1 : 1);
        }
        if (!empty($filters['date_from'])) $base->where($date, '>=', $filters['date_from']);
        if (!empty($filters['date_to'])) $base->where($date, '<=', $filters['date_to']);
        $result = []; $running = $opening; $totalDr = 0; $totalCr = 0;
        foreach ((clone $base)->select(['j.journal_date','j.business_date','j.journal_no','j.reference_no','j.source_type',
            'j.marking','j.description as journal_description','l.description as line_description','l.debit','l.credit','o.name as outlet_name'])
            ->orderBy($date)->orderBy('j.id')->orderBy('l.line_no')->limit(self::MAX_ROWS+1)->cursor() as $line) {
            if (count($result) >= self::MAX_ROWS) throw new InvalidArgumentException('Terlalu banyak mutasi per akun. Persempit filter tanggal (maksimum 15.000 baris).');
            $dr = self::cents($line->debit); $cr = self::cents($line->credit);
            $totalDr += $dr; $totalCr += $cr;
            $running += ($dr - $cr) * ($account->normal_balance === 'CREDIT' ? -1 : 1);
            $result[] = [
                'journal_date' => (string) $line->journal_date,
                'business_date' => (string) $line->business_date,
                'journal_no' => (string) $line->journal_no,
                'reference_no' => (string) ($line->reference_no ?? ''),
                'source_type' => (string) $line->source_type,
                'marking' => (string) $line->marking,
                'journal_description' => (string) ($line->journal_description ?? ''),
                'line_description' => (string) ($line->line_description ?? ''),
                'outlet_name' => (string) ($line->outlet_name ?? 'Kantor Pusat / PT'),
                'debit' => self::decimal($dr), 'credit' => self::decimal($cr), 'running_balance' => self::decimal($running),
            ];
        }
        $outlet = !empty($filters['outlet_id'])
            ? (string) (DB::table('outlets')->where('id', $filters['outlet_id'])->value('name') ?? $filters['outlet_id'])
            : 'Semua Outlet / Kantor PT';
        return ['account' => $account, 'items' => $result, 'outlet_label' => $outlet,
            'opening' => self::decimal($opening), 'debit' => self::decimal($totalDr),
            'credit' => self::decimal($totalCr), 'closing' => self::decimal($running)];
    }

    private static function cents(mixed $value): int
    {
        $text = trim((string) ($value ?? '0'));
        if (!preg_match('/^(-?)([0-9]+)(?:\.([0-9]{1,2}))?$/D', $text, $m)) throw new RuntimeException('Nilai ledger V11 tidak valid.');
        $whole = (int) $m[2];
        if ($whole > intdiv(PHP_INT_MAX, 100)) throw new RuntimeException('Nominal terlalu besar.');
        $v = $whole*100 + (int) str_pad($m[3] ?? '', 2, '0');
        return ($m[1] === '-') ? -$v : $v;
    }
    private static function decimal(int $value): string
    {
        return ($value < 0 ? '-' : '').intdiv(abs($value), 100).'.'.str_pad((string) (abs($value)%100), 2, '0', STR_PAD_LEFT);
    }
}
