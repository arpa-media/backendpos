<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/** Bounded, outlet-scoped, read-only audit. Never repairs/updates stock or GL. */
final class OutletShoppingV21I11AuditCommand extends Command
{
    protected $signature = 'outlet-shopping:v21-i11-audit
        {--outlet= : ULID outlet yang diaudit (wajib)}
        {--limit=100 : Jumlah PO terbaru, 1–300}
        {--strict : Warning juga menyebabkan exit non-zero}';

    protected $description = 'Audit read-only outlet shopping: split supplier, GR/stock exactly-once, Finance PO/GR, AP settlement';

    public function handle(): int
    {
        $outlet = trim((string) $this->option('outlet'));
        $limit = (int) $this->option('limit');
        if ($outlet === '' || strlen($outlet) > 36 || $limit < 1 || $limit > 300) {
            $this->error('Wajib --outlet=<ID outlet> dan --limit antara 1–300.');
            return self::FAILURE;
        }
        $required = [
            'fnb_os_purchase_orders', 'fnb_os_purchase_order_items', 'fnb_os_request_decision_items',
            'fnb_os_goods_receipts', 'fnb_os_gr_batches', 'fnb_os_gr_batch_items',
            'fnb_os_po_finance_outbox', 'fnb_os_gr_finance_outbox', 'fnb_os_finance_payments',
            'stk_goods_receipts', 'stk_goods_receipt_items', 'stk_inventory_movements',
            'finance_journal_entries', 'finance_general_postings',
        ];
        foreach ($required as $table) {
            if (! Schema::hasTable($table)) {
                $this->error("MISSING table {$table}. Lengkapi migrasi V20 / V21-I07 / I10.");
                return self::FAILURE;
            }
        }

        $errors = 0;
        $warnings = 0;
        $report = function (string $severity, string $code, string $reference, string $message)
            use (&$errors, &$warnings): void {
            $line = "[{$code}] {$reference}: {$message}";
            if ($severity === 'ERROR') {
                $errors++;
                $this->error($line);
            } else {
                $warnings++;
                $this->warn($line);
            }
        };

        $pos = DB::table('fnb_os_purchase_orders')
            ->where('outlet_id', $outlet)->orderByDesc('created_at')->orderByDesc('id')
            ->limit($limit)->get(['id', 'po_number', 'decision_id', 'supplier_id',
                'outlet_id', 'status', 'amount_grand_total_idr']);
        if ($pos->isEmpty()) {
            $this->info('Tidak ada PO untuk outlet tersebut. Tidak ada data diubah.');
            return self::SUCCESS;
        }
        $poIds = $pos->pluck('id')->all();
        $poMap = $pos->keyBy('id');
        $items = DB::table('fnb_os_purchase_order_items as pi')
            ->leftJoin('fnb_os_request_decision_items as di', 'di.id', '=', 'pi.decision_item_id')
            ->whereIn('pi.po_id', $poIds)
            ->get(['pi.po_id', 'pi.id', 'pi.approved_qty_uom', 'di.supplier_id']);
        $itemsByPo = $items->groupBy('po_id');
        $grs = DB::table('fnb_os_goods_receipts')->where('outlet_id', $outlet)
            ->whereIn('po_id', $poIds)->get(['id', 'po_id', 'status'])->keyBy('po_id');
        $grIds = $grs->pluck('id')->all();
        $batches = $grIds === [] ? collect() : DB::table('fnb_os_gr_batches')
            ->where('outlet_id', $outlet)->whereIn('gr_id', $grIds)
            ->get(['id', 'gr_id', 'batch_no', 'mode', 'status', 'stock_receipt_id']);
        $batchesByGr = $batches->groupBy('gr_id');
        $receiptIds = $batches->pluck('stock_receipt_id')->filter()->unique()->values()->all();
        $receipts = $receiptIds === [] ? collect() : DB::table('stk_goods_receipts')
            ->where('outlet_id', $outlet)->whereIn('id', $receiptIds)
            ->get(['id', 'status', 'receipt_type', 'supplier_document_number'])->keyBy('id');

        $receiptLines = $receiptIds === [] ? collect() : DB::table('stk_goods_receipt_items')
            ->whereIn('goods_receipt_id', $receiptIds)->get(['id', 'goods_receipt_id']);
        $movementRows = $receiptIds === [] ? collect() : DB::table('stk_inventory_movements')
            ->where('reference_type', 'stk_goods_receipt')
            ->where('movement_type', 'goods_receipt')->whereIn('reference_id', $receiptIds)
            ->select('reference_id', 'reference_line_id', DB::raw('COUNT(*) as movement_count'))
            ->groupBy('reference_id', 'reference_line_id')->get()
            ->keyBy(fn ($m) => $m->reference_id.'|'.$m->reference_line_id);

        $poFinance = DB::table('fnb_os_po_finance_outbox')
            ->where('outlet_id', $outlet)->whereIn('po_id', $poIds)
            ->get(['id', 'po_id', 'status', 'finance_journal_id', 'finance_general_posting_id',
                'posting_amount_idr'])->keyBy('po_id');
        $grFinance = $grIds === [] ? collect() : DB::table('fnb_os_gr_finance_outbox')
            ->where('outlet_id', $outlet)->whereIn('gr_id', $grIds)
            ->get(['id', 'gr_id', 'status', 'finance_journal_id'])->keyBy('gr_id');
        $payments = DB::table('fnb_os_finance_payments')
            ->where('outlet_id', $outlet)->whereIn('po_id', $poIds)
            ->get(['id', 'po_id', 'status', 'amount_idr', 'finance_journal_id',
                'finance_general_posting_id', 'proof_storage_path']);
        $paymentsByPo = $payments->groupBy('po_id');

        $journalIds = $poFinance->pluck('finance_journal_id')
            ->merge($grFinance->pluck('finance_journal_id'))
            ->merge($payments->pluck('finance_journal_id'))->filter()->unique()->values()->all();
        $journals = $journalIds === [] ? collect() : DB::table('finance_journal_entries')
            ->whereIn('id', $journalIds)->get(['id', 'status', 'outlet_id'])->keyBy('id');

        foreach ($pos as $po) {
            $reference = (string) $po->po_number;
            $poItems = $itemsByPo->get($po->id, collect());
            if ($poItems->isEmpty()) $report('ERROR', 'PO_NO_LINES', $reference, 'PO tidak memiliki baris.');
            foreach ($poItems as $item) {
                if ((string) $item->supplier_id !== (string) $po->supplier_id) {
                    $report('ERROR', 'SUPPLIER_SPLIT', $reference,
                        'Supplier baris '.$item->id.' tidak sama dengan supplier PO; perlu periksa approve per supplier.');
                }
                if ((float) $item->approved_qty_uom <= 0) {
                    $report('ERROR', 'INVALID_QTY', $reference, 'Qty approved tidak positif pada '.$item->id.'.');
                }
            }
            $gr = $grs->get($po->id);
            if ($po->status === 'completed' && (! $gr || $gr->status !== 'completed')) {
                $report('WARN', 'AWAITING_GR', $reference,
                    'PO direalisasi tetapi GR belum Completed; pastikan receiving belum tertahan.');
            }
            if ($gr && $gr->status === 'completed') {
                $finals = $batchesByGr->get($gr->id, collect())->where('mode', 'final');
                if ($finals->count() !== 1) {
                    $report('ERROR', 'GR_FINAL_BATCH', $reference,
                        'GR Completed harus punya tepat satu batch final, ditemukan '.$finals->count().'.');
                }
                if ($po->status !== 'completed') {
                    $report('ERROR', 'PO_GR_STATUS', $reference, 'GR completed tetapi PO tidak Completed.');
                }
            }
            $fpo = $poFinance->get($po->id);
            if ($po->status === 'completed' && (! $fpo || $fpo->status !== 'posted')) {
                $report('WARN', 'PO_FINANCE_PENDING', $reference,
                    'Jurnal hutang belum Posted; periksa mapping/queue Finance.');
            }
            if ($fpo && $fpo->status === 'posted') {
                $this->checkJournal($journals, $fpo->finance_journal_id, $outlet,
                    $reference, 'PO_GL', $report);
            }
            if ($gr) {
                $fgr = $grFinance->get($gr->id);
                if ($gr->status === 'completed' && (! $fgr
                    || ! in_array($fgr->status, ['posted', 'not_applicable'], true))) {
                    $report('WARN', 'GR_FINANCE_PENDING', $reference,
                        'GR selesai tetapi Finance GR belum Posted/not_applicable.');
                }
                if ($fgr && $fgr->status === 'posted') {
                    $this->checkJournal($journals, $fgr->finance_journal_id, $outlet,
                        $reference, 'GR_GL', $report);
                    if (! $fpo || $fpo->status !== 'posted') {
                        $report('ERROR', 'GR_PARENT_GL', $reference, 'GR Finance Posted tanpa PO Finance Posted.');
                    }
                }
            }
            $paidCents = 0;
            foreach ($paymentsByPo->get($po->id, collect()) as $payment) {
                if (! Storage::disk('local')->exists((string) $payment->proof_storage_path)) {
                    $report('ERROR', 'PAYMENT_PROOF', $reference,
                        'Bukti pembayaran '.$payment->id.' tidak ditemukan pada disk privat.');
                }
                if ($payment->status !== 'posted') continue;
                $paidCents += $this->toCents((string) $payment->amount_idr);
                $this->checkJournal($journals, $payment->finance_journal_id, $outlet,
                    $reference, 'PAYMENT_GL', $report);
            }
            if ($paidCents > 0) {
                if (! $fpo || $fpo->status !== 'posted') {
                    $report('ERROR', 'PAYMENT_PARENT', $reference, 'Pembayaran aktif tanpa posting hutang induk.');
                } elseif ($paidCents > $this->toCents((string) ($fpo->posting_amount_idr ?? '0'))) {
                    $report('ERROR', 'OVERPAYMENT', $reference, 'Jumlah pembayaran melebihi nominal hutang PO.');
                }
            }
        }
        foreach ($batches as $batch) {
            if (! $batch->stock_receipt_id) continue;
            $receipt = $receipts->get($batch->stock_receipt_id);
            $label = 'GR batch '.$batch->id;
            if (! $receipt || $receipt->status !== 'released'
                || $receipt->receipt_type !== 'outlet_shopping'
                || (string) $receipt->supplier_document_number !== 'FNB-OS:'.(string) $batch->id) {
                $report('ERROR', 'STOCK_RECEIPT', $label, 'Stock receipt tidak valid/released atau provenance salah.');
                continue;
            }
            $receiptItems = $receiptLines->where('goods_receipt_id', $receipt->id);
            if ($receiptItems->isEmpty()) {
                $report('ERROR', 'STOCK_EMPTY', $label, 'Receipt stock tanpa item.');
            }
            foreach ($receiptItems as $line) {
                $movement = $movementRows->get($receipt->id.'|'.$line->id);
                if ((int) ($movement->movement_count ?? 0) !== 1) {
                    $report('ERROR', 'STOCK_EXACTLY_ONCE', $label,
                        'Item stock '.$line->id.' punya '.(int) ($movement->movement_count ?? 0).' movement, harus 1.');
                }
            }
        }
        $this->line('Audit '.$pos->count().' PO terbaru outlet '.$outlet.
            ': '.$errors.' error, '.$warnings.' warning. Read-only; tidak ada data diubah.');
        return $errors > 0 || ($this->option('strict') && $warnings > 0)
            ? self::FAILURE : self::SUCCESS;
    }

    private function checkJournal($journals, ?string $journalId, string $outlet,
        string $document, string $code, callable $report): void
    {
        $journal = $journalId ? $journals->get($journalId) : null;
        if (! $journal || $journal->status !== 'POSTED' || (string) $journal->outlet_id !== $outlet) {
            $report('ERROR', $code, $document, 'Jurnal POSTED hilang, reversed, atau salah outlet.');
        }
    }

    private function toCents(string $decimal): int
    {
        $decimal = trim($decimal);
        if (! preg_match('/^\d{1,15}(?:\.\d{1,2})?$/', $decimal)) return 0;
        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');
        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }
}
