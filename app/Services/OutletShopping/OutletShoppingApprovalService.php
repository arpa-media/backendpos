<?php

namespace App\Services\OutletShopping;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** V20-I04: one atomic, immutable FnB decision per submitted outlet request. */
class OutletShoppingApprovalService
{
    private const COMPLETED = ['approved', 'partially_approved', 'rejected'];

    public function paginate(string $outletId, array $filters): array
    {
        $query = DB::table('fnb_os_requests as r')
            ->leftJoin('fnb_os_request_decisions as d', 'd.request_id', '=', 'r.id')
            ->where('r.outlet_id', $outletId)
            ->whereIn('r.status', ['submitted', ...self::COMPLETED]);
        if (! empty($filters['status'])) $query->where('r.status', $filters['status']);
        if (! empty($filters['date_from'])) $query->whereDate('r.request_date', '>=', $filters['date_from']);
        if (! empty($filters['date_to'])) $query->whereDate('r.request_date', '<=', $filters['date_to']);
        if (! empty($filters['q'])) {
            $q = addcslashes(trim((string) $filters['q']), '%_\\');
            $query->where('r.request_number', 'like', "%{$q}%");
        }
        $page = $query->select([
            'r.id', 'r.request_number', 'r.outlet_id', 'r.request_date', 'r.needed_date',
            'r.status', 'r.lock_version', 'r.submitted_at', 'r.updated_at',
            'd.decided_at', 'd.decided_by_user_id',
        ])->orderByDesc('r.submitted_at')->orderByDesc('r.id')
            ->paginate(min(max((int) ($filters['per_page'] ?? 20), 5), 100));
        return [
            'items' => array_map(static fn ($row) => (array) $row, $page->items()),
            'pagination' => [
                'total' => $page->total(), 'per_page' => $page->perPage(),
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'from' => $page->firstItem(), 'to' => $page->lastItem(),
            ],
        ];
    }

    public function supplierOptions(string $outletId): array
    {
        return DB::table('fnb_os_suppliers')
            ->where('is_active', true)->orderBy('name')->limit(500)
            ->get(['id', 'name', 'pic_name', 'whatsapp_digits', 'email'])
            ->map(static fn ($row) => (array) $row)->all();
    }

