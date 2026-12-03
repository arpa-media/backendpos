<?php

namespace App\Services\OutletShopping;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** V20-I08 read-only archive: joins only within the authorized outlet and PO. */
class OutletShoppingDocumentChainService
{
    public function __construct(private readonly OutletShoppingDocumentService $existingDocuments)
    {
    }

    public function index(string $outletId, array $filters): array
    {
        $query = DB::table('fnb_os_purchase_orders as p')->where('p.outlet_id', $outletId);
        if (! empty($filters['date_from'])) $query->whereDate('p.request_date', '>=', $filters['date_from']);
        if (! empty($filters['date_to'])) $query->whereDate('p.request_date', '<=', $filters['date_to']);
        if (! empty($filters['status'])) $query->where('p.status', $filters['status']);
        if (! empty($filters['q'])) {
            $q = addcslashes(trim((string) $filters['q']), '%_\\');
            $query->where(static fn ($builder) => $builder
                ->where('p.po_number', 'like', "%{$q}%")
                ->orWhere('p.supplier_name_snapshot', 'like', "%{$q}%")
                ->orWhere('p.outlet_name_snapshot', 'like', "%{$q}%"));
        }
        $page = $query->select(['p.id', 'p.request_id', 'p.po_number',
            'p.outlet_name_snapshot', 'p.supplier_name_snapshot',
            'p.request_date', 'p.needed_date', 'p.status',
            'p.amount_grand_total_idr', 'p.wa_message_version'])
            ->orderByDesc('p.request_date')->orderByDesc('p.id')
            ->paginate(min(max((int) ($filters['per_page'] ?? 20), 5), 100));
        return [
            'items' => array_map(static fn ($row) => (array) $row, $page->items()),
            'pagination' => [
                'total' => $page->total(), 'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(), 'last_page' => $page->lastPage(),
            ],
        ];
    }

