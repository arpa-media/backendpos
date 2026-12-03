<?php

namespace App\Http\Controllers\Api\V1\GeneralAffair;

use App\Http\Controllers\Controller;
use App\Models\GeneralAffair\Asset;
use App\Models\GeneralAffair\InventoryItem;
use App\Models\Outlet;
use App\Support\OutletScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class GaAssetRepairV19I08Controller extends Controller
{
    private const TABLE = 'ga_asset_repair_events_v19';
    private const REVISIONS = 'ga_asset_repair_revisions_v19';
    private const STATUS = ['DIAJUKAN', 'PROSES', 'SELESAI', 'TERTUNDA'];
    private const EDIT_FIELDS = [
        'repair_date', 'issue_type', 'repair_status', 'pic_name', 'vendor_name',
        'repair_cost', 'description', 'repair_action', 'notes', 'ticket_id',
        'evidence_disk', 'evidence_path', 'evidence_name', 'evidence_mime', 'evidence_bytes',
    ];

    public function meta(Request $request): JsonResponse
    {
        $scope = $this->scopeId($request);
        $outlets = Outlet::query()->when($scope, fn ($q) => $q->whereKey($scope))
            ->orderBy('name')->get(['id', 'code', 'name']);

        return response()->json(['data' => [
            'outlets' => $outlets,
            'types' => [['value' => 'ASSET', 'label' => 'Asset'], ['value' => 'INVENTORY', 'label' => 'Inventory']],
            'statuses' => self::STATUS,
        ]]);
    }

    public function tickets(Request $request): JsonResponse
    {
        $filter = $request->validate([
            'outlet_id' => ['required', 'ulid'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $this->assertOutlet($request, $filter['outlet_id']);
        $query = DB::table('ga_tickets')->where('outlet_id', $filter['outlet_id']);
        if (filled($filter['q'] ?? null)) {
            $term = '%'.trim($filter['q']).'%';
            $query->where(fn ($q) => $q->where('ticket_no', 'like', $term)->orWhere('description', 'like', $term));
        }
        return response()->json(['data' => $query->orderByDesc('created_at')->limit(100)
            ->get(['id', 'ticket_no', 'status', 'description'])]);
    }

    /** Katalog kartu, tidak memuat seluruh histori dan tidak mengubah master inventory. */
    public function cards(Request $request): JsonResponse
    {
        $data = $request->validate([
            'asset_type' => ['required', Rule::in(['ASSET', 'INVENTORY'])],
            'q' => ['nullable', 'string', 'max:150'],
            'outlet_id' => ['nullable', 'ulid'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $type = $data['asset_type'];
        $query = $type === 'ASSET' ? Asset::query() : InventoryItem::query();
        $this->applyScope($query, $request, $data['outlet_id'] ?? null);
        if (filled($data['q'] ?? null)) {
            $term = '%'.trim($data['q']).'%';
            $code = $type === 'ASSET' ? 'asset_code' : 'inventory_code';
            $query->where(fn ($q) => $q->where($code, 'like', $term)->orWhere('item_name', 'like', $term));
        }
        $page = $query->orderBy('item_name')->orderBy('id')->paginate(25);
        $ids = collect($page->items())->pluck('id')->map(fn ($id) => (string) $id)->all();
        $countsQuery = DB::table(self::TABLE)->where('asset_type', $type)->whereIn('asset_id', $ids);
        if ($scope = $this->scopeId($request)) $countsQuery->where('outlet_id', $scope);
        $counts = $countsQuery
            ->select('asset_id')->selectRaw('count(*) as repairs')->selectRaw('sum(repair_cost) as total_cost')
            ->groupBy('asset_id')->get()->keyBy('asset_id');
        return response()->json(['data' => [
            'items' => collect($page->items())->map(function ($asset) use ($type, $counts) {
                $item = $counts->get((string) $asset->id);
                return $this->cardSummary($asset, $type) + [
                    'repair_count' => (int) ($item->repairs ?? 0),
                    'repair_total_cost' => (float) ($item->total_cost ?? 0),
                ];
            })->all(),
            'pagination' => $this->pagination($page),
        ]]);
    }

    /** Satu kartu lengkap beserta riwayat kronologis dan ticket I06 terkait. */
    public function card(Request $request, string $type, string $id): JsonResponse
    {
        $type = strtoupper($type);
        abort_unless(in_array($type, ['ASSET', 'INVENTORY'], true), 404);
        $asset = $this->findCard($request, $type, $id);
        $allHistory = DB::table(self::TABLE)->where('asset_type', $type)->where('asset_id', $id);
        if ($scope = $this->scopeId($request)) $allHistory->where('outlet_id', $scope);
        $repairCount = (clone $allHistory)->count();
        $repairTotal = (float) (clone $allHistory)->sum('repair_cost');
        $history = $allHistory->orderByDesc('repair_date')->orderByDesc('created_at')->limit(200)->get();

        $ticketIds = $history->pluck('ticket_id')->filter()->values();
        if (Schema::hasTable('ga_ticket_impact_classifications')) {
            $ticketIds = $ticketIds->merge(DB::table('ga_ticket_impact_classifications')
                ->where('linked_asset_type', $type)->where('linked_asset_id', $id)->pluck('ticket_id'));
        }
        $linkedTickets = $ticketIds->unique()->isEmpty() ? collect()
            : DB::table('ga_tickets')->whereIn('id', $ticketIds->unique()->all())
                ->where('outlet_id', $asset->outlet_id)->orderByDesc('created_at')
                ->get(['id', 'ticket_no', 'status', 'description', 'created_at']);

        return response()->json(['data' => [
            'card' => $this->cardSummary($asset, $type) + [
                'category' => $type === 'ASSET' ? $asset->category : $asset->item_type,
                'specification' => $type === 'ASSET' ? $asset->specification : null,
                'brand' => $type === 'ASSET' ? $asset->brand : null,
                'serial_number' => $type === 'ASSET' ? $asset->serial_number : null,
                'vendor_name' => $type === 'ASSET' ? $asset->vendor_name : null,
                'purchase_year' => $type === 'ASSET' ? $asset->purchase_year : null,
                'location' => $type === 'INVENTORY' ? $asset->location : null,
                'repair_count' => $repairCount,
                'repair_total_cost' => $repairTotal,
            ],
            'repairs' => $history->map(fn ($row) => $this->serialize($row))->values(),
            'linked_tickets' => $linkedTickets,
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $filter = $request->validate([
            'asset_type' => ['nullable', Rule::in(['ASSET', 'INVENTORY'])],
            'asset_id' => ['nullable', 'ulid'],
            'outlet_id' => ['nullable', 'ulid'],
            'ticket_id' => ['nullable', 'ulid'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $query = DB::table(self::TABLE);
        $scope = $this->scopeId($request);
        if ($scope) $query->where('outlet_id', $scope);
        if (filled($filter['outlet_id'] ?? null)) $query->where('outlet_id', $filter['outlet_id']);
        foreach (['asset_type', 'asset_id', 'ticket_id'] as $key) {
            if (filled($filter[$key] ?? null)) $query->where($key, $filter[$key]);
        }
        if (filled($filter['date_from'] ?? null)) $query->whereDate('repair_date', '>=', $filter['date_from']);
        if (filled($filter['date_to'] ?? null)) $query->whereDate('repair_date', '<=', $filter['date_to']);
        $page = $query->orderByDesc('repair_date')->orderByDesc('created_at')->paginate(25);
        return response()->json(['data' => [
            'items' => collect($page->items())->map(fn ($row) => $this->serialize($row))->all(),
            'pagination' => $this->pagination($page),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateRepair($request, true);
        $asset = $this->findCard($request, $data['asset_type'], $data['asset_id']);
        $this->ensureTicketMatches($asset, $data['asset_type'], (string) $asset->id, $data['ticket_id'] ?? null);
        $key = $data['request_key'] ?? null;
        if ($key) {
            $old = DB::table(self::TABLE)->where('request_key', $key)->first();
            if ($old) {
                abort_unless((string) $old->created_by_user_id === (string) $request->user()->id, 409, 'Kunci request sudah dipakai.');
                $this->assertOutlet($request, (string) $old->outlet_id);
                return response()->json(['data' => $this->serialize($old), 'message' => 'Perbaikan sudah tercatat (idempotent).']);
            }
        }

        $id = (string) Str::ulid();
        $payload = $this->payload($data);
        $payload += [
            'id' => $id, 'asset_type' => $data['asset_type'], 'asset_id' => (string) $asset->id,
            'outlet_id' => (string) $asset->outlet_id,
            'asset_code_snapshot' => $data['asset_type'] === 'ASSET' ? $asset->asset_code : $asset->inventory_code,
            'asset_name_snapshot' => $asset->item_name,
            'request_key' => $key,
            'created_by_user_id' => (string) $request->user()->id,
            'updated_by_user_id' => (string) $request->user()->id,
            'created_at' => now(), 'updated_at' => now(),
        ];
        if ($request->hasFile('evidence')) $payload += $this->saveEvidence($request, $id);
        try {
            DB::transaction(function () use ($payload, $request): void {
                DB::table(self::TABLE)->insert($payload);
                $this->revision($payload['id'], $request, null, $payload);
            }, 3);
        } catch (\Throwable $e) {
            if (! empty($payload['evidence_path'])) Storage::disk('local')->delete($payload['evidence_path']);
            throw $e;
        }
        return response()->json(['data' => $this->serialize(DB::table(self::TABLE)->where('id', $id)->first()), 'message' => 'Riwayat perbaikan berhasil dicatat.'], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $old = DB::table(self::TABLE)->where('id', $id)->first();
        abort_unless($old, 404);
        $this->assertOutlet($request, (string) $old->outlet_id);
        $data = $this->validateRepair($request, false);
        $this->ensureTicketMatches(
            (object) ['outlet_id' => $old->outlet_id],
            (string) $old->asset_type,
            (string) $old->asset_id,
            $data['ticket_id'] ?? null
        );
        $payload = $this->payload($data);
        $payload['updated_by_user_id'] = (string) $request->user()->id;
        $payload['updated_at'] = now();
        if ($request->hasFile('evidence')) $payload += $this->saveEvidence($request, $id);
        try {
            DB::transaction(function () use ($request, $id, $payload): void {
                $before = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
                abort_unless($before, 404);
                DB::table(self::TABLE)->where('id', $id)->update($payload);
                $after = DB::table(self::TABLE)->where('id', $id)->first();
                $this->revision($id, $request, (array) $before, (array) $after);
            }, 3);
        } catch (\Throwable $e) {
            if (! empty($payload['evidence_path'])) Storage::disk('local')->delete($payload['evidence_path']);
            throw $e;
        }
        return response()->json(['data' => $this->serialize(DB::table(self::TABLE)->where('id', $id)->first()), 'message' => 'Riwayat perbaikan diperbarui.']);
    }

    public function evidence(Request $request, string $id)
    {
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        abort_unless($row, 404);
        $this->assertOutlet($request, (string) $row->outlet_id);
        abort_unless($row->evidence_disk === 'local' && filled($row->evidence_path), 404);
        $path = (string) $row->evidence_path;
        abort_unless(str_starts_with($path, 'general-affair/asset-repairs/'.$id.'/') && ! str_contains($path, '..'), 404);
        abort_unless(Storage::disk('local')->exists($path), 404);
        return response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => (string) $row->evidence_mime,
            'Content-Disposition' => 'inline; filename="evidence-'.$id.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function validateRepair(Request $request, bool $creating): array
    {
        $data = $request->validate([
            'asset_type' => [$creating ? 'required' : 'prohibited', Rule::in(['ASSET', 'INVENTORY'])],
            'asset_id' => [$creating ? 'required' : 'prohibited', 'ulid'],
            'request_key' => [$creating ? 'nullable' : 'prohibited', 'uuid'],
            'repair_date' => ['required', 'date_format:Y-m-d'],
            'issue_type' => ['required', 'string', 'max:160'],
            'repair_status' => ['required', Rule::in(self::STATUS)],
            'pic_name' => ['nullable', 'string', 'max:180'],
            'vendor_name' => ['nullable', 'string', 'max:200'],
            'repair_cost' => ['required', 'numeric', 'min:0', 'max:9999999999999999.99'],
            'description' => ['required', 'string', 'max:5000'],
            'repair_action' => ['required', 'string', 'max:5000'],
            'notes' => ['nullable', 'string', 'max:3000'],
            'ticket_id' => ['nullable', 'ulid', Rule::exists('ga_tickets', 'id')],
            'evidence' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:4096'],
        ]);
        return $data;
    }

    private function payload(array $data): array
    {
        $payload = [];
        foreach (['repair_date', 'issue_type', 'repair_status', 'description', 'repair_action'] as $field) {
            $payload[$field] = $data[$field];
        }
        foreach (['pic_name', 'vendor_name', 'notes', 'ticket_id'] as $field) {
            $value = trim((string) ($data[$field] ?? ''));
            $payload[$field] = $value !== '' ? $value : null;
        }
        $payload['repair_cost'] = round((float) $data['repair_cost'], 2);
        return $payload;
    }

    private function findCard(Request $request, string $type, string $id)
    {
        $query = $type === 'ASSET' ? Asset::query() : InventoryItem::query();
        $scope = $this->scopeId($request);
        if ($scope) $query->where('outlet_id', $scope);
        return $query->findOrFail($id);
    }

    private function ensureTicketMatches(object $asset, string $type, string $assetId, ?string $ticketId): void
    {
        if (! $ticketId) return;
        $ticket = DB::table('ga_tickets')->where('id', $ticketId)->first(['id', 'outlet_id']);
        if (! $ticket || (string) $ticket->outlet_id !== (string) $asset->outlet_id) {
            throw ValidationException::withMessages(['ticket_id' => ['Ticket harus berasal dari outlet kartu yang sama.']]);
        }
        if (Schema::hasTable('ga_ticket_impact_classifications')) {
            $linked = DB::table('ga_ticket_impact_classifications')->where('ticket_id', $ticketId)->first();
            if ($linked && $linked->linked_asset_id && ($linked->linked_asset_type !== $type || (string) $linked->linked_asset_id !== $assetId)) {
                throw ValidationException::withMessages(['ticket_id' => ['Ticket sudah terhubung dengan kartu asset/inventory lain.']]);
            }
        }
    }

    private function cardSummary($asset, string $type): array
    {
        return [
            'id' => (string) $asset->id,
            'type' => $type,
            'code' => $type === 'ASSET' ? $asset->asset_code : $asset->inventory_code,
            'name' => $asset->item_name,
            'outlet_id' => (string) $asset->outlet_id,
            'outlet_name' => $asset->outlet_name_snapshot,
            'outlet_code' => $asset->outlet_code_snapshot,
            'condition' => $asset->condition,
            'quantity' => (float) $asset->quantity,
            'purchase_value' => (float) ($type === 'ASSET' ? $asset->purchase_total : $asset->total_value),
            'card_reference' => ($type === 'ASSET' ? 'AST-' : 'INV-').($type === 'ASSET' ? $asset->asset_code : $asset->inventory_code),
        ];
    }

    private function serialize(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'asset_type' => (string) $row->asset_type,
            'asset_id' => (string) $row->asset_id,
            'outlet_id' => (string) $row->outlet_id,
            'asset_code' => $row->asset_code_snapshot,
            'asset_name' => $row->asset_name_snapshot,
            'repair_date' => $row->repair_date,
            'issue_type' => $row->issue_type,
            'repair_status' => $row->repair_status,
            'pic_name' => $row->pic_name,
            'vendor_name' => $row->vendor_name,
            'repair_cost' => (float) $row->repair_cost,
            'description' => $row->description,
            'repair_action' => $row->repair_action,
            'notes' => $row->notes,
            'ticket_id' => $row->ticket_id,
            'evidence_name' => $row->evidence_name,
            'has_evidence' => filled($row->evidence_path),
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];
    }

    private function revision(string $repairId, Request $request, ?array $before, array $after): void
    {
        $filtered = fn (array $source) => array_intersect_key($source, array_fill_keys(self::EDIT_FIELDS, true));
        DB::table(self::REVISIONS)->insert([
            'id' => (string) Str::ulid(),
            'repair_id' => $repairId,
            'actor_user_id' => $request->user()?->id,
            'before_data' => $before ? json_encode($filtered($before)) : null,
            'after_data' => json_encode($filtered($after)),
            'created_at' => now(),
        ]);
    }

    private function saveEvidence(Request $request, string $repairId): array
    {
        $file = $request->file('evidence');
        $extension = strtolower((string) $file->extension());
        $path = $file->storeAs('general-affair/asset-repairs/'.$repairId, (string) Str::ulid().'.'.$extension, 'local');
        if (! $path) abort(500, 'Gagal menyimpan bukti perbaikan.');
        return [
            'evidence_disk' => 'local', 'evidence_path' => $path,
            'evidence_name' => mb_substr((string) $file->getClientOriginalName(), 0, 255),
            'evidence_mime' => (string) $file->getMimeType(),
            'evidence_bytes' => (int) $file->getSize(),
        ];
    }

    private function scopeId(Request $request): ?string
    {
        $scope = OutletScope::id($request);
        if ($scope) return $scope;
        $canAdjust = (bool) $request->attributes->get('outlet_scope_can_adjust', $request->user()?->can_adjust_scope ?? false);
        $assigned = trim((string) ($request->user()?->outlet_id ?? ''));
        if (OutletScope::isLocked($request) || ! $canAdjust) return $assigned !== '' ? $assigned : '__NO_OUTLET__';
        return null;
    }

    private function assertOutlet(Request $request, string $outletId): void
    {
        $scope = $this->scopeId($request);
        if ($scope && $scope !== $outletId) abort(403, 'Outlet tidak berada dalam scope akses Anda.');
    }

    private function applyScope(Builder $query, Request $request, ?string $outletId): void
    {
        $scope = $this->scopeId($request);
        if ($scope) $query->where('outlet_id', $scope);
        if ($outletId) $query->where('outlet_id', $outletId);
    }

    private function pagination($page): array
    {
        return ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(), 'total' => $page->total()];
    }
}
