<?php

namespace App\Services\OutletShopping;

use App\Services\Finance\FinanceGeneralPostingService;
use App\Support\Finance\FinanceScopeResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** One economic event -> one immutable source key -> one POSTED General Posting / GL journal. */
final class OutletShoppingFinancePostingService
{
    public function __construct(
        private readonly FinanceGeneralPostingService $posting,
        private readonly FinanceScopeResolver $scope,
    ) {}

    private function table(string $kind): string
    {
        return match (strtoupper($kind)) {
            'PO' => 'fnb_os_po_finance_outbox',
            'GR' => 'fnb_os_gr_finance_outbox',
            default => throw new InvalidArgumentException('Source hanya PO atau GR.'),
        };
    }

    private function aggregateColumn(string $kind): string
    {
        return strtoupper($kind) === 'PO' ? 'po_id' : 'gr_id';
    }

    public function options(string $outletId): array
    {
        $company = $this->scope->resolve(null, $outletId)['company_code'];
        return [
            'company_code' => $company,
            'mapping' => $this->mapping($company, $outletId, false),
            'accounts' => DB::table('finance_chart_of_accounts')
                ->where('is_active', true)->where('is_postable', true)
                ->whereIn('account_type', ['ASSET', 'LIABILITY'])
                ->orderBy('code')->get(['id', 'code', 'name', 'account_type'])->map(fn ($r) => (array) $r)->all(),
        ];
    }

    public function saveMapping(string $outletId, array $data, ?string $actorId): array
    {
        $company = $this->scope->resolve(null, $outletId)['company_code'];
        $transit = (string) $data['transit_account_id'];
        $ap = (string) $data['ap_account_id'];
        $inventory = (string) $data['inventory_account_id'];
        if (count(array_unique([$transit, $ap, $inventory])) !== 3) {
            throw new InvalidArgumentException('COA Transit, Hutang, dan Persediaan harus berbeda.');
        }
        foreach ([$transit => 'ASSET', $ap => 'LIABILITY', $inventory => 'ASSET'] as $accountId => $type) {
            $valid = DB::table('finance_chart_of_accounts')->where('id', $accountId)
                ->where('is_active', true)->where('is_postable', true)
                ->where('account_type', $type)->exists();
            if (! $valid) throw new InvalidArgumentException("Akun {$type} tidak aktif/postable atau jenis COA salah.");
        }
        $marking = (string) $data['marking'];
        if (! in_array($marking, ['MARKING', 'UNMARKING'], true)) {
            throw new InvalidArgumentException('Marking hanya MARKING atau UNMARKING.');
        }
        DB::transaction(function () use ($company, $outletId, $transit, $ap, $inventory, $marking, $actorId): void {
            $existing = DB::table('fnb_os_finance_account_mappings')
                ->where('company_code', $company)->where('outlet_id', $outletId)
                ->lockForUpdate()->first();
            $values = [
                'transit_account_id' => $transit, 'ap_account_id' => $ap,
                'inventory_account_id' => $inventory, 'marking' => $marking,
                'is_active' => true, 'updated_by_user_id' => $actorId, 'updated_at' => now(),
            ];
            if ($existing) {
                DB::table('fnb_os_finance_account_mappings')->where('id', $existing->id)->update($values);
            } else {
                DB::table('fnb_os_finance_account_mappings')->insert($values + [
                    'id' => (string) Str::ulid(), 'company_code' => $company,
                    'outlet_id' => $outletId, 'created_at' => now(),
                ]);
            }
            // Recover mapping-blocked messages. Never requeue completed/reversed economic events.
            foreach (['PO', 'GR'] as $kind) {
                DB::table($this->table($kind))->where('outlet_id', $outletId)
                    ->where('status', 'needs_mapping')->update([
                        'status' => 'pending', 'last_error' => null,
                        'attempts' => 0, 'updated_at' => now(),
                    ]);
            }
        }, 3);
        return $this->options($outletId);
    }

