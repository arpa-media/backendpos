<?php

namespace App\Services\OutletShopping;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** I05 document origin preserved; I06 adds current PO realization amounts to previews. */
class OutletShoppingDocumentService
{
    /** Called inside I04 approval transaction. Also safe to call repeatedly with request row locked. */
    public function generateInsideDecision(string $requestId, string $outletId, string $decisionId, ?User $actor): void
    {
        $request = DB::table('fnb_os_requests')->where('id', $requestId)
            ->where('outlet_id', $outletId)->first();
        $decision = DB::table('fnb_os_request_decisions')->where('id', $decisionId)
            ->where('request_id', $requestId)->where('outlet_id', $outletId)->first();
        if (! $request || ! $decision || ! in_array($decision->decision_code, ['approved', 'partially_approved'], true)) {
            throw ValidationException::withMessages(['decision' => ['Keputusan approval valid diperlukan sebelum membuat dokumen.']]);
        }
        $items = DB::table('fnb_os_request_decision_items as di')
            ->join('fnb_os_request_items as ri', 'ri.id', '=', 'di.request_item_id')
            ->where('di.decision_id', $decisionId)->where('di.approved_qty_uom', '>', 0)
            ->orderBy('ri.line_no')->select([
                'di.*', 'ri.line_no as original_line_no', 'ri.sku_code_snapshot',
                'ri.sku_name_snapshot', 'ri.uom_code_snapshot',
            ])->get();
        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['items' => ['Approval tanpa item positif tidak dapat membuat draft PO.']]);
        }
        $outletName = (string) (DB::table('outlets')->where('id', $outletId)->value('name') ?: $outletId);
        $now = now();
        $doc = DB::table('fnb_os_approved_documents')->where('request_id', $requestId)->first();
        if (! $doc) {
            $docId = (string) Str::ulid();
            DB::table('fnb_os_approved_documents')->insert([
                'id' => $docId, 'decision_id' => $decisionId,
                'request_id' => $requestId, 'outlet_id' => $outletId,
                'outlet_name_snapshot' => $outletName,
                'document_number' => $request->request_number.'-APR',
                'document_version' => 1,
                'generated_by_user_id' => $actor?->id,
                'generated_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        } else {
            $docId = (string) $doc->id;
            if ((string) $doc->decision_id !== $decisionId) {
                throw ValidationException::withMessages(['decision' => ['Approved document sudah terkait keputusan berbeda.']]);
            }
        }

        $grouped = $items->groupBy('supplier_id')->sortKeys();
        $index = 0;
        foreach ($grouped as $supplierId => $lines) {
            $index++;
            $first = $lines->first();
            $phones = $lines->pluck('supplier_phone_snapshot')->unique()->values();
            if (! $supplierId || $phones->count() !== 1 || ! $first->supplier_phone_snapshot) {
                throw ValidationException::withMessages(['supplier_phone' => ['Satu supplier dalam satu PO harus mempunyai nomor WhatsApp yang konsisten untuk seluruh item.']]);
            }
            // A PO may have been reassigned to another supplier after approval.
            // The immutable decision_item_id is the source of truth for idempotent
            // regeneration. Looking up by (decision_id, supplier_id) alone would
            // attempt to recreate the old supplier PO and violate the item unique key.
            $lineIds = $lines->pluck('id')->map(static fn ($id) => (string) $id)->all();
            $ownedItems = DB::table('fnb_os_purchase_order_items as pi')
                ->join('fnb_os_purchase_orders as p', 'p.id', '=', 'pi.po_id')
                ->whereIn('pi.decision_item_id', $lineIds)
                ->get(['pi.decision_item_id', 'pi.po_id', 'p.decision_id', 'p.request_id', 'p.outlet_id']);
            if ($ownedItems->isNotEmpty()) {
                if ($ownedItems->count() !== count($lineIds)
                    || $ownedItems->pluck('decision_item_id')->unique()->count() !== count($lineIds)
                    || $ownedItems->pluck('po_id')->unique()->count() !== 1
                    || $ownedItems->contains(static fn ($row) => (string) $row->decision_id !== (string) $decisionId
                        || (string) $row->request_id !== (string) $requestId
                        || (string) $row->outlet_id !== (string) $outletId)) {
                    throw ValidationException::withMessages(['po' => ['Baris approval telah terpakai sebagian/tercampur; regenerasi PO dihentikan.']]);
                }
                continue; // Already generated, including a PO with replacement supplier.
            }
            $po = DB::table('fnb_os_purchase_orders')->where('decision_id', $decisionId)
                ->where('supplier_id', (string) $supplierId)->first();
            if ($po) {
                // A supplier PO may exist without all expected lines; never silently ignore it.
                throw ValidationException::withMessages(['po' => ['PO supplier sudah ada tetapi baris approval berbeda. Periksa data sebelum regenerate.']]);
            }
            $poId = (string) Str::ulid();
            $poNumber = $request->request_number.'-PO-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT);
            $message = $this->defaultMessage($first->supplier_name_snapshot, $outletName,
                (string) $request->request_date, (string) $request->needed_date, $lines->all());
            DB::table('fnb_os_purchase_orders')->insert([
                'id' => $poId, 'decision_id' => $decisionId,
                'approved_document_id' => $docId, 'request_id' => $requestId,
                'outlet_id' => $outletId, 'outlet_name_snapshot' => $outletName,
                'supplier_id' => (string) $supplierId,
                'supplier_name_snapshot' => $first->supplier_name_snapshot,
                'supplier_address_snapshot' => $first->supplier_address_snapshot,
                'supplier_pic_snapshot' => $first->supplier_pic_snapshot,
                'supplier_phone_snapshot' => $first->supplier_phone_snapshot,
                'supplier_email_snapshot' => $first->supplier_email_snapshot,
                'po_number' => $poNumber,
                'request_date' => $request->request_date, 'needed_date' => $request->needed_date,
                'status' => 'draft', 'lock_version' => 1,
                'wa_message' => $message, 'wa_message_version' => 1,
                'generated_by_user_id' => $actor?->id,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $lineNo = 0;
            $poItems = [];
            foreach ($lines as $item) {
                $lineNo++;
                $poItems[] = [
                    'id' => (string) Str::ulid(), 'po_id' => $poId,
                    'decision_item_id' => $item->id,
                    'request_item_id' => $item->request_item_id, 'line_no' => $lineNo,
                    'sku_id' => $item->sku_id,
                    'sku_code_snapshot' => $item->sku_code_snapshot,
                    'sku_name_snapshot' => $item->sku_name_snapshot,
                    'uom_id' => $item->uom_id_snapshot,
                    'uom_code_snapshot' => $item->uom_code_snapshot,
                    'approved_qty_uom' => $item->approved_qty_uom,
                    'conversion_factor_snapshot' => $item->conversion_factor_snapshot,
                    'approved_qty_base' => $item->approved_qty_base,
                    'created_at' => $now, 'updated_at' => $now,
                ];
            }
            DB::table('fnb_os_purchase_order_items')->insert($poItems);
            $this->messageEvent($poId, 'generated', 1, $message, $actor, $now);
            DB::table('fnb_os_request_events')->insert([
                'id' => (string) Str::ulid(), 'request_id' => $requestId,
                'actor_user_id' => $actor?->id,
                'event_code' => 'fnb_po_draft_generated',
                'metadata' => json_encode(['po_id' => $poId, 'po_number' => $poNumber,
                    'supplier_id' => (string) $supplierId], JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function ensure(string $requestId, string $outletId, ?User $actor): array
    {
        DB::transaction(function () use ($requestId, $outletId, $actor): void {
            $request = DB::table('fnb_os_requests')->where('id', $requestId)
                ->where('outlet_id', $outletId)->lockForUpdate()->first();
            abort_unless($request, 404, 'Request tidak ditemukan di outlet ini.');
            $decision = DB::table('fnb_os_request_decisions')->where('request_id', $requestId)->first();
            if (! $decision || ! in_array((string) $request->status, ['approved', 'partially_approved'], true)) {
                throw ValidationException::withMessages(['status' => ['Hanya approval final dengan qty positif dapat menghasilkan PO.']]);
            }
            $this->generateInsideDecision($requestId, $outletId, (string) $decision->id, $actor);
        }, 3);
        return $this->requestDocuments($requestId, $outletId);
    }

    public function paginate(?string $outletId, array $filters): array
    {
        $query = DB::table('fnb_os_purchase_orders as p');
        if ($outletId !== null) {
            $query->where('p.outlet_id', $outletId);
        } else {
            // For ALL lists, restrict to actual outlet rows; never read warehouses/HQ.
            $query->whereIn('p.outlet_id', DB::table('outlets')->select('id')->where('type', 'outlet'));
        }
        if (! empty($filters['status'])) $query->where('p.status', $filters['status']);
        if (! empty($filters['date_from'])) $query->where('p.request_date', '>=', $filters['date_from']);
        if (! empty($filters['date_to'])) $query->where('p.request_date', '<=', $filters['date_to']);
        if (! empty($filters['q'])) {
            $q = addcslashes(trim((string) $filters['q']), '%_\\');
            $query->where(static function ($query) use ($q): void {
                $query->where('p.po_number', 'like', "%{$q}%")
                    ->orWhere('p.supplier_name_snapshot', 'like', "%{$q}%");
            });
        }
        $page = $query->select(['p.id', 'p.request_id', 'p.po_number', 'p.supplier_name_snapshot',
            'p.supplier_phone_snapshot', 'p.outlet_id', 'p.outlet_name_snapshot',
            'p.request_date', 'p.needed_date', 'p.status',
            'p.wa_message_version', 'p.updated_at'])
            ->orderByDesc('p.created_at')->orderByDesc('p.id')
            ->paginate(min(max((int) ($filters['per_page'] ?? 20), 5), 100));
        return ['items' => array_map(static fn ($item) => (array) $item, $page->items()),
            'pagination' => ['total' => $page->total(), 'per_page' => $page->perPage(),
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'from' => $page->firstItem(), 'to' => $page->lastItem()]];
    }

    public function show(string $id, string $outletId): array
    {
        $po = $this->findPo($id, $outletId);
        $items = DB::table('fnb_os_purchase_order_items')->where('po_id', $id)
            ->orderBy('line_no')->get()->map(static fn ($item) => (array) $item)->all();
        $events = DB::table('fnb_os_po_message_events')->where('po_id', $id)
            ->orderBy('occurred_at')->orderBy('id')
            ->get(['id', 'event_code', 'message_version', 'message_hash', 'actor_user_id', 'occurred_at'])
            ->map(static fn ($event) => (array) $event)->all();
        $actors = app(OutletShoppingActorNameResolver::class);
        $actorNames = $actors->namesFor(array_column($events, 'actor_user_id'));
        foreach ($events as &$event) {
            $event['actor_name'] = $actors->label($event['actor_user_id'], $actorNames);
        }
        unset($event);
        return [
            ...((array) $po), 'items' => $items, 'message_events' => $events,
            'wa_url' => $po->status === 'approved' ? $this->waUrl($po) : null,
            'document_kinds' => ['request', 'approved', 'po'],
            'prices_recorded' => collect($items)->isNotEmpty() && collect($items)->every(
                static fn ($item) => $item['actual_unit_price_idr'] !== null),
            'finance_posted' => false, 'goods_receipt_created' => false,
        ];
    }

    public function requestDocuments(string $requestId, string $outletId): array
    {
        $request = DB::table('fnb_os_requests')->where('id', $requestId)
            ->where('outlet_id', $outletId)->first();
        abort_unless($request, 404, 'Request tidak ditemukan di outlet ini.');
        $document = DB::table('fnb_os_approved_documents')->where('request_id', $requestId)->first();
        $purchaseOrders = DB::table('fnb_os_purchase_orders')->where('request_id', $requestId)
            ->where('outlet_id', $outletId)->orderBy('po_number')
            ->get(['id', 'po_number', 'supplier_name_snapshot', 'supplier_phone_snapshot', 'status']);
        return [
            'request_id' => $requestId, 'request_number' => $request->request_number,
            'approval_status' => $request->status,
            'approved_document' => $document ? [
                'id' => $document->id, 'number' => $document->document_number,
                'version' => $document->document_version,
            ] : null,
            'purchase_orders' => $purchaseOrders->map(static fn ($po) => (array) $po)->all(),
        ];
    }

    public function updateMessage(string $id, string $outletId, array $payload, ?User $actor): array
    {
        DB::transaction(function () use ($id, $outletId, $payload, $actor): void {
            $po = $this->lockPo($id, $outletId);
            if (! in_array($po->status, ['draft', 'approved', 'realizing'], true)) {
                throw ValidationException::withMessages(['status' => ['Pesan WA PO Completed tidak boleh diubah.']]);
            }
            $body = trim(str_replace("\r\n", "\n", (string) $payload['message']));
            if ($body === '' || str_contains($body, "\0")) {
                throw ValidationException::withMessages(['message' => ['Pesan tidak boleh kosong atau mengandung karakter null.']]);
            }
            if ($body === $po->wa_message) return; // idempotent no-op, no version change.
            if ((int) $po->lock_version !== (int) $payload['lock_version']) {
                throw ValidationException::withMessages(['lock_version' => ['Versi PO berubah; muat ulang pesan.']]);
            }
            $version = (int) $po->wa_message_version + 1;
            $now = now();
            DB::table('fnb_os_purchase_orders')->where('id', $id)->update([
                'wa_message' => $body, 'wa_message_version' => $version,
                'lock_version' => (int) $po->lock_version + 1,
                'updated_at' => $now,
            ]);
            $this->messageEvent($id, 'edited', $version, $body, $actor, $now);
        }, 3);
        return $this->show($id, $outletId);
    }

    public function markWhatsappOpened(string $id, string $outletId, array $payload, ?User $actor): array
    {
        DB::transaction(function () use ($id, $outletId, $payload, $actor): void {
            $po = $this->lockPo($id, $outletId);
            if ($po->status !== 'approved') {
                throw ValidationException::withMessages(['status' => ['WhatsApp order hanya dapat dibuka setelah PO Approved.']]);
            }
            if (DB::table('fnb_os_po_message_events')->where('po_id', $id)
                ->where('client_event_key', $payload['event_key'])->exists()) return;
            if ((int) $po->wa_message_version !== (int) $payload['message_version']) {
                throw ValidationException::withMessages(['message_version' => ['Pesan WA telah berubah; buka ulang detail PO.']]);
            }
            $now = now();
            DB::table('fnb_os_purchase_orders')->where('id', $id)->update(['wa_last_opened_at' => $now]);
            $this->messageEvent($id, 'wa_composer_opened', (int) $po->wa_message_version,
                $po->wa_message, $actor, $now, $payload['event_key']);
        }, 3);
        return ['recorded' => true, 'delivery_status' => 'UNKNOWN',
            'message' => 'Hanya klik buka WhatsApp yang dicatat; bukan bukti terkirim.'];
    }

    public function renderDocument(string $requestId, string $outletId, string $kind, ?string $poId = null): array
    {
        if (in_array($kind, ['request', 'approved'], true)) {
            return app(OutletShoppingRequestPrintTemplateService::class)->render($requestId, $outletId, $kind);
        }

        $request = DB::table('fnb_os_requests')->where('id', $requestId)
            ->where('outlet_id', $outletId)->first();
        abort_unless($request, 404, 'Request tidak ditemukan pada outlet ini.');
        $doc = DB::table('fnb_os_approved_documents')->where('request_id', $requestId)->first();
        $title = 'Outlet Shopping Request';
        $number = (string) $request->request_number;
        $outletName = (string) (DB::table('outlets')->where('id', $outletId)->value('name') ?: $outletId);
        $supplierName = null;
        $po = null;
        if ($kind === 'request') {
            $lines = DB::table('fnb_os_request_items')->where('request_id', $requestId)
                ->orderBy('line_no')->get();
        } elseif ($kind === 'approved') {
            abort_unless($doc, 404, 'Dokumen Approved Request belum dihasilkan.');
            $title = 'Approved Outlet Shopping Request';
            $number = (string) $doc->document_number;
            $outletName = (string) $doc->outlet_name_snapshot;
            $lines = DB::table('fnb_os_request_items as ri')
                ->join('fnb_os_request_decision_items as di', 'di.request_item_id', '=', 'ri.id')
                ->join('fnb_os_request_decisions as d', 'd.id', '=', 'di.decision_id')
                ->where('d.request_id', $requestId)->orderBy('ri.line_no')
                ->get(['ri.line_no', 'ri.sku_name_snapshot', 'ri.sku_code_snapshot',
                    'ri.qty_uom', 'ri.uom_code_snapshot', 'di.approved_qty_uom',
                    'di.supplier_name_snapshot', 'di.decision_code', 'di.notes']);
        } elseif ($kind === 'po') {
            abort_unless($poId, 404, 'PO ID diperlukan.');
            $po = $this->findPo($poId, $outletId);
            abort_unless((string) $po->request_id === $requestId, 404, 'PO tidak terkait request ini.');
            $title = 'Stock Purchase Order · '.strtoupper((string) $po->status);
            $number = (string) $po->po_number;
            $outletName = (string) $po->outlet_name_snapshot;
            $supplierName = (string) $po->supplier_name_snapshot;
            $lines = DB::table('fnb_os_purchase_order_items')->where('po_id', $poId)
                ->orderBy('line_no')->get();
        } else {
            abort(422, 'Jenis dokumen tidak dikenal.');
        }

        $rows = '';
        foreach ($lines as $line) {
            $qty = $kind === 'po' ? $line->approved_qty_uom : $line->qty_uom;
            $code = $kind === 'po' ? $line->sku_code_snapshot : $line->sku_code_snapshot;
            $name = $this->html($line->sku_name_snapshot);
            $uom = $this->html($line->uom_code_snapshot);
            $cells = '<td>'.$this->html($line->line_no).'</td><td>'.$this->html($code).'</td>'
                .'<td>'.$name.'</td><td class="number">'.$this->html($this->qty($qty)).'</td><td>'.$uom.'</td>';
            if ($kind === 'approved') {
                $cells .= '<td class="number">'.$this->html($this->qty($line->approved_qty_uom)).'</td>'
                    .'<td>'.$this->html($line->supplier_name_snapshot ?: 'Ditolak').'</td>'
                    .'<td>'.$this->html($line->notes).'</td>';
            } elseif ($kind === 'po') {
                $cells .= '<td class="number">'.$this->html($line->actual_unit_price_idr === null
                    ? 'Belum diisi' : $this->idr($line->actual_unit_price_idr)).'</td>'
                    .'<td class="number">'.$this->html($line->actual_line_total_idr === null
                    ? '-' : $this->idr($line->actual_line_total_idr)).'</td>';
            }
            $rows .= '<tr>'.$cells.'</tr>';
        }
        $heading = '<th>No</th><th>SKU</th><th>Item</th><th>Qty '.($kind === 'po' ? 'Order' : 'Request').'</th><th>UoM</th>';
        if ($kind === 'approved') $heading .= '<th>Approved Qty</th><th>Supplier</th><th>Alasan</th>';
        if ($kind === 'po') $heading .= '<th>Harga Aktual/UoM (IDR)</th><th>Jumlah (IDR)</th>';
        $outlet = $this->html($outletName);
        $meta = $supplierName ? '<div><strong>Supplier:</strong> '.$this->html($supplierName).'</div>' : '';
        if ($kind === 'po' && $po !== null) {
            $actors = app(OutletShoppingActorNameResolver::class);
            $names = $actors->namesFor([$po->generated_by_user_id ?? null]);
            $meta .= '<div><strong>Disusun oleh:</strong> '
                .$this->html($actors->label($po->generated_by_user_id ?? null, $names)).'</div>';
        }
        $footer = '<p class="foot">V20 · Dokumen berdasarkan snapshot permintaan, keputusan, dan PO; bukan tanda posting Finance / stok.</p>';
        if ($kind === 'po' && $po !== null) {
            $footer = '<div class="meta"><strong>Subtotal:</strong> Rp '.$this->html($this->idr($po->amount_subtotal_idr))
                .' · <strong>Pajak:</strong> Rp '.$this->html($this->idr($po->tax_idr))
                .' · <strong>Ongkir:</strong> Rp '.$this->html($this->idr($po->shipping_idr))
                .' · <strong>Diskon:</strong> Rp '.$this->html($this->idr($po->discount_idr))
                .' · <strong>Total:</strong> Rp '.$this->html($this->idr($po->amount_grand_total_idr))
                .'</div><p class="foot">Bukti invoice tersedia pada unduhan terotorisasi PO. Status Finance PENDING, belum dijurnal hingga iterasi integrasi Finance.</p>';
        }
        $html = '<!doctype html><html lang="id"><head><meta charset="utf-8"><title>'.$this->html($title).'</title>'
            .'<style>body{font-family:Arial,sans-serif;color:#111827;padding:30px;line-height:1.45}h1{font-size:19px}h2{font-size:13px}'
            .'table{width:100%;border-collapse:collapse;margin-top:16px;font-size:11px}th,td{border:1px solid #a1a1aa;padding:7px;text-align:left}'
            .'th{background:#f4f4f5}.number{text-align:right}.meta{font-size:12px}.foot{margin-top:30px;font-size:10px;color:#64748b}'
            .'@media print{body{padding:0}@page{size:A4;margin:14mm}}</style></head><body>'
            .'<h1>'.$this->html($title).'</h1><div class="meta"><div><strong>Nomor:</strong> '.$this->html($number).'</div>'
            .'<div><strong>Outlet:</strong> '.$outlet.'</div>'.$meta
            .'<div><strong>Tanggal Request:</strong> '.$this->html($this->date((string) $request->request_date)).'</div>'
            .'<div><strong>Tanggal Kebutuhan:</strong> '.$this->html($this->date((string) $request->needed_date)).'</div>'
            .'<div><strong>Status:</strong> '.$this->html($kind === 'po' ? $po->status : $request->status).'</div></div>'
            .'<table><thead><tr>'.$heading.'</tr></thead><tbody>'.$rows.'</tbody></table>'
            .$footer
            .'</body></html>';
        $safeFile = preg_replace('/[^A-Za-z0-9_-]+/', '_', $number);
        return ['html' => $html, 'filename' => $safeFile.'.html'];
    }

    /** Generate the standard order text using immutable PO line items and new supplier. */
    public function messageForReplacement(object $po, string $supplierName): string
    {
        $lines = DB::table('fnb_os_purchase_order_items')
            ->where('po_id', $po->id)->orderBy('line_no')
            ->get(['sku_name_snapshot', 'approved_qty_uom', 'uom_code_snapshot'])->all();
        if ($lines === []) {
            throw ValidationException::withMessages(['items' => ['PO tanpa item tidak dapat diganti supplier.']]);
        }
        return $this->defaultMessage($supplierName, (string) $po->outlet_name_snapshot,
            (string) $po->request_date, (string) $po->needed_date, $lines);
    }

    /** Preserve each regenerated WhatsApp version in the existing append-only timeline. */
    public function recordReplacementMessage(string $poId, int $version, string $body, ?User $actor): void
    {
        $this->messageEvent($poId, 'supplier_reassigned', $version, $body, $actor, now());
    }

    private function defaultMessage(string $supplierName, string $outletName,
        string $requestDate, string $neededDate, array $lines): string
    {
        $message = "LIST ORDER {$supplierName}\n\nOUTLET : {$outletName}\n"
            .'Tanggal : '.$this->date($requestDate)."\n"
            .'Dikirim : '.$this->date($neededDate)."\n\n";
        $counter = 0;
        foreach ($lines as $line) {
            $counter++;
            $message .= $counter.'. '.$line->sku_name_snapshot.' - '
                .$this->qty($line->approved_qty_uom).' '.$line->uom_code_snapshot."\n";
        }
        return trim($message);
    }

    private function qty(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
    }

    private function idr(mixed $value): string
    {
        return $value === null ? 'Belum diisi' : number_format((float) $value, 0, ',', '.');
    }

    private function date(string $value): string
    {
        return date('d/m/y', strtotime($value));
    }

    private function waUrl(object $po): string
    {
        return 'https://wa.me/'.rawurlencode((string) $po->supplier_phone_snapshot)
            .'?text='.rawurlencode((string) $po->wa_message);
    }

    private function messageEvent(string $poId, string $code, int $version, string $body,
        ?User $actor, mixed $at, ?string $eventKey = null): void
    {
        DB::table('fnb_os_po_message_events')->insert([
            'id' => (string) Str::ulid(), 'po_id' => $poId, 'event_code' => $code,
            'client_event_key' => $eventKey,
            'message_version' => $version, 'message_hash' => hash('sha256', $body),
            // Versioned generated/edited events own full snapshots; WA-open event references their hash/version.
            'message_snapshot' => $code === 'wa_composer_opened' ? null : $body,
            'actor_user_id' => $actor?->id,
            'occurred_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function html(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function lockPo(string $id, string $outletId): object
    {
        $row = DB::table('fnb_os_purchase_orders')->where('id', $id)
            ->where('outlet_id', $outletId)->lockForUpdate()->first();
        abort_unless($row, 404, 'PO tidak ditemukan pada outlet ini.');
        return $row;
    }

    private function findPo(string $id, string $outletId): object
    {
        $row = DB::table('fnb_os_purchase_orders')->where('id', $id)
            ->where('outlet_id', $outletId)->first();
        abort_unless($row, 404, 'PO tidak ditemukan pada outlet ini.');
        return $row;
    }
}
