<?php

namespace App\Services\StockInventory;

use App\Models\StockInventory\StockCancellationRequest;
use App\Models\StockInventory\StockOpname;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Build and persist an OS-only, idempotent Outlet Shopping draft from a submitted Stock Opname. */
final class OutletShoppingOpnameRecommendationV5I08Service
{
    public function __construct(
        private readonly StockSnapshotService $snapshotService,
        private readonly OutletShoppingRequestService $outletShopping,
    ) {
    }

    public function preview(string $outletId, ?string $asOfDate = null): array
    {
        $this->assertSchema();
        $snapshot = $this->snapshotService->build($outletId, $asOfDate, true, true);
        $opname = $snapshot['latest_opname'] ?? null;
        if (! $opname || ($opname['status'] ?? null) !== 'submitted') {
            throw ValidationException::withMessages([
                'as_of_date' => ['Belum ada Stock Opname submitted untuk outlet/tanggal ini.'],
            ]);
        }
        $cancellationPending = StockCancellationRequest::query()
            ->where('document_type', StockCancellationRequest::TYPE_STOCK_OPNAME)
            ->where('document_id', (string) $opname['id'])
            ->where('status', StockCancellationRequest::STATUS_PENDING)
            ->exists();
        if ($cancellationPending) {
            throw ValidationException::withMessages([
                'status' => ['Opname sedang menunggu persetujuan pembatalan.'],
            ]);
        }
        $items = StockOpnameMethodRouterV5I08::recommended($snapshot['items'] ?? [], 'OS');
        $key = StockOpnameMethodRouterV5I08::sourceKey($outletId, (string) $opname['id']);
        $existing = DB::table('fnb_os_requests')
            ->where('outlet_id', $outletId)->where('client_request_key', $key)
            ->first(['id', 'request_number', 'status']);

        return [
            'opname' => $opname,
            'as_of_date' => $snapshot['as_of_date'],
            'method' => 'OS',
            'destination' => 'OUTLET_SHOPPING_FNB',
            'items' => array_map(static fn (array $row): array => [
                'sku_id' => $row['sku_id'],
                'sku_code' => $row['sku_code'],
                'sku_name' => $row['sku_name'],
                'method' => 'OS',
                'base_uom_code' => $row['base_uom']['code'] ?? $row['uom_code'],
                'recommended_qty_base' => round((float) $row['recommended_request_qty'], 4),
                'actual_qty_base' => $row['actual_qty'],
                'par_qty_base' => $row['par_qty'],
            ], $items),
            'count' => count($items),
            'existing_request' => $existing ? [
                'id' => (string) $existing->id,
                'request_number' => (string) $existing->request_number,
                'status' => (string) $existing->status,
            ] : null,
        ];
    }

    public function createDraft(string $outletId, ?string $asOfDate, string $expectedOpnameId, User $actor): array
    {
        return DB::transaction(function () use ($outletId, $asOfDate, $expectedOpnameId, $actor): array {
            // Lock the actual source document to serialize competing creates/cancellations.
            // Preview recomputes the recommendation AFTER the document lock.
            $source = StockOpname::query()->where('outlet_id', $outletId)
                ->where('status', 'submitted')
                ->whereDate('opname_date', '<=', $asOfDate ?: now('Asia/Jakarta')->toDateString())
                ->orderByDesc('opname_date')->orderByDesc('submitted_at')->first();
            if (! $source) {
                throw ValidationException::withMessages(['as_of_date' => ['Belum ada opname submitted.']]);
            }
            StockOpname::query()->whereKey((string) $source->id)->lockForUpdate()->firstOrFail();
            $recommendation = $this->preview($outletId, $asOfDate);
            $opname = $recommendation['opname'];
            if ((string) $opname['id'] !== $expectedOpnameId || (string) $opname['id'] !== (string) $source->id) {
                throw ValidationException::withMessages(['as_of_date' => ['Opname terbaru berubah. Muat ulang rekomendasi.']]);
            }
            $key = StockOpnameMethodRouterV5I08::sourceKey($outletId, (string) $opname['id']);
            $existing = DB::table('fnb_os_requests')
                ->where('outlet_id', $outletId)->where('client_request_key', $key)->first(['id']);
            if ($existing) {
                return $this->outletShopping->show((string) $existing->id, $outletId);
            }
            if (! $recommendation['count']) {
                throw ValidationException::withMessages([
                    'items' => ['Tidak ada rekomendasi SKU OS di bawah Par Stock pada opname ini.'],
                ]);
            }
            if ($recommendation['count'] > 500) {
                throw ValidationException::withMessages(['items' => ['Maksimal 500 SKU per draft. Pilih item manual atau periksa Par Stock.']]);
            }
            // Lock and recheck methods before committing a generated OS document.
            $skuIds = array_column($recommendation['items'], 'sku_id');
            $skuMethods = DB::table('stk_skus')->whereIn('id', $skuIds)
                ->where('is_active', true)->whereNull('deleted_at')
                ->lockForUpdate()->pluck('method', 'id');
            foreach ($skuIds as $skuId) {
                if (StockOpnameMethodRouterV5I08::method($skuMethods[$skuId] ?? null) !== 'OS') {
                    throw ValidationException::withMessages(['items' => ['Method SKU berubah saat membuat draft. Refresh rekomendasi OS.']]);
                }
            }
            $catalog = collect($this->outletShopping->catalogs($outletId)['skus'] ?? [])->keyBy('id');
            $lines = [];
            foreach ($recommendation['items'] as $index => $item) {
                $sku = $catalog->get((string) $item['sku_id']);
                $baseId = (string) ($sku['base_uom_id'] ?? '');
                $baseUom = collect($sku['uoms'] ?? [])->firstWhere('id', $baseId);
                if (! $sku || ! $baseUom || (float) ($baseUom['conversion_factor'] ?? 0) !== 1.0) {
                    throw ValidationException::withMessages([
                        "items.$index.uom_id" => ['UOM dasar SKU OS tidak tersedia untuk draft otomatis.'],
                    ]);
                }
                $lines[] = [
                    'sku_id' => (string) $item['sku_id'],
                    'uom_id' => $baseId,
                    'qty' => (float) $item['recommended_qty_base'],
                    'notes' => 'Rekomendasi opname '.$opname['date'].' (OS)',
                ];
            }
            $businessDate = CarbonImmutable::now('Asia/Makassar')->toDateString();
            $opnameDate = (string) $opname['date'];
            $request = $this->outletShopping->createDraft($outletId, [
                'client_request_key' => $key,
                'request_date' => $businessDate,
                'needed_date' => $businessDate,
                'notes' => 'ERP V5 I08 · Rekomendasi OS dari Stock Opname '.$opnameDate.' · ID '.$opname['id'],
                'items' => $lines,
            ], $actor);
            DB::table('fnb_os_request_events')->insert([
                'id' => (string) Str::ulid(), 'request_id' => $request['id'],
                'event_code' => 'draft_from_opname_v5_i08',
                'actor_user_id' => $actor->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return $this->outletShopping->show((string) $request['id'], $outletId);
        }, 3);
    }

    private function assertSchema(): void
    {
        if (! Schema::hasColumn('stk_skus', 'method') || ! Schema::hasTable('fnb_os_requests')) {
            throw ValidationException::withMessages([
                'schema' => ['I07 migration SKU Method dan tabel Outlet Shopping harus tersedia sebelum I08.'],
            ]);
        }
    }
}
