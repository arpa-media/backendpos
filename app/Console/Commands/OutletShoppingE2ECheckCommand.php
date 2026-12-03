<?php

namespace App\Console\Commands;

use App\Support\Finance\FinanceScopeResolver;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * V20-I11: scoped, bounded, READ-ONLY data-integrity audit of the whole FnB Outlet Shopping chain.
 * It never retries an outbox, changes inventory, or posts/reverses Finance entries.
 */
final class OutletShoppingE2ECheckCommand extends Command
{
    protected $signature = 'fnb-os:e2e-check
        {--outlet= : Required outlet ULID; never scan every outlet implicitly}
        {--days=30 : Request-date lookback (1..370)}
        {--limit=250 : Max requests to inspect (1..500)}
        {--strict : Exit failure on warnings as well as errors}
        {--json : Emit machine-readable JSON}';

    protected $description = 'Read-only V20 Outlet Shopping request -> PO -> GR -> stock -> Finance reconciliation';

    public function handle(): int
    {
        $started = microtime(true);
        $outlet = trim((string) $this->option('outlet'));
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT);
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($outlet === '' || strlen($outlet) > 36 || $days === false || $days < 1 || $days > 370
            || $limit === false || $limit < 1 || $limit > 500) {
            $this->error('Gunakan --outlet=<ID> --days=1..370 --limit=1..500. Audit hanya untuk satu outlet.');
            return self::FAILURE;
        }

        $required = [
            'outlets', 'fnb_os_requests', 'fnb_os_request_items', 'fnb_os_request_decisions',
            'fnb_os_request_decision_items', 'fnb_os_approved_documents', 'fnb_os_purchase_orders',
            'fnb_os_purchase_order_items', 'fnb_os_po_invoices', 'fnb_os_goods_receipts',
            'fnb_os_goods_receipt_items', 'fnb_os_gr_batches', 'fnb_os_gr_batch_items',
            'fnb_os_po_finance_outbox', 'fnb_os_gr_finance_outbox', 'fnb_os_finance_account_mappings',
            'stk_goods_receipts', 'stk_goods_receipt_items', 'stk_inventory_movements',
            'finance_general_postings', 'finance_journal_entries', 'finance_general_posting_journals',
            'finance_outlet_company_mappings',
        ];
        $missing = array_values(array_filter($required, static fn (string $t) => ! Schema::hasTable($t)));
        if ($missing !== []) {
            $this->error('Migrasi V20 I01..I10 / Finance belum lengkap: '.implode(', ', $missing));
            return self::FAILURE;
        }