    public function show(string $id, string $outletId): array
    {
        $request = $this->findRequest($id, $outletId);
        $decision = DB::table('fnb_os_request_decisions')->where('request_id', $id)->first();
        $decidedItems = $decision
            ? DB::table('fnb_os_request_decision_items')->where('decision_id', $decision->id)
                ->get()->keyBy('request_item_id')
            : collect();
        $items = DB::table('fnb_os_request_items')->where('request_id', $id)
            ->orderBy('line_no')->get()->map(static function ($line) use ($decidedItems): array {
                $decided = $decidedItems->get($line->id);
                return [
                    'id' => (string) $line->id,
                    'line_no' => (int) $line->line_no,
                    'sku_id' => (string) $line->sku_id,
                    'sku_code' => (string) $line->sku_code_snapshot,
                    'sku_name' => (string) $line->sku_name_snapshot,
                    'uom_id' => (string) $line->uom_id,
                    'uom_code' => (string) $line->uom_code_snapshot,
                    'qty_requested' => (float) $line->qty_uom,
                    'qty_requested_base' => (float) $line->qty_base,
                    'conversion_factor' => (float) $line->conversion_factor_snapshot,
                    'base_uom_code' => (string) $line->base_uom_code_snapshot,
                    'request_notes' => $line->notes,
                    'qty_approved' => $decided ? (float) $decided->approved_qty_uom : null,
                    'qty_approved_base' => $decided ? (float) $decided->approved_qty_base : null,
                    'supplier_id' => $decided?->supplier_id,
                    'supplier_name' => $decided?->supplier_name_snapshot,
                    'supplier_phone' => $decided?->supplier_phone_snapshot,
                    'supplier_pic' => $decided?->supplier_pic_snapshot,
                    'supplier_address' => $decided?->supplier_address_snapshot,
                    'supplier_email' => $decided?->supplier_email_snapshot,
                    'decision_code' => $decided?->decision_code,
                    'decision_notes' => $decided?->notes,
                ];
            })->all();
        $timeline = DB::table('fnb_os_request_events')->where('request_id', $id)
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'event_code', 'actor_user_id', 'created_at'])
            ->map(static fn ($event) => (array) $event)->all();

        return [
            'id' => (string) $request->id,
            'request_number' => (string) $request->request_number,
            'outlet_id' => (string) $request->outlet_id,
            'request_date' => (string) $request->request_date,
            'needed_date' => (string) $request->needed_date,
            'status' => (string) $request->status,
            'lock_version' => (int) $request->lock_version,
            'notes' => $request->notes,
            'submitted_at' => $request->submitted_at,
            'decision' => $decision ? [
                'id' => (string) $decision->id,
                'decision_code' => (string) $decision->decision_code,
                'notes' => $decision->notes,
                'decided_at' => $decision->decided_at,
                'decided_by_user_id' => $decision->decided_by_user_id,
            ] : null,
            'items' => $items,
            'timeline' => $timeline,
            'next_stage' => in_array($request->status, ['approved', 'partially_approved'], true)
                ? 'I05_APPROVED_REQUEST_DOCUMENT_DRAFT_PO' : null,
            'purchase_order_created' => DB::table('fnb_os_purchase_orders')
                ->where('request_id', $id)->where('outlet_id', $outletId)->exists(),
            'actual_stock_mutated' => false,
        ];
    }

    public function approve(string $id, string $outletId, array $payload, ?User $actor): array
    {
        $hash = $this->intentHash('approve', $payload);
        DB::transaction(function () use ($id, $outletId, $payload, $actor, $hash): void {
            $request = $this->lockRequest($id, $outletId);
            if ($request->status !== 'submitted') {
                $this->assertRetry($id, $request, $payload['decision_key'], $hash);
                return;
            }
            $this->checkVersion($request, (int) $payload['request_lock_version']);
            $requestItems = DB::table('fnb_os_request_items')->where('request_id', $id)
                ->orderBy('line_no')->get();
            $input = collect($payload['items'])->keyBy('request_item_id');
            if ($input->count() !== $requestItems->count() || $input->count() !== count($payload['items'])) {
                throw ValidationException::withMessages(['items' => ['Semua baris harus diputuskan tepat sekali.']]);
            }
            $expected = $requestItems->pluck('id')->map(static fn ($value) => (string) $value)->sort()->values()->all();
            $actual = $input->keys()->map(static fn ($value) => (string) $value)->sort()->values()->all();
            if ($expected !== $actual || $expected === []) {
                throw ValidationException::withMessages(['items' => ['Item approval tidak sesuai dengan request outlet ini.']]);
            }

            // Lock suppliers in stable order to prevent active/deactivate races.
            $supplierIds = $input->values()->filter(static fn ($line) => (float) $line['approved_qty'] > 0)
                ->pluck('supplier_id')->filter()->unique()->sort()->values()->all();
            $suppliers = $supplierIds === [] ? collect() : DB::table('fnb_os_suppliers')
                ->where('is_active', true)
                ->whereIn('id', $supplierIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $normalized = [];
            $fullLines = 0;
            $approvedLines = 0;
            $headerNotes = $this->notes($payload['notes'] ?? null);
            foreach ($requestItems as $line) {
                $choice = $input->get($line->id);
                $approved = round((float) $choice['approved_qty'], 4);
                $requested = round((float) $line->qty_uom, 4);
                if ($approved < 0 || $approved > $requested || round($approved * (float) $line->conversion_factor_snapshot, 4) < 0) {
                    throw ValidationException::withMessages(['items' => ["Qty approval SKU {$line->sku_code_snapshot} harus 0–{$requested}."]]);
                }
                $notes = $this->notes($choice['notes'] ?? null);
                if ($approved < $requested && $notes === null && $headerNotes === null) {
                    throw ValidationException::withMessages(['notes' => ["Berikan alasan partial/reject untuk {$line->sku_name_snapshot}."]]);
                }

                $supplier = null;
                $phone = null;
                if ($approved > 0) {
                    $supplierId = trim((string) ($choice['supplier_id'] ?? ''));
                    $supplier = $suppliers->get($supplierId);
                    if (! $supplier) {
                        throw ValidationException::withMessages(['items' => ["Supplier aktif dari master global wajib dipilih untuk {$line->sku_name_snapshot}."]]);
                    }
                    $phone = $this->nullableTrim($choice['supplier_phone'] ?? null)
                        ? $this->normalizePhone((string) $choice['supplier_phone'])
                        : (string) $supplier->whatsapp_digits;
                    $approvedLines++;
                    if ($approved === $requested) $fullLines++;
                }
                $code = $approved === 0.0 ? 'rejected' : ($approved === $requested ? 'approved' : 'partially_approved');
                $normalized[] = [
                    'request_item_id' => (string) $line->id,
                    'sku_id' => (string) $line->sku_id,
                    'uom_id_snapshot' => (string) $line->uom_id,
                    'requested_qty_uom_snapshot' => $requested,
                    'approved_qty_uom' => $approved,
                    'conversion_factor_snapshot' => (float) $line->conversion_factor_snapshot,
                    'approved_qty_base' => round($approved * (float) $line->conversion_factor_snapshot, 4),
                    'decision_code' => $code,
                    'supplier_id' => $supplier?->id,
                    'supplier_name_snapshot' => $supplier?->name,
                    'supplier_address_snapshot' => $supplier?->address_or_notes,
                    'supplier_pic_snapshot' => $supplier?->pic_name,
                    'supplier_phone_snapshot' => $phone,
                    'supplier_email_snapshot' => $supplier?->email,
                    'notes' => $notes,
                ];
            }
            if ($approvedLines === 0) {
                throw ValidationException::withMessages(['items' => ['Gunakan aksi Reject All jika semua baris bernilai nol.']]);
            }
            $status = $fullLines === count($normalized) ? 'approved' : 'partially_approved';
            $this->commitDecision($request, $outletId, $status, $payload['decision_key'], $hash,
                $headerNotes, $normalized, $actor);
        }, 3);
        return $this->show($id, $outletId);
    }

    public function reject(string $id, string $outletId, array $payload, ?User $actor): array
    {
        $hash = $this->intentHash('reject', $payload);
        DB::transaction(function () use ($id, $outletId, $payload, $actor, $hash): void {
            $request = $this->lockRequest($id, $outletId);
            if ($request->status !== 'submitted') {
                $this->assertRetry($id, $request, $payload['decision_key'], $hash);
                return;
            }
            $this->checkVersion($request, (int) $payload['request_lock_version']);
            $rows = DB::table('fnb_os_request_items')->where('request_id', $id)
                ->orderBy('line_no')->get();
            if ($rows->isEmpty()) {
                throw ValidationException::withMessages(['items' => ['Tidak ada item yang bisa diputuskan.']]);
            }
            $items = $rows->map(fn ($line) => [
                'request_item_id' => (string) $line->id,
                'sku_id' => (string) $line->sku_id,
                'uom_id_snapshot' => (string) $line->uom_id,
                'requested_qty_uom_snapshot' => (float) $line->qty_uom,
                'approved_qty_uom' => 0,
                'conversion_factor_snapshot' => (float) $line->conversion_factor_snapshot,
                'approved_qty_base' => 0,
                'decision_code' => 'rejected',
                'supplier_id' => null,
                'supplier_name_snapshot' => null,
                'supplier_address_snapshot' => null,
                'supplier_pic_snapshot' => null,
                'supplier_phone_snapshot' => null,
                'supplier_email_snapshot' => null,
                'notes' => $this->notes($payload['notes']),
            ])->all();
            $this->commitDecision($request, $outletId, 'rejected', $payload['decision_key'], $hash,
                $this->notes($payload['notes']), $items, $actor);
        }, 3);
        return $this->show($id, $outletId);
    }

    private function commitDecision(object $request, string $outletId, string $status, string $key,
        string $hash, ?string $notes, array $lines, ?User $actor): void
    {
        $decisionId = (string) Str::ulid();
        $now = now();
        DB::table('fnb_os_request_decisions')->insert([
            'id' => $decisionId, 'request_id' => $request->id, 'outlet_id' => $outletId,
            'decision_code' => $status, 'decision_key' => $key,
            'intent_hash' => $hash, 'notes' => $notes,
            'decided_by_user_id' => $actor?->id,
            'decided_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('fnb_os_request_decision_items')->insert(array_map(static fn (array $line) => [
            ...$line,
            'id' => (string) Str::ulid(), 'decision_id' => $decisionId,
            'created_at' => $now, 'updated_at' => $now,
        ], $lines));
        DB::table('fnb_os_requests')->where('id', $request->id)->update([
            'status' => $status,
            'lock_version' => (int) $request->lock_version + 1,
            'updated_by_user_id' => $actor?->id,
            'updated_at' => $now,
        ]);
        DB::table('fnb_os_request_events')->insert([
            'id' => (string) Str::ulid(), 'request_id' => $request->id,
            'actor_user_id' => $actor?->id,
            'event_code' => 'fnb_'.$status,
            'metadata' => json_encode(['decision_id' => $decisionId, 'lines' => count($lines)], JSON_THROW_ON_ERROR),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        if (in_array($status, ['approved', 'partially_approved'], true)) {
            // Same DB transaction as I04 decision: no approved state without its draft POs.
            app(OutletShoppingDocumentService::class)->generateInsideDecision(
                (string) $request->id, $outletId, $decisionId, $actor
            );
            // ERP-FZ05:SYSTEM-PO-AFTER-SPV — same atomic decision, separate system actor.
            app(\App\Services\Finance\Fz05PurchasingPoService::class)->approveShoppingInsideDecision(
                (string) $request->id, $outletId, $decisionId
            );
        }
    }

    private function assertRetry(string $requestId, object $request, string $key, string $hash): void
    {
        $decision = DB::table('fnb_os_request_decisions')->where('request_id', $requestId)->first();
        if ($decision && in_array((string) $request->status, self::COMPLETED, true)
            && hash_equals((string) $decision->decision_key, (string) $key)
            && hash_equals((string) $decision->intent_hash, $hash)) {
            return;
        }
        throw ValidationException::withMessages(['status' => ['Request sudah diputuskan atau tidak lagi dalam status Submitted. Muat ulang data.']]);
    }

    private function intentHash(string $action, array $payload): string
    {
        $items = [];
        if ($action === 'approve') {
            $items = collect($payload['items'])->map(fn (array $line) => [
                'id' => (string) $line['request_item_id'],
                'qty' => number_format((float) $line['approved_qty'], 4, '.', ''),
                'supplier' => trim((string) ($line['supplier_id'] ?? '')),
                'phone' => $this->nullableTrim($line['supplier_phone'] ?? null),
                'notes' => $this->notes($line['notes'] ?? null),
            ])->sortBy('id')->values()->all();
        }
        return hash('sha256', json_encode([
            'action' => $action,
            'notes' => $this->notes($payload['notes'] ?? null),
            'items' => $items,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function normalizePhone(string $raw): string
    {
        $raw = trim($raw);
        if (! preg_match('/^\+?[0-9\s().-]+$/u', $raw)) {
            throw ValidationException::withMessages(['supplier_phone' => ['Nomor supplier tidak valid.']]);
        }
        $digits = preg_replace('/\D+/', '', $raw);
        if (str_starts_with($raw, '+')) {
            if (str_starts_with($digits, '0')) {
                throw ValidationException::withMessages(['supplier_phone' => ['Kode negara tidak valid.']]);
            }
        } elseif (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '62'.$digits;
        }
        if (! preg_match('/^[1-9][0-9]{7,14}$/', $digits)) {
            throw ValidationException::withMessages(['supplier_phone' => ['Nomor harus 8–15 digit internasional.']]);
        }
        return $digits;
    }

    private function checkVersion(object $request, int $version): void
    {
        if ((int) $request->lock_version !== $version) {
            throw ValidationException::withMessages(['request_lock_version' => ['Versi request telah berubah. Muat ulang sebelum memutuskan.']]);
        }
    }

    private function lockRequest(string $id, string $outletId): object
    {
        $row = DB::table('fnb_os_requests')->where('id', $id)
            ->where('outlet_id', $outletId)->lockForUpdate()->first();
        abort_unless($row, 404, 'Outlet Request tidak ditemukan di outlet ini.');
        return $row;
    }

    private function findRequest(string $id, string $outletId): object
    {
        $row = DB::table('fnb_os_requests')->where('id', $id)
            ->where('outlet_id', $outletId)->first();
        abort_unless($row, 404, 'Outlet Request tidak ditemukan di outlet ini.');
        return $row;
    }

    private function nullableTrim(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value === '' ? null : $value;
    }

    private function notes(mixed $value): ?string
    {
        return $this->nullableTrim($value);
    }
}