    public function chain(string $poId, string $outletId): array
    {
        $po = $this->findPo($poId, $outletId);
        $request = DB::table('fnb_os_requests')->where('id', $po->request_id)
            ->where('outlet_id', $outletId)->first();
        abort_unless($request, 404, 'Request pada PO tidak tersedia pada outlet ini.');
        $approved = DB::table('fnb_os_approved_documents')
            ->where('request_id', $request->id)->where('outlet_id', $outletId)->first();
        $lines = DB::table('fnb_os_purchase_order_items')->where('po_id', $poId)
            ->orderBy('line_no')->get(['id', 'line_no', 'sku_code_snapshot',
                'sku_name_snapshot', 'uom_code_snapshot', 'approved_qty_uom',
                'actual_unit_price_idr', 'actual_line_total_idr'])->all();
        $invoiceRows = DB::table('fnb_os_po_invoices')->where('po_id', $poId)
            ->where('outlet_id', $outletId)->orderBy('uploaded_at')
            ->get(['id', 'original_name', 'mime_type', 'byte_size', 'sha256', 'uploaded_at']);
        $messages = DB::table('fnb_os_po_message_events')
            ->where('po_id', $poId)->whereNotNull('message_snapshot')
            ->orderBy('message_version')->orderBy('occurred_at')
            ->get(['message_version', 'event_code', 'message_hash', 'occurred_at']);
        $gr = DB::table('fnb_os_goods_receipts')->where('po_id', $poId)
            ->where('outlet_id', $outletId)->first();
        $grLines = [];
        $proofs = [];
        $batches = [];
        if ($gr) {
            $grLines = DB::table('fnb_os_goods_receipt_items as gi')
                ->join('fnb_os_purchase_order_items as pi', 'pi.id', '=', 'gi.po_item_id')
                ->where('gi.gr_id', $gr->id)->where('pi.po_id', $poId)
                ->orderBy('pi.line_no')->get(['gi.id', 'gi.status', 'gi.qty_expected_uom',
                    'gi.qty_received_uom', 'pi.line_no', 'pi.sku_name_snapshot',
                    'pi.sku_code_snapshot', 'pi.uom_code_snapshot'])->all();
            $proofs = DB::table('fnb_os_gr_evidences')->where('gr_id', $gr->id)
                ->where('outlet_id', $outletId)->orderBy('uploaded_at')
                ->get(['id', 'gr_item_id', 'original_name', 'mime_type', 'byte_size', 'sha256', 'uploaded_at'])->all();
            $batches = DB::table('fnb_os_gr_batches')->where('gr_id', $gr->id)
                ->where('outlet_id', $outletId)->orderBy('batch_no')
                ->get(['id', 'batch_no', 'mode', 'status', 'receipt_date', 'posted_at'])->all();
        }

        $docs = [
            ['kind' => 'request', 'label' => 'Outlet Shopping Request', 'version' => 1, 'type' => 'html'],
        ];
        if ($approved) $docs[] = ['kind' => 'approved', 'label' => 'Approved Request',
            'version' => (int) $approved->document_version, 'type' => 'html'];
        $docs[] = ['kind' => 'po', 'label' => 'Stock Purchase Order',
            'version' => (int) $po->lock_version, 'type' => 'html'];
        foreach ($messages as $message) {
            $docs[] = ['kind' => 'message', 'label' => 'Pesan WhatsApp · versi '.$message->message_version,
                'version' => (int) $message->message_version, 'type' => 'text'];
        }
        if ($gr) $docs[] = ['kind' => 'gr', 'label' => 'Goods Receipt',
            'version' => (int) $gr->lock_version, 'type' => 'html'];
        $docs[] = ['kind' => 'timeline', 'label' => 'Audit Timeline', 'version' => 1, 'type' => 'html'];

        [$timeline, $truncated] = $this->timeline((string) $request->id, $poId, $gr?->id);
        $actors = app(OutletShoppingActorNameResolver::class);
        $names = $actors->namesFor(array_merge(
            array_column($timeline, 'actor_user_id'), [$po->generated_by_user_id ?? null]
        ));
        foreach ($timeline as &$event) {
            $event['actor_name'] = $actors->label($event['actor_user_id'], $names);
        }
        unset($event);
        $poInfo = (array) $po;
        $poInfo['generated_by_name'] = $actors->label($po->generated_by_user_id ?? null, $names);
        return [
            'po' => $poInfo, 'request' => (array) $request,
            'approved_document' => $approved ? (array) $approved : null,
            'items' => array_map(static fn ($row) => (array) $row, $lines),
            'goods_receipt' => $gr ? (array) $gr : null,
            'goods_receipt_items' => array_map(static fn ($row) => (array) $row, $grLines),
            'batches' => array_map(static fn ($row) => (array) $row, $batches),
            'invoices' => $invoiceRows->map(static fn ($row) => (array) $row)->all(),
            'proofs' => array_map(static fn ($row) => (array) $row, $proofs),
            'message_versions' => $messages->map(static fn ($row) => (array) $row)->all(),
            'documents' => $docs, 'timeline' => $timeline, 'timeline_truncated' => $truncated,
            'historical_version_note' => 'Versi pesan WA tersimpan immutable. PO/GR menampilkan state terkini dan lock_version, bukan snapshot lengkap setiap edit.',
        ];
    }