        try {
            if (! DB::table('outlets')->where('id', $outlet)->exists()) {
                $this->error('ID outlet tidak ditemukan.');
                return self::FAILURE;
            }
            return $this->audit($outlet, $days, $limit, $started);
        } catch (Throwable $error) {
            report($error);
            $this->error('Audit gagal karena database/schema tidak konsisten ('.class_basename($error).'). Lihat log Laravel.');
            return self::FAILURE;
        }
    }

    private function audit(string $outlet, int $days, int $limit, float $started): int
    {
        $errors = 0; $warnings = 0; $samples = [];
        $add = static function (string $severity, string $code, string $id, string $detail) use (&$errors, &$warnings, &$samples): void {
            if ($severity === 'error') $errors++; else $warnings++;
            if (count($samples) < 100) $samples[] = compact('severity', 'code', 'id', 'detail');
        };
        $from = CarbonImmutable::now('Asia/Makassar')->subDays($days)->toDateString();
        $query = DB::table('fnb_os_requests')->where('outlet_id', $outlet)
            ->where('request_date', '>=', $from)->orderByDesc('request_date')->orderByDesc('id');
        $requests = (clone $query)->limit($limit)->get()->keyBy('id');
        $hasMore = (clone $query)->offset($limit)->limit(1)->exists();
        $requestIds = $requests->keys()->all();

        // All joins are bounded by the sampled request/PO/GR IDs, never a full-table report.
        $forIds = static function (string $table, string $column, array $ids) {
            return $ids === [] ? collect() : DB::table($table)->whereIn($column, $ids)->get();
        };
        $items = $forIds('fnb_os_request_items', 'request_id', $requestIds)->groupBy('request_id');
        $decisions = $forIds('fnb_os_request_decisions', 'request_id', $requestIds)->keyBy('request_id');
        $decisionIds = $decisions->pluck('id')->all();
        $decisionLines = $forIds('fnb_os_request_decision_items', 'decision_id', $decisionIds)->groupBy('decision_id');
        $documents = $forIds('fnb_os_approved_documents', 'request_id', $requestIds)->keyBy('request_id');
        $poRows = $forIds('fnb_os_purchase_orders', 'request_id', $requestIds);
        $pos = $poRows->groupBy('request_id');
        $poIds = $poRows->pluck('id')->all();
        $poItems = $forIds('fnb_os_purchase_order_items', 'po_id', $poIds)->groupBy('po_id');
        $invoices = $forIds('fnb_os_po_invoices', 'po_id', $poIds)->groupBy('po_id');
        $poFinance = $forIds('fnb_os_po_finance_outbox', 'po_id', $poIds)->groupBy('po_id');
        $grRows = $forIds('fnb_os_goods_receipts', 'po_id', $poIds);
        $grs = $grRows->keyBy('po_id');
        $grIds = $grRows->pluck('id')->all();
        $grItems = $forIds('fnb_os_goods_receipt_items', 'gr_id', $grIds)->groupBy('gr_id');
        $grFinance = $forIds('fnb_os_gr_finance_outbox', 'gr_id', $grIds)->groupBy('gr_id');
        $batchRows = $forIds('fnb_os_gr_batches', 'gr_id', $grIds);
        $batches = $batchRows->groupBy('gr_id');
        $batchIds = $batchRows->pluck('id')->all();
        $batchLines = $forIds('fnb_os_gr_batch_items', 'batch_id', $batchIds)->groupBy('gr_item_id');
        $batchHasPositive = $batchLines->flatten(1)
            ->filter(static fn ($line) => (float) $line->qty_delta_uom > 0)->pluck('batch_id')->flip();
        $stockIds = $batchRows->pluck('stock_receipt_id')->filter()->unique()->values()->all();
        $stocks = $forIds('stk_goods_receipts', 'id', $stockIds)->keyBy('id');
        $stockLines = $forIds('stk_goods_receipt_items', 'goods_receipt_id', $stockIds);
        $stockLinesByReceipt = $stockLines->groupBy('goods_receipt_id');
        $movements = $stockIds === [] ? collect() : DB::table('stk_inventory_movements')
            ->whereIn('reference_id', $stockIds)->where('reference_type', 'stk_goods_receipt')
            ->where('movement_type', 'goods_receipt')->get()->groupBy('reference_line_id');

        $outboxes = $poFinance->flatten(1)->concat($grFinance->flatten(1));
        $journalIds = $outboxes->pluck('finance_journal_id')->filter()->unique()->values()->all();
        $generalIds = $outboxes->pluck('finance_general_posting_id')->filter()->unique()->values()->all();
        $journals = $forIds('finance_journal_entries', 'id', $journalIds)->keyBy('id');
        $generals = $forIds('finance_general_postings', 'id', $generalIds)->keyBy('id');
        $links = $forIds('finance_general_posting_journals', 'general_posting_id', $generalIds)
            ->groupBy('general_posting_id');

        $company = null;
        try {
            // Exactly the same PT-resolution policy used by the V20-I10 posting service.
            $company = (string) app(FinanceScopeResolver::class)->resolve(null, $outlet)['company_code'];
        } catch (InvalidArgumentException $scopeError) {
            $add('warning', 'PT_MAPPING_MISSING', $outlet, 'Mapping Finance PT/outlet tidak lolos policy active/effective.');
        }
        if ($company && ! DB::table('fnb_os_finance_account_mappings')->where('outlet_id', $outlet)
            ->where('company_code', $company)->where('is_active', true)->exists()) {
            $add('warning', 'COA_MAPPING_MISSING', $outlet, 'COA Transit/AP/Inventory per outlet belum aktif.');
        }

        $checkFinance = static function (string $kind, object $source, $rows) use (
            $outlet, $company, $journals, $generals, $links, $add
        ): void {
            if ($rows->count() !== 1) {
                $add('error', 'FIN_OUTBOX_CARDINALITY', (string) $source->id,
                    "{$kind}: harus 1 outbox, ditemukan {$rows->count()}.");
                return;
            }
            $event = $rows->first();
            if ((string) $event->outlet_id !== $outlet) {
                $add('error', 'FIN_OUTLET_MISMATCH', (string) $event->id, 'Event Finance lintas outlet.');
            }
            if ($event->status === 'not_applicable') {
                if ($kind === 'PO') $add('error', 'FIN_PO_NOT_APPLICABLE', (string) $event->id, 'PO tidak boleh not_applicable.');
                return;
            }
            if (! in_array((string) $event->status, ['posted', 'reversed'], true)) {
                $age = CarbonImmutable::parse((string) $event->created_at)->diffInMinutes(CarbonImmutable::now());
                $add('warning', 'FIN_'.strtoupper((string) $event->status), (string) $event->id,
                    "{$kind} menunggu posting/rekonsiliasi; usia ~".(int) $age.' menit.');
                return;
            }
            $journal = $journals->get($event->finance_journal_id);
            $general = $generals->get($event->finance_general_posting_id);
            if (! $journal || ! $general) {
                $add('error', 'FIN_ORPHAN_POSTING', (string) $event->id, 'Jurnal/General Posting tidak ditemukan.');
                return;
            }
            $expectedSource = 'FNB-OS-'.$kind.':'.(string) $source->id;
            if ((string) $general->source_key !== $expectedSource
                || (string) $general->outlet_id !== $outlet
                || (string) $journal->outlet_id !== $outlet
                || ($company && ((string) $general->company_code !== $company || (string) $journal->company_code !== $company))) {
                $add('error', 'FIN_SOURCE_SCOPE_MISMATCH', (string) $event->id, 'Source key, outlet, atau PT jurnal tidak cocok.');
            }
            $expectedStatus = $event->status === 'posted' ? 'POSTED' : 'REVERSED';
            if ((string) $journal->status !== $expectedStatus) {
                $add('error', 'FIN_JOURNAL_STATUS', (string) $event->id, 'Status outbox dan jurnal tidak sinkron.');
            }
            if ($event->status === 'posted' && (string) $general->status !== 'POSTED') {
                $add('error', 'FIN_GENERAL_STATUS', (string) $event->id, 'Outbox POSTED tetapi General Posting tidak POSTED.');
            }
            if (abs((float) $journal->total_debit - (float) $journal->total_credit) > 0.01
                || abs((float) $journal->total_debit - (float) $event->posting_amount_idr) > 0.01
                || abs((float) $general->amount - (float) $event->posting_amount_idr) > 0.01) {
                $add('error', 'FIN_UNBALANCED', (string) $event->id, 'Debit/credit/jumlah outbox berbeda.');
            }
            $matched = $links->get($general->id, collect())->contains(
                static fn ($link) => (string) $link->journal_entry_id === (string) $journal->id
            );
            if (! $matched) $add('error', 'FIN_POSTING_LINK_MISSING', (string) $event->id, 'Relasi General Posting ke jurnal tidak ada.');
        };

        foreach ($requests as $request) {
            $id = (string) $request->id;
            $lines = $items->get($id, collect());
            if ($lines->isEmpty()) $add('error', 'REQ_EMPTY', $id, 'Request tanpa baris SKU.');
            if ($request->needed_date < $request->request_date) {
                $add('error', 'REQ_DATE_ORDER', $id, 'Tanggal kebutuhan mendahului tanggal request.');
            }
            foreach ($lines as $line) {
                if ((float) $line->qty_uom <= 0 || (float) $line->qty_base <= 0
                    || (float) $line->conversion_factor_snapshot <= 0) {
                    $add('error', 'REQ_QTY_INVALID', (string) $line->id, 'Qty/conversion UoM tidak positif.');
                }
            }
            $decision = $decisions->get($id);
            $isDecided = in_array((string) $request->status, ['approved', 'partially_approved', 'rejected'], true);
            if ($isDecided && ! $decision) $add('error', 'APR_MISSING', $id, 'Request final tanpa keputusan.');
            if (! $isDecided && $decision) $add('error', 'APR_STATUS_DRIFT', $id, 'Ada keputusan, status request belum final.');
            if ($decision) {
                if ((string) $decision->outlet_id !== $outlet || (string) $decision->decision_code !== (string) $request->status) {
                    $add('error', 'APR_SCOPE_STATUS', $id, 'Keputusan tidak sesuai outlet/status request.');
                }
                $approved = 0;
                $approvedSuppliers = [];
                foreach ($decisionLines->get($decision->id, collect()) as $line) {
                    $qty = (float) $line->approved_qty_uom;
                    if ($qty < 0 || $qty > (float) $line->requested_qty_uom_snapshot + 0.0001) {
                        $add('error', 'APR_OVER_QTY', (string) $line->id, 'Approved qty di luar 0..requested.');
                    }
                    if ($qty > 0) {
                        $approved++;
                        if (! $line->supplier_id) $add('error', 'APR_NO_SUPPLIER', (string) $line->id, 'Item disetujui tanpa supplier.');
                        else $approvedSuppliers[(string) $line->supplier_id] = true;
                    }
                }
                if ($isDecided && $request->status !== 'rejected' && $approved === 0) {
                    $add('error', 'APR_ZERO_APPROVAL', $id, 'Status approved tetapi tidak ada qty positif.');
                }
                if ($request->status === 'rejected' && $approved !== 0) {
                    $add('error', 'APR_REJECT_WITH_QTY', $id, 'Rejected tetapi masih ada qty positif.');
                }
                if ($approved > 0 && ! $documents->has($id)) {
                    $add('error', 'DOC_MISSING', $id, 'Dokumen approved request belum dibuat.');
                }
                $poSuppliers = $pos->get($id, collect())->pluck('supplier_id')->map(static fn ($x) => (string) $x)->all();
                foreach (array_keys($approvedSuppliers) as $supplierId) {
                    if (! in_array($supplierId, $poSuppliers, true)) {
                        $add('error', 'PO_SUPPLIER_MISSING', $id, 'PO untuk salah satu supplier approved belum terbentuk.');
                    }
                }
                if ($request->status === 'rejected' && $poSuppliers !== []) {
                    $add('error', 'PO_REJECTED_REQUEST', $id, 'PO terbuat untuk request yang ditolak.');
                }
            }

            foreach ($pos->get($id, collect()) as $po) {
                if ((string) $po->outlet_id !== $outlet || ! $decision
                    || (string) $po->decision_id !== (string) $decision->id) {
                    $add('error', 'PO_REQUEST_SCOPE', (string) $po->id, 'PO tidak sesuai decision/outlet.');
                }
                if ($poItems->get($po->id, collect())->isEmpty()) {
                    $add('error', 'PO_EMPTY', (string) $po->id, 'PO tanpa item.');
                }
                if ((string) $po->status !== 'completed') continue;
                if (! $po->completed_at || (float) $po->amount_grand_total_idr <= 0) {
                    $add('error', 'PO_COMPLETION_INVALID', (string) $po->id, 'Completed PO tanpa waktu/nilai valid.');
                }
                if ($invoices->get($po->id, collect())->isEmpty()) {
                    $add('error', 'PO_INVOICE_MISSING', (string) $po->id, 'Completed PO belum memiliki invoice.');
                }
                $actualSubtotal = $poItems->get($po->id, collect())
                    ->sum(static fn ($item) => (float) ($item->actual_line_total_idr ?? 0));
                $actualGrand = $actualSubtotal + (float) $po->tax_idr
                    + (float) $po->shipping_idr - (float) $po->discount_idr;
                if (abs($actualSubtotal - (float) $po->amount_subtotal_idr) > 0.01
                    || abs($actualGrand - (float) $po->amount_grand_total_idr) > 0.01) {
                    $add('error', 'PO_ACTUAL_AMOUNT_DRIFT', (string) $po->id,
                        'Subtotal, tax, shipping, discount dan grand total actual berbeda.');
                }
                $checkFinance('PO', $po, $poFinance->get($po->id, collect()));
                $gr = $grs->get($po->id);
                if (! $gr) {
                    $add('error', 'GR_DRAFT_MISSING', (string) $po->id, 'PO completed tanpa draft/GR.');
                    continue;
                }
                if ((string) $gr->request_id !== $id || (string) $gr->outlet_id !== $outlet) {
                    $add('error', 'GR_SCOPE', (string) $gr->id, 'GR berbeda dari PO request/outlet.');
                }
                $receivedLines = $grItems->get($gr->id, collect());
                if ($receivedLines->isEmpty()) $add('error', 'GR_EMPTY', (string) $gr->id, 'GR tidak memiliki item.');
                $grBatches = $batches->get($gr->id, collect())->sortBy('batch_no');
                $grStockValue = 0.0;
                $finalBatches = $grBatches->filter(static fn ($b) => $b->mode === 'final');
                if ($finalBatches->count() > 1 || ($gr->status === 'completed') !== ($finalBatches->count() === 1)) {
                    $add('error', 'GR_FINAL_STATE', (string) $gr->id, 'Status selesai dan batch final tidak cocok.');
                }
                foreach ($receivedLines as $line) {
                    $sum = $batchLines->get($line->id, collect())->sum(static fn ($x) => (float) $x->qty_delta_uom);
                    if ((float) $line->qty_received_uom < -0.0001
                        || (float) $line->qty_received_uom > (float) $line->qty_expected_uom + 0.0001
                        || abs($sum - (float) $line->qty_received_uom) > 0.0001) {
                        $add('error', 'GR_QTY_LEDGER_MISMATCH', (string) $line->id, 'Qty diterima, batch, dan qty expected tidak cocok.');
                    }
                }
                foreach ($grBatches as $batch) {
                    if ((string) $batch->outlet_id !== $outlet || $batch->status !== 'posted') {
                        $add('error', 'GR_BATCH_SCOPE', (string) $batch->id, 'Batch GR outlet/status tidak sah.');
                    }
                    if (! $batch->stock_receipt_id) {
                        if ($batchHasPositive->has($batch->id)) $add('error', 'STOCK_RECEIPT_MISSING', (string) $batch->id,
                            'Batch dengan qty positif tanpa stock receipt.');
                        continue; // A zero-qty final may have no stock mutation.
                    }
                    $stock = $stocks->get($batch->stock_receipt_id);
                    if (! $stock || (string) $stock->outlet_id !== $outlet
                        || $stock->receipt_type !== 'outlet_shopping' || $stock->status !== 'released') {
                        $add('error', 'STOCK_RECEIPT_STATE', (string) $batch->id, 'Receipt stok hilang/salah outlet/belum released.');
                    }
                    foreach ($stockLinesByReceipt->get($batch->stock_receipt_id, collect()) as $stockLine) {
                        $grStockValue += $movements->get($stockLine->id, collect())
                            ->sum(static fn ($move) => (float) $move->total_cost);
                    }
                }
                if ((string) $gr->status === 'completed') {
                    $checkFinance('GR', $gr, $grFinance->get($gr->id, collect()));
                    $grPosted = $grFinance->get($gr->id, collect())->first();
                    if ($grPosted && $grPosted->status === 'posted'
                        && abs((float) $grPosted->posting_amount_idr - round($grStockValue, 2)) > 0.01) {
                        $add('error', 'GR_FIN_STOCK_VALUE', (string) $gr->id,
                            'Nilai jurnal Finance GR berbeda dari cost ledger stok yang diterima.');
                    }
                }
            }
        }

        foreach ($stockLines as $line) {
            $count = $movements->get($line->id, collect())->count();
            if ($count !== 1) $add('error', 'STOCK_MOVEMENT_CARDINALITY', (string) $line->id,
                "Stock receipt line harus exactly-once, ditemukan {$count} movement.");
            foreach ($movements->get($line->id, collect()) as $movement) {
                if ((float) $movement->total_cost < 0) {
                    $add('error', 'STOCK_COST_NEGATIVE', (string) $line->id, 'Ledger stock memiliki biaya negatif.');
                }
            }
        }
        if ($hasMore) $add('warning', 'SAMPLE_TRUNCATED', $outlet, 'Ada request di luar --limit; ulangi dengan rentang tanggal lebih sempit.');

        $elapsed = (int) round((microtime(true) - $started) * 1000);
        if ($elapsed > 5000) $add('warning', 'PERFORMANCE_SLOW', $outlet, "Audit read-only butuh {$elapsed} ms (>5000ms).");
        $result = [
            'version' => 'V20-I11', 'mode' => 'read-only', 'outlet_id' => $outlet,
            'request_date_from' => $from, 'request_limit' => $limit,
            'sampled_requests' => $requests->count(), 'sampled_purchase_orders' => $poRows->count(),
            'sampled_goods_receipts' => $grRows->count(), 'elapsed_ms' => $elapsed,
            'errors' => $errors, 'warnings' => $warnings, 'issues_sample' => $samples,
            'truncated_issues' => max(0, $errors + $warnings - count($samples)),
            'live_uat_required' => true,
        ];
        if ($this->option('json')) $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        else {
            $this->info("V20-I11 Outlet {$outlet}: {$requests->count()} request, {$poRows->count()} PO, {$grRows->count()} GR; {$errors} error, {$warnings} warning; {$elapsed} ms.");
            foreach ($samples as $issue) $this->line(strtoupper($issue['severity'])." [{$issue['code']}] {$issue['id']}: {$issue['detail']}");
            if ($result['truncated_issues'] > 0) $this->warn('Issue tambahan tidak ditampilkan: '.$result['truncated_issues']);
        }
        return $errors > 0 || ($this->option('strict') && $warnings > 0) ? self::FAILURE : self::SUCCESS;
    }
}