    public function listing(string $outletId, array $filters): array
    {
        $this->scope->resolve(null, $outletId); // Scope errors fail closed.
        $items = [];
        foreach (['PO', 'GR'] as $kind) {
            if (! empty($filters['kind']) && $filters['kind'] !== $kind) continue;
            $column = $this->aggregateColumn($kind);
            $q = DB::table($this->table($kind).' as x')
                ->leftJoin('finance_journal_entries as j', 'j.id', '=', 'x.finance_journal_id')
                ->where('x.outlet_id', $outletId);
            if (! empty($filters['status'])) $q->where('x.status', $filters['status']);
            if (! empty($filters['date_from'])) $q->whereDate('x.created_at', '>=', $filters['date_from']);
            if (! empty($filters['date_to'])) $q->whereDate('x.created_at', '<=', $filters['date_to']);
            $rows = $q->orderByDesc('x.created_at')->limit(150)
                ->get(['x.id', 'x.'.$column, 'x.event_code', 'x.status', 'x.attempts',
                    'x.finance_journal_id', 'x.finance_general_posting_id', 'x.posting_amount_idr',
                    'x.last_error', 'x.created_at', 'x.posted_at', 'x.reversed_at',
                    'j.status as journal_status']);
            foreach ($rows as $r) {
                $items[] = [
                    'kind' => $kind, 'id' => (string) $r->id,
                    'document_id' => (string) $r->{$column},
                    'event_code' => (string) $r->event_code, 'status' => (string) $r->status,
                    'attempts' => (int) $r->attempts,
                    'finance_journal_id' => $r->finance_journal_id,
                    'journal_status' => $r->journal_status,
                    'general_posting_id' => $r->finance_general_posting_id,
                    'amount_idr' => $r->posting_amount_idr,
                    'last_error' => $r->last_error,
                    'created_at' => $r->created_at, 'posted_at' => $r->posted_at,
                    'reversed_at' => $r->reversed_at,
                ];
            }
        }
        usort($items, static fn (array $a, array $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
        return ['items' => array_slice($items, 0, 150), 'limit' => 150,
            'note' => 'PO: Dr transit Cr AP; GR: Dr persediaan Cr transit, hanya nilai stok benar-benar diterima.'];
    }

    public function processPending(int $limit = 40): array
    {
        // F12-D disables the historical Outlet Shopping auto-post lane.
        return ['status'=>'SAFE_STOP_F12D_LEGACY_POST_LOCKED','processed'=>0,
            'posted'=>0,'skipped'=>0,'errors'=>0,'database_writes'=>0];
    }

    /** HTTP retry and direct service invocation must be equally fail-closed. */
    public function processOne(string $kind, string $id, string $outletId, ?string $actorId): array
    {
        // Controller maps InvalidArgumentException to HTTP 422. Do not present
        // this request as a successful retry of a financial journal.
        throw new InvalidArgumentException('F12-D SAFE STOP: Outlet Shopping legacy auto-post dinonaktifkan. Gunakan jalur GP native V11 DRAFT.');
    }


    public function reverse(string $kind, string $id, string $outletId, string $reason, ?string $actorId): array
    {
        $kind = strtoupper($kind);
        $table = $this->table($kind);
        $reason = trim($reason);
        if (mb_strlen($reason) < 10) throw new InvalidArgumentException('Alasan reversal minimal 10 karakter.');
        return DB::transaction(function () use ($kind, $id, $outletId, $reason, $actorId, $table): array {
            $row = DB::table($table)->where('id', $id)->where('outlet_id', $outletId)
                ->lockForUpdate()->first();
            if (! $row) throw new InvalidArgumentException('Event tidak ditemukan.');
            if ($row->status === 'reversed') return ['status' => 'reversed', 'idempotent' => true];
            if ($row->status !== 'posted' || ! $row->finance_general_posting_id || ! $row->finance_journal_id) {
                throw new InvalidArgumentException('Reversal hanya untuk jurnal POSTED yang benar-benar ada.');
            }
            $company = $this->scope->resolve(null, $outletId)['company_code'];
            if (! $this->validJournal((string) $row->finance_journal_id, $outletId, $company)) {
                throw new InvalidArgumentException('Jurnal tidak POSTED pada PT/outlet yang benar.');
            }
            if ($kind === 'PO') {
                $gr = DB::table('fnb_os_goods_receipts')->where('po_id', $row->po_id)
                    ->where('outlet_id', $outletId)->first(['id']);
                if ($gr && DB::table('fnb_os_gr_finance_outbox')->where('gr_id', $gr->id)
                    ->where('status', 'posted')->exists()) {
                    throw new InvalidArgumentException('Reverse jurnal GR terlebih dahulu sebelum membalik PO.');
                }
            }
            $generalId = (string) $row->finance_general_posting_id;
            $posting = DB::table('finance_general_postings')->where('id', $generalId)
                ->where('source_key', 'FNB-OS-'.$kind.':'.(string) $row->{$this->aggregateColumn($kind)})
                ->where('company_code', $company)->where('outlet_id', $outletId)->first();
            if (! $posting || $posting->status !== 'POSTED') {
                throw new InvalidArgumentException('General Posting tidak sinkron; reversal ditahan.');
            }
            $this->posting->reopen($generalId, '[FNB-OS '.$kind.'] '.$reason, $actorId);
            DB::table($table)->where('id', $id)->update([
                'status' => 'reversed', 'reversed_at' => now(), 'last_error' => null,
                'updated_at' => now(),
            ]);
            $this->audit($kind, $row, 'reversed', $actorId, $reason);
            return ['status' => 'reversed', 'finance_journal_id' => (string) $row->finance_journal_id];
        }, 3);
    }

    private function mapping(string $company, string $outletId, bool $required): ?object
    {
        $row = DB::table('fnb_os_finance_account_mappings')
            ->where('company_code', $company)->where('outlet_id', $outletId)
            ->where('is_active', true)->first();
        if (! $row && $required) throw new InvalidArgumentException(
            'Mapping COA Outlet Shopping untuk PT '.$company.' / outlet ini belum diatur.'
        );
        return $row;
    }

    private function validJournal(string $id, string $outletId, string $company): bool
    {
        return DB::table('finance_journal_entries')->where('id', $id)
            ->where('status', 'POSTED')->where('company_code', $company)
            ->where('outlet_id', $outletId)->exists();
    }

    /** Value is from actual stock ledger, never recomputed from current SKU/UoM/PO price. */
    private function receivedStockAmount(string $grId, string $outletId, array $snapshot): array
    {
        $batches = DB::table('fnb_os_gr_batches')->where('gr_id', $grId)
            ->where('outlet_id', $outletId)->orderBy('batch_no')->get();
        if ($batches->isEmpty() || $batches->last()->mode !== 'final') {
            throw new InvalidArgumentException('Batch final GR tidak ditemukan.');
        }
        $ids = $batches->pluck('stock_receipt_id')->filter()->values()->all();
        $snapshotIds = array_values((array) ($snapshot['stock_receipts'] ?? []));
        if ($ids !== $snapshotIds) throw new InvalidArgumentException('Snapshot receipt GR berbeda dari batch stock.');
        $amount = 0.0;
        foreach ($ids as $receiptId) {
            $receipt = DB::table('stk_goods_receipts')->where('id', $receiptId)
                ->where('outlet_id', $outletId)->where('receipt_type', 'outlet_shopping')
                ->where('status', 'released')->first();
            if (! $receipt || (string) $receipt->supplier_document_number !== 'FNB-OS:'.(string) $batches->firstWhere('stock_receipt_id', $receiptId)->id) {
                throw new InvalidArgumentException('Stock receipt GR tidak sah atau belum released.');
            }
            $items = DB::table('stk_goods_receipt_items')->where('goods_receipt_id', $receiptId)->get(['id']);
            if ($items->isEmpty()) throw new InvalidArgumentException('Stock receipt tanpa item.');
            foreach ($items as $item) {
                $movement = DB::table('stk_inventory_movements')
                    ->where('reference_type', 'stk_goods_receipt')->where('reference_id', $receiptId)
                    ->where('reference_line_id', $item->id)->where('movement_type', 'goods_receipt')->get(['total_cost']);
                if ($movement->count() !== 1) throw new InvalidArgumentException('Stock ledger receipt tidak exactly-once.');
                $cost = (float) $movement->first()->total_cost;
                if ($cost < 0) throw new InvalidArgumentException('Stock ledger mempunyai biaya negatif.');
                $amount += $cost;
            }
        }
        $date = (string) $batches->last()->receipt_date;
        return [round($amount, 2), $date];
    }

    private function audit(string $kind, object $row, string $new, ?string $actorId, string $reason): void
    {
        DB::table('fnb_os_finance_audit_logs')->insert([
            'id' => (string) Str::ulid(), 'source_kind' => $kind,
            'source_id' => (string) $row->{$this->aggregateColumn($kind)},
            'outlet_id' => (string) $row->outlet_id, 'event_code' => (string) $row->event_code,
            'previous_status' => (string) $row->status, 'new_status' => $new,
            'actor_user_id' => $actorId, 'reason' => $reason,
            'metadata' => json_encode(['outbox_id' => $row->id], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
