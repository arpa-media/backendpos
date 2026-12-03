<?php

namespace App\Services\OutletShopping;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * V21-I05: Purchasing-style printable Outlet Shopping Request snapshots.
 * Read-only; the original request, approval and PO values are never mutated.
 */
class OutletShoppingRequestPrintTemplateService
{
    public function render(string $requestId, string $outletId, string $kind): array
    {
        abort_unless(in_array($kind, ['request', 'approved'], true), 422, 'Jenis dokumen tidak dikenal.');

        $request = DB::table('fnb_os_requests as r')
            ->join('outlets as o', 'o.id', '=', 'r.outlet_id')
            ->where('r.id', $requestId)->where('r.outlet_id', $outletId)
            ->select('r.*', 'o.name as outlet_name', 'o.code as outlet_code',
                'o.address as outlet_address', 'o.phone as outlet_phone')->first();
        abort_unless($request, 404, 'Outlet Shopping Request tidak ditemukan pada outlet ini.');

        $isApproved = $kind === 'approved';
        $document = null;
        if ($isApproved) {
            $document = DB::table('fnb_os_approved_documents')
                ->where('request_id', $requestId)->where('outlet_id', $outletId)->first();
            abort_unless($document, 404, 'Dokumen Approved Request belum tersedia.');
            $lines = DB::table('fnb_os_request_items as ri')
                ->join('fnb_os_request_decision_items as di', 'di.request_item_id', '=', 'ri.id')
                ->join('fnb_os_request_decisions as d', 'd.id', '=', 'di.decision_id')
                ->where('ri.request_id', $requestId)->where('d.request_id', $requestId)
                ->orderBy('ri.line_no')->get([
                    'ri.line_no', 'ri.sku_code_snapshot', 'ri.sku_name_snapshot',
                    'ri.qty_uom', 'ri.uom_code_snapshot', 'ri.notes as item_notes',
                    'di.approved_qty_uom', 'di.supplier_name_snapshot',
                    'di.decision_code', 'di.notes as decision_notes',
                ]);
        } else {
            $lines = DB::table('fnb_os_request_items')
                ->where('request_id', $requestId)->orderBy('line_no')
                ->get(['line_no', 'sku_code_snapshot', 'sku_name_snapshot',
                    'qty_uom', 'uom_code_snapshot', 'notes as item_notes']);
        }

        $number = (string) ($isApproved ? $document->document_number : $request->request_number);
        $title = $isApproved ? 'Approved Outlet Request' : 'Outlet Shopping Request';
        $outletName = (string) ($isApproved ? $document->outlet_name_snapshot : $request->outlet_name);
        $outletCode = (string) $request->outlet_code;
        $companyName = 'Toko Kopi Jaya';
        if (Schema::hasTable('finance_outlet_company_mappings') && Schema::hasTable('finance_companies')) {
            $company = DB::table('finance_outlet_company_mappings as m')
                ->join('finance_companies as c', 'c.code', '=', 'm.company_code')
                ->where('m.outlet_id', $outletId)->where('m.is_active', true)
                ->first(['c.legal_name', 'c.name', 'c.code']);
            if ($company) {
                $companyName = trim((string) ($company->legal_name ?: $company->name ?: $company->code));
            }
        }

        $rows = '';
        foreach ($lines as $line) {
            $description = $this->h($line->sku_name_snapshot)
                .'<small>'.$this->h($line->sku_code_snapshot).'</small>';
            if (trim((string) ($line->item_notes ?? '')) !== '') {
                $description .= '<small>Catatan item: '.$this->h($line->item_notes).'</small>';
            }
            $rows .= '<tr><td>'.$this->h($line->line_no).'</td><td>'.$description.'</td>'
                .'<td class="num">'.$this->h($this->qty($line->qty_uom)).'</td>'
                .'<td>'.$this->h($line->uom_code_snapshot).'</td>';
            if ($isApproved) {
                $decision = (string) ($line->decision_code ?? '');
                $status = match ($decision) {
                    'approved' => 'Disetujui',
                    'partially_approved' => 'Partial',
                    'rejected' => 'Ditolak',
                    default => $decision,
                };
                $rows .= '<td class="num">'.$this->h($this->qty($line->approved_qty_uom)).'</td>'
                    .'<td>'.$this->h($line->supplier_name_snapshot ?: '-').'</td>'
                    .'<td>'.$this->h($status);
                if (trim((string) ($line->decision_notes ?? '')) !== '') {
                    $rows .= '<small>'.$this->h($line->decision_notes).'</small>';
                }
                $rows .= '</td>';
            }
            $rows .= '</tr>';
        }

        $head = '<th class="no">Item #</th><th>Deskripsi</th><th class="num">QTY Request</th><th>UOM</th>';
        if ($isApproved) $head .= '<th class="num">QTY Approved</th><th>Supplier</th><th>Keputusan / Alasan</th>';
        $colspan = $isApproved ? 7 : 4;
        $filler = '';
        for ($i = $lines->count(); $i < 7; $i++) {
            $filler .= '<tr class="filler"><td>&nbsp;</td>'.str_repeat('<td></td>', $colspan - 1).'</tr>';
        }

        $numberText = $this->h($number);
        $requestNumber = $this->h($request->request_number);
        $documentStatus = $isApproved ? 'Sudah diputuskan: '.(string) $request->status : (string) $request->status;
        $safeNotes = trim((string) ($request->notes ?? ''));
        $html = '<!doctype html><html lang="id"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<title>'.$this->h($title.' '.$number).'</title><style>'
            .'*,*::before,*::after{box-sizing:border-box}body{margin:0;background:#f1f5f9;color:#1f2937;font-family:Arial,Helvetica,sans-serif;font-size:11px}'
            .'.paper{width:210mm;max-width:100%;min-height:297mm;margin:0 auto 15px;background:#fff;padding:22mm 23mm 13mm;box-shadow:0 8px 30px #0f172a14}'
            .'.brand{font-size:11px;font-weight:900;letter-spacing:.18em;color:#374151}.brand small{display:block;margin-top:5px;font-size:9px;font-weight:600;letter-spacing:.11em;color:#64748b}'
            .'.head{display:flex;justify-content:space-between;align-items:flex-start;min-height:30mm;gap:18mm}.heading{text-align:right}.heading h1{font-size:21px;line-height:1.15;margin:0;font-weight:500}.heading strong{display:block;margin-top:6px;font-size:10px}'
            .'.meta{display:grid;grid-template-columns:1.8fr 1fr 1fr;gap:9mm;min-height:37mm;margin-top:8mm}.meta span,.party span,.ship span,.sign span{display:block;font-size:9px;color:#64748b}.meta strong,.party strong,.ship strong{display:block;margin:4px 0 3px;font-size:10px;overflow-wrap:anywhere}'
            .'.party{display:grid;grid-template-columns:1fr 1fr;gap:18mm;min-height:25mm}.ship{display:grid;grid-template-columns:1fr 1fr 1fr;gap:12mm;min-height:21mm}'
            .'table{width:100%;border-collapse:collapse;background:#f1f2ea;margin-top:4mm;font-size:9.5px;table-layout:fixed}th{border-bottom:1px solid #9aa128;text-align:left;font-weight:600;padding:6px 4px}td{padding:6px 4px;vertical-align:top;overflow-wrap:anywhere}td.num,th.num{text-align:right}.no{width:10%}td small{display:block;margin-top:3px;color:#64748b;font-size:8.5px}.filler td{height:6mm}'
            .'.note{display:grid;grid-template-columns:30mm 5mm 1fr;gap:3px;margin-top:12mm;min-height:20mm}.note p{margin:0;white-space:pre-wrap;overflow-wrap:anywhere}'
            .'.sign{display:grid;grid-template-columns:1fr 1fr;gap:30mm;margin-top:12mm}.sign .space{height:18mm}.sign strong{font-size:10px;font-weight:500}.foot{display:flex;justify-content:space-between;gap:15mm;border-top:1px solid #d1d5db;padding-top:4mm;margin-top:13mm;font-size:8.5px;color:#64748b}.foot strong{color:#334155}'
            .'@media print{@page{size:A4;margin:0}body{background:#fff}.paper{width:210mm;min-height:297mm;margin:0;box-shadow:none}thead{display:table-header-group}tr{break-inside:avoid}}'
            .'</style></head><body><section class="paper">'
            .'<header class="head"><div class="brand">TOKO KOPI JAYA<small>FNB PURCHASING &amp; PROCUREMENT</small></div><div class="heading"><h1>'.$this->h($title).'</h1><strong>'.$numberText.'</strong></div></header>'
            .'<section class="meta"><div><span>Perusahaan:</span><strong>'.$this->h($companyName).'</strong><div>Outlet: '.$this->h($outletName).' · '.$this->h($outletCode).'</div></div>'
            .'<div><span>Tanggal:</span><strong>'.$this->h($this->date($request->request_date)).'</strong><span>Nomor Request:</span><strong>'.$requestNumber.'</strong></div>'
            .'<div><span>Dokumen:</span><strong>'.$numberText.'</strong><span>Status:</span><strong>'.$this->h($documentStatus).'</strong></div></section>'
            .'<section class="party"><div><span>Asal Permintaan / Ship to</span><strong>'.$this->h($outletName).'</strong><div>'.$this->h($request->outlet_address ?: $outletCode).'</div>'
            .'<div>'.$this->h($request->outlet_phone ?: '').'</div></div>'
            .'<div><span>Ditujukan Kepada</span><strong>FnB Purchasing &amp; Procurement</strong></div></section>'
            .'<section class="ship"><div><span>Tanggal Request</span><strong>'.$this->h($this->date($request->request_date)).'</strong></div>'
            .'<div><span>Tanggal Dibutuhkan</span><strong>'.$this->h($this->date($request->needed_date)).'</strong></div>'
            .'<div><span>Jumlah Baris</span><strong>'.$lines->count().' SKU</strong></div></section>'
            .'<table><thead><tr>'.$head.'</tr></thead><tbody>'.$rows.$filler.'</tbody></table>'
            .'<section class="note"><strong>*Note</strong><span>:</span><p>'.$this->h($safeNotes ?: '-').'</p></section>'
            .'<section class="sign"><div><span>Dibuat oleh</span><div class="space"></div><strong>______________________</strong><div>Outlet Request</div></div>'
            .'<div><span>Ditinjau oleh</span><div class="space"></div><strong>______________________</strong><div>FnB Purchasing</div></div></section>'
            .'<footer class="foot"><div><strong>OUTLET SHOPPING</strong><div>Item dan keputusan berdasarkan snapshot transaksi; profil perusahaan mengikuti master saat dicetak.</div></div>'
            .'<div>Dicetak untuk keperluan pembelian internal; bukan bukti pembayaran.</div></footer>'
            .'</section></body></html>';

        $safeFile = preg_replace('/[^A-Za-z0-9_-]+/', '_', $number);
        return ['html' => $html, 'filename' => $safeFile.'.html'];
    }

    private function qty(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 4, ',', ''), '0'), ',');
    }

    private function date(mixed $value): string
    {
        if (! $value) return '-';
        $time = strtotime((string) $value);
        return $time ? date('d/m/Y', $time) : '-';
    }

    private function h(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