    /** Returns content only; the controller owns Content-Disposition and download permission. */
    public function render(string $poId, string $outletId, string $kind, ?int $version): array
    {
        $po = $this->findPo($poId, $outletId);
        if ($kind === 'request' || $kind === 'approved') {
            $doc = $this->existingDocuments->renderDocument($po->request_id, $outletId, $kind);
            return ['bytes' => $doc['html'], 'filename' => $doc['filename'], 'mime' => 'text/html; charset=utf-8'];
        }
        if ($kind === 'message') {
            abort_unless($version !== null && $version > 0, 422, 'Versi pesan wajib dipilih.');
            $message = DB::table('fnb_os_po_message_events')->where('po_id', $poId)
                ->where('message_version', $version)->whereNotNull('message_snapshot')
                ->orderByDesc('occurred_at')->first();
            abort_unless($message, 404, 'Snapshot versi pesan WhatsApp tidak tersedia.');
            return ['bytes' => (string) $message->message_snapshot,
                'filename' => $this->filename($po->po_number).'-WA-V'.$version.'.txt',
                'mime' => 'text/plain; charset=utf-8'];
        }
        if ($kind === 'po') {
            $chain = $this->chain($poId, $outletId);
            $rows = [];
            foreach ($chain['items'] as $row) {
                $rows[] = [$row['line_no'], $row['sku_code_snapshot'], $row['sku_name_snapshot'],
                    $row['approved_qty_uom'], $row['uom_code_snapshot'],
                    $row['actual_unit_price_idr'] ?? 'Belum ada',
                    $row['actual_line_total_idr'] ?? 'Belum ada'];
            }
            $body = $this->table(['#', 'SKU', 'Item', 'Qty', 'Satuan', 'Harga Aktual/Unit', 'Total Aktual'], $rows);
            $body .= '<p>Disusun oleh: <strong>'.$this->h($chain['po']['generated_by_name']).'</strong></p>';
            $body .= '<p>Total PO (Rp): <strong>'.$this->h($po->amount_grand_total_idr ?? 'Belum final').'</strong></p>';
            $body .= '<p>Invoice terkait: '.count($chain['invoices']).' file privat (unduh terpisah).</p>';
            return $this->htmlDocument('Stock Purchase Order', $po, $body);
        }
        if ($kind === 'gr') {
            $chain = $this->chain($poId, $outletId);
            abort_unless($chain['goods_receipt'], 404, 'Draft Goods Receipt belum ada.');
            $gr = $chain['goods_receipt'];
            $rows = [];
            foreach ($chain['goods_receipt_items'] as $row) {
                $rows[] = [$row['line_no'], $row['sku_code_snapshot'], $row['sku_name_snapshot'],
                    $row['qty_expected_uom'], $row['qty_received_uom'], $row['uom_code_snapshot'], $row['status']];
            }
            $body = '<p>GR: <strong>'.$this->h($gr['gr_number']).'</strong> · '
                .$this->h($gr['status']).'</p>'
                .$this->table(['#', 'SKU', 'Item', 'Qty PO', 'Diterima', 'Satuan', 'Status'], $rows);
            $body .= '<h2>Batch penerimaan</h2>';
            $body .= $this->table(['Batch', 'Tanggal', 'Mode', 'Status'], array_map(
                static fn ($row) => [$row['batch_no'], $row['receipt_date'], $row['mode'], $row['status']],
                $chain['batches']));
            $body .= '<p>Nota/bukti per baris: '.count($chain['proofs']).' file privat (unduh terpisah).</p>';
            return $this->htmlDocument('Goods Receipt', $po, $body);
        }
        if ($kind === 'timeline') {
            $chain = $this->chain($poId, $outletId);
            $rows = array_map(static fn ($event) => [$event['occurred_at'],
                $event['source'], $event['event_code'], $event['actor_name']], $chain['timeline']);
            $body = $this->table(['Waktu', 'Sumber', 'Aktivitas', 'Pelaku'], $rows);
            if ($chain['timeline_truncated']) $body .= '<p>PERHATIAN: event lama dipotong; gunakan audit DB untuk arsip penuh.</p>';
            return $this->htmlDocument('Audit Timeline', $po, $body);
        }
        abort(404, 'Jenis dokumen tidak terdaftar.');
    }

