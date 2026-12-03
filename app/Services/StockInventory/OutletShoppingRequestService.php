<?php

namespace App\Services\StockInventory;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** V20-I02: isolated draft -> submitted FnB request, without Purchasing/stock writes. */
class OutletShoppingRequestService
{
    public function __construct(private readonly NonWarehouseStockRequestService $catalogService)
    {
    }

    public function catalogs(string $outletId): array
    {
        $catalog = $this->catalogService->catalogs($outletId);

        return [
            'skus' => $catalog['skus'] ?? [],
            'flow' => 'OUTLET_SHOPPING_FNB',
            'next_stage' => 'FNB_OUTLET_REQUEST',
            'actual_stock_mutated' => false,
        ];
    }

    public function paginate(string $outletId, array $filters): array
    {
        $query = DB::table('fnb_os_requests as r')->where('r.outlet_id', $outletId);
        if (! empty($filters['status'])) {
            $query->where('r.status', $filters['status']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('r.request_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('r.request_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['q'])) {
            $query->where('r.request_number', 'like', '%'.addcslashes(trim($filters['q']), '%_\\').'%');
        }
        $paginator = $query
            ->select(['r.id', 'r.request_number', 'r.outlet_id', 'r.request_date', 'r.needed_date',
                'r.status', 'r.lock_version', 'r.submitted_at', 'r.updated_at'])
            ->orderByDesc('r.created_at')->orderByDesc('r.id')
            ->paginate(min(max((int) ($filters['per_page'] ?? 20), 5), 100));

        return [
            'items' => collect($paginator->items())->map(fn ($row) => (array) $row)->all(),
            'pagination' => [
                'total' => $paginator->total(), 'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(), 'to' => $paginator->lastItem(),
            ],
        ];
    }

    public function show(string $id, string $outletId): array
    {
        $request = DB::table('fnb_os_requests')->where('id', $id)
            ->where('outlet_id', $outletId)->first();
        abort_unless($request, 404, 'Outlet Shopping Request tidak ditemukan pada scope outlet ini.');

        $items = DB::table('fnb_os_request_items')->where('request_id', $id)
            ->orderBy('line_no')->get()->map(fn ($item) => [
                'id' => (string) $item->id,
                'sku_id' => (string) $item->sku_id,
                'sku_code' => (string) $item->sku_code_snapshot,
                'sku_name' => (string) $item->sku_name_snapshot,
                'uom_id' => (string) $item->uom_id,
                'uom_code' => (string) $item->uom_code_snapshot,
                'qty_uom' => (float) $item->qty_uom,
                'conversion_factor' => (float) $item->conversion_factor_snapshot,
                'qty_base' => (float) $item->qty_base,
                'base_uom_code' => (string) $item->base_uom_code_snapshot,
                'notes' => $item->notes,
            ])->all();
        $timeline = DB::table('fnb_os_request_events')->where('request_id', $id)
            ->orderBy('created_at')->orderBy('id')->get()->map(fn ($event) => [
                'id' => (string) $event->id,
                'event_code' => (string) $event->event_code,
                'created_at' => (string) $event->created_at,
                'actor_user_id' => $event->actor_user_id,
            ])->all();

        return [
            'id' => (string) $request->id,
            'request_number' => (string) $request->request_number,
            'outlet_id' => (string) $request->outlet_id,
            'client_request_key' => (string) $request->client_request_key,
            'request_date' => (string) $request->request_date,
            'needed_date' => (string) $request->needed_date,
            'status' => (string) $request->status,
            'lock_version' => (int) $request->lock_version,
            'notes' => $request->notes,
            'submitted_at' => $request->submitted_at,
            'created_at' => $request->created_at,
            'updated_at' => $request->updated_at,
            'next_stage' => $request->status === 'submitted' ? 'FNB_OUTLET_REQUEST' : null,
            'actual_stock_mutated' => false,
            'items' => $items,
            'timeline' => $timeline,
        ];
    }

    public function createDraft(string $outletId, array $payload, ?User $actor): array
    {
        // Retried creates must work even when SKU master data changes after
        // the first successful insert. Hash only the user's submitted intent.
        $hash = $this->payloadHash($payload);
        $key = trim((string) $payload['client_request_key']);
        $existing = DB::table('fnb_os_requests')->where('outlet_id', $outletId)
            ->where('client_request_key', $key)->first();
        if ($existing) {
            $this->assertSameRetry($existing, $hash);
            return $this->show((string) $existing->id, $outletId);
        }
        $items = $this->validatedItems($outletId, $payload['items']);

        $id = DB::transaction(function () use ($outletId, $payload, $actor, $items, $hash, $key): string {
            $existing = DB::table('fnb_os_requests')->where('outlet_id', $outletId)
                ->where('client_request_key', $key)->first();
            if ($existing) {
                $this->assertSameRetry($existing, $hash);
                return (string) $existing->id;
            }

            $id = (string) Str::ulid();
            $now = now();
            $inserted = DB::table('fnb_os_requests')->insertOrIgnore([
                'id' => $id,
                // Temporary unique value is never committed: the final human
                // number is allocated only after this idempotent insert wins.
                'request_number' => 'OSR-PENDING-'.$id,
                'outlet_id' => $outletId,
                'client_request_key' => $key,
                'request_date' => $payload['request_date'],
                'needed_date' => $payload['needed_date'],
                'notes' => $this->notes($payload['notes'] ?? null),
                'status' => 'draft', 'lock_version' => 1,
                'payload_hash' => $hash,
                'created_by_user_id' => $actor?->id,
                'updated_by_user_id' => $actor?->id,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            if (! $inserted) {
                $existing = DB::table('fnb_os_requests')->where('outlet_id', $outletId)
                    ->where('client_request_key', $key)->first();
                if (! $existing) {
                    throw ValidationException::withMessages(['client_request_key' => ['Nomor draft bertabrakan; ulangi permintaan.']]);
                }
                $this->assertSameRetry($existing, $hash);
                return (string) $existing->id;
            }
            DB::table('fnb_os_requests')->where('id', $id)->update([
                'request_number' => $this->nextRequestNumber($outletId),
            ]);
            $this->replaceItems($id, $items);
            $this->event($id, 'draft_created', $actor);
            return $id;
        }, 3);

        return $this->show($id, $outletId);
    }

    /**
     * Allocate OSR-YYYYMMDD-OUTLETCODE-0001 atomically per outlet/business day.
     * Historical OSR-YYMMDD-ULID request numbers are deliberately untouched.
     */
    private function nextRequestNumber(string $outletId): string
    {
        $outletCode = Str::upper(trim((string) DB::table('outlets')
            ->where('id', $outletId)->value('code')));
        if (! preg_match('/\A[A-Z0-9_-]{1,30}\z/D', $outletCode)) {
            throw ValidationException::withMessages([
                'outlet_id' => ['Kode outlet harus tersedia, maksimal 30 karakter, hanya huruf/angka/-/_ untuk membuat nomor OSR.'],
            ]);
        }

        $businessDay = now('Asia/Makassar')->format('Y-m-d');
        $query = DB::table('fnb_os_req_sequences')
            ->where('outlet_id', $outletId)->where('business_date', $businessDay);
        DB::table('fnb_os_req_sequences')->insertOrIgnore([
            'outlet_id' => $outletId,
            'business_date' => $businessDay,
            'last_number' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $row = $query->lockForUpdate()->first(['last_number']);
        if (! $row) {
            throw ValidationException::withMessages(['request_number' => ['Counter nomor OSR tidak tersedia.']]);
        }
        $next = (int) $row->last_number + 1;
        if ($next > 9999) {
            throw ValidationException::withMessages(['request_number' => ['Maksimal 9.999 request per outlet per hari telah tercapai.']]);
        }
        $query->update(['last_number' => $next, 'updated_at' => now()]);

        return 'OSR-'.str_replace('-', '', $businessDay).'-'.$outletCode.'-'
            .str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    public function updateDraft(string $id, string $outletId, array $payload, ?User $actor): array
    {
        $items = $this->validatedItems($outletId, $payload['items']);
        DB::transaction(function () use ($id, $outletId, $payload, $actor, $items): void {
            $row = $this->lockRequest($id, $outletId);
            $this->assertEditable($row, (int) $payload['lock_version']);
            DB::table('fnb_os_requests')->where('id', $id)->update([
                'request_date' => $payload['request_date'],
                'needed_date' => $payload['needed_date'],
                'notes' => $this->notes($payload['notes'] ?? null),
                // Preserve the original Create payload hash forever: a delayed
                // Create retry must remain idempotent after editing the draft.
                'lock_version' => (int) $row->lock_version + 1,
                'updated_by_user_id' => $actor?->id,
                'updated_at' => now(),
            ]);
            DB::table('fnb_os_request_items')->where('request_id', $id)->delete();
            $this->replaceItems($id, $items);
            $this->event($id, 'draft_updated', $actor);
        }, 3);
        return $this->show($id, $outletId);
    }

    public function submit(string $id, string $outletId, int $lockVersion, ?User $actor): array
    {
        DB::transaction(function () use ($id, $outletId, $lockVersion, $actor): void {
            $row = $this->lockRequest($id, $outletId);
            if ($row->status === 'submitted') {
                return; // Idempotent retry: exactly one FnB inbox item and event.
            }
            $this->assertEditable($row, $lockVersion);
            $hasItems = DB::table('fnb_os_request_items')->where('request_id', $id)->exists();
            if (! $hasItems) {
                throw ValidationException::withMessages(['items' => ['Draft harus berisi SKU.']]);
            }
            // ERP V5 I08: auto generated OS recommendation must remain OS at submit time.
            if (str_starts_with((string) $row->client_request_key, 'v5i08-') &&
                DB::table('fnb_os_request_items as i')->join('stk_skus as s', 's.id', '=', 'i.sku_id')
                    ->where('i.request_id', $id)->where('s.method', '!=', 'OS')->exists()) {
                throw ValidationException::withMessages(['items' => ['Method SKU berubah menjadi WH. Koreksi draft rekomendasi OS terlebih dahulu.']]);
            }
            DB::table('fnb_os_requests')->where('id', $id)->update([
                'status' => 'submitted', 'submitted_at' => now(),
                'submitted_by_user_id' => $actor?->id,
                'updated_by_user_id' => $actor?->id,
                'lock_version' => (int) $row->lock_version + 1,
                'updated_at' => now(),
            ]);
            DB::table('fnb_os_request_items')->where('request_id', $id)
                ->update(['status' => 'submitted', 'updated_at' => now()]);
            $this->event($id, 'submitted_to_fnb', $actor);
        }, 3);
        return $this->show($id, $outletId);
    }

    public function deleteDraft(string $id, string $outletId, ?User $actor): void
    {
        DB::transaction(function () use ($id, $outletId): void {
            $row = $this->lockRequest($id, $outletId);
            if ($row->status !== 'draft') {
                throw ValidationException::withMessages(['status' => ['Hanya draft yang boleh dihapus.']]);
            }
            // Deletes related draft lines/events only. Submitted history is immutable.
            DB::table('fnb_os_requests')->where('id', $id)->delete();
        }, 3);
    }

    /** @return array<int, array<string, mixed>> */
    private function validatedItems(string $outletId, array $lines): array
    {
        // Reuse the *read-only* existing SKU/UOM catalogue and conversion rules.
        // Never call the legacy Non-Warehouse submit/Fund Request bridge.
        $catalog = $this->catalogService->catalogs($outletId);
        $skuMap = collect($catalog['skus'] ?? [])->keyBy('id');
        $items = [];
        foreach ($lines as $i => $line) {
            $sku = $skuMap->get((string) $line['sku_id']);
            if (! $sku) {
                throw ValidationException::withMessages(["items.$i.sku_id" => ['SKU tidak aktif.']]);
            }
            $uom = collect($sku['uoms'] ?? [])->firstWhere('id', (string) $line['uom_id']);
            $factor = (float) ($uom['conversion_factor'] ?? 0);
            $qty = round((float) $line['qty'], 4);
            if (! $uom || $factor <= 0 || $qty <= 0 || round($qty * $factor, 4) <= 0) {
                throw ValidationException::withMessages(["items.$i.uom_id" => ['UOM/conversion dan Qty tidak valid.']]);
            }
            $items[] = [
                'sku_id' => (string) $sku['id'],
                'sku_code_snapshot' => (string) $sku['sku_code'],
                'sku_name_snapshot' => (string) $sku['name'],
                'uom_id' => (string) $uom['id'],
                'uom_code_snapshot' => (string) $uom['code'],
                'qty_uom' => $qty,
                'conversion_factor_snapshot' => round($factor, 8),
                'qty_base' => round($qty * $factor, 4),
                'base_uom_id_snapshot' => (string) $sku['base_uom_id'],
                'base_uom_code_snapshot' => (string) $sku['base_uom_code'],
                'notes' => $this->notes($line['notes'] ?? null),
            ];
        }
        return $items;
    }

    private function payloadHash(array $payload): string
    {
        return hash('sha256', json_encode([
            'request_date' => $payload['request_date'],
            'needed_date' => $payload['needed_date'],
            'notes' => $this->notes($payload['notes'] ?? null),
            'items' => array_map(fn (array $item) => [
                'sku_id' => (string) $item['sku_id'],
                'uom_id' => (string) $item['uom_id'],
                'qty' => round((float) $item['qty'], 4),
                'notes' => $this->notes($item['notes'] ?? null),
            ], $payload['items']),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function replaceItems(string $id, array $items): void
    {
        $now = now();
        DB::table('fnb_os_request_items')->insert(array_map(static fn (array $row, int $index) => [
            ...$row, 'id' => (string) Str::ulid(), 'request_id' => $id,
            'line_no' => $index + 1, 'status' => 'draft',
            'created_at' => $now, 'updated_at' => $now,
        ], $items, array_keys($items)));
    }

    private function event(string $requestId, string $code, ?User $actor): void
    {
        DB::table('fnb_os_request_events')->insert([
            'id' => (string) Str::ulid(), 'request_id' => $requestId,
            'event_code' => $code, 'actor_user_id' => $actor?->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function lockRequest(string $id, string $outletId): object
    {
        $row = DB::table('fnb_os_requests')->where('id', $id)
            ->where('outlet_id', $outletId)->lockForUpdate()->first();
        abort_unless($row, 404, 'Outlet Shopping Request tidak ditemukan pada scope outlet ini.');
        return $row;
    }

    private function assertEditable(object $row, int $lockVersion): void
    {
        if ($row->status !== 'draft') {
            throw ValidationException::withMessages(['status' => ['Hanya draft yang dapat diubah.']]);
        }
        if ((int) $row->lock_version !== $lockVersion) {
            throw ValidationException::withMessages(['lock_version' => ['Draft telah diubah pengguna lain. Muat ulang sebelum menyimpan.']]);
        }
    }

    private function assertSameRetry(object $row, string $hash): void
    {
        if (! hash_equals((string) $row->payload_hash, $hash)) {
            throw ValidationException::withMessages(['client_request_key' => ['Draft idempotency key digunakan untuk data berbeda. Buat request baru.']]);
        }
    }

    private function notes(mixed $notes): ?string
    {
        $value = trim((string) ($notes ?? ''));
        return $value === '' ? null : $value;
    }
}