    public function attachment(string $poId, string $outletId, string $kind,
        string $fileId, bool $download): StreamedResponse
    {
        $po = $this->findPo($poId, $outletId);
        if ($kind === 'invoice') {
            $row = DB::table('fnb_os_po_invoices')->where('id', $fileId)
                ->where('po_id', $poId)->where('outlet_id', $outletId)->first();
        } elseif ($kind === 'proof') {
            $gr = DB::table('fnb_os_goods_receipts')->where('po_id', $po->id)
                ->where('outlet_id', $outletId)->first(['id']);
            abort_unless($gr, 404, 'GR tidak ditemukan.');
            $row = DB::table('fnb_os_gr_evidences')->where('id', $fileId)
                ->where('gr_id', $gr->id)->where('outlet_id', $outletId)->first();
        } else {
            abort(404, 'Jenis lampiran tidak tersedia.');
        }
        abort_unless($row && $row->storage_disk === 'local', 404, 'Lampiran tidak ditemukan.');
        $mime = (string) $row->mime_type;
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true),
            415, 'Jenis lampiran tidak dapat ditampilkan.');
        abort_unless(Storage::disk('local')->exists((string) $row->storage_path), 404, 'Berkas privat hilang.');
        $filename = basename(str_replace('\\', '/', (string) $row->original_name));
        $filename = trim(str_replace(["\r", "\n", '"'], '', $filename)) ?: 'attachment';
        return Storage::disk('local')->response((string) $row->storage_path, $filename, [
            'Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'no-store, private',
        ], $download ? 'attachment' : 'inline');
    }

    private function timeline(string $requestId, string $poId, ?string $grId): array
    {
        $sources = [
            ['request', 'fnb_os_request_events', 'request_id', $requestId, 'created_at'],
            ['whatsapp', 'fnb_os_po_message_events', 'po_id', $poId, 'occurred_at'],
            ['purchase_order', 'fnb_os_po_execution_events', 'po_id', $poId, 'created_at'],
        ];
        if ($grId) $sources[] = ['goods_receipt', 'fnb_os_gr_events', 'gr_id', $grId, 'created_at'];
        $rows = [];
        $truncated = false;
        foreach ($sources as [$source, $table, $field, $value, $timestamp]) {
            $events = DB::table($table)->where($field, $value)
                ->orderByDesc($timestamp)->orderByDesc('id')->limit(501)
                ->get(['id', 'event_code', 'actor_user_id', "{$timestamp} as occurred_at"]);
            if ($events->count() > 500) $truncated = true;
            foreach ($events->take(500) as $event) {
                $rows[] = ['id' => (string) $event->id, 'source' => $source,
                    'event_code' => (string) $event->event_code,
                    'actor_user_id' => $event->actor_user_id,
                    'occurred_at' => (string) $event->occurred_at];
            }
        }
        usort($rows, static fn ($a, $b) => strcmp($a['occurred_at'].'-'.$a['id'], $b['occurred_at'].'-'.$b['id']));
        return [$rows, $truncated];
    }

    private function findPo(string $poId, string $outletId): object
    {
        $po = DB::table('fnb_os_purchase_orders')->where('id', $poId)
            ->where('outlet_id', $outletId)->first();
        abort_unless($po, 404, 'Purchase Order tidak ditemukan pada outlet terotorisasi.');
        return $po;
    }

    private function htmlDocument(string $title, object $po, string $body): array
    {
        $content = '<!doctype html><html lang="id"><head><meta charset="utf-8"><title>'
            .$this->h($title).'</title><style>body{font:13px Arial,sans-serif;color:#111827;padding:22px}'
            .'h1{font-size:21px}h2{font-size:16px}table{border-collapse:collapse;width:100%}'
            .'td,th{padding:7px;border:1px solid #cbd5e1;text-align:left;font-size:11px}'
            .'th{background:#eef2ff}@media print{@page{size:A4;margin:12mm}body{padding:0}}</style></head><body>'
            .'<h1>'.$this->h($title).'</h1><p>No PO: <strong>'.$this->h($po->po_number).'</strong></p>'
            .'<p>Outlet: '.$this->h($po->outlet_name_snapshot).' · Supplier: '
            .$this->h($po->supplier_name_snapshot).' · Status PO: '.$this->h($po->status).'</p>'
            .'<p>Tanggal Request: '.$this->h($po->request_date).' · Kebutuhan: '
            .$this->h($po->needed_date).'</p>'.$body
            .'<p style="font-size:10px;color:#64748b">V20-I08 · Dokumen representasi state saat dibuka; versi pesan WA dan batch GR dapat ditelusuri pada arsip.</p>'
            .'</body></html>';
        return ['bytes' => $content,
            'filename' => $this->filename($po->po_number).'-'.str_replace(' ', '-', $title).'.html',
            'mime' => 'text/html; charset=utf-8'];
    }

    private function table(array $headings, array $rows): string
    {
        $html = '<table><thead><tr>';
        foreach ($headings as $head) $html .= '<th>'.$this->h($head).'</th>';
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($row as $cell) $html .= '<td>'.$this->h($cell).'</td>';
            $html .= '</tr>';
        }
        return $html.'</tbody></table>';
    }

    private function h(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function filename(string $value): string
    {
        return preg_replace('/[^A-Za-z0-9_-]/', '_', $value) ?: 'outlet-shopping';
    }
}
