<?php

namespace App\Services\GeneralAffair;

use App\Services\Support\SimpleXlsxService;
use App\Support\OutletScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * I09 does not post stock, financial journals, or overwrite completed GA audits.
 * Purchases are counted only from explicit confirmation of real MASUK ledger rows.
 */
final class GaInventoryAuditMonthlyV19I09Service
{
    public function __construct(private readonly SimpleXlsxService $xlsx) {}

    public function outlets(Request $request, ?string $company = null, ?string $outletId = null)
    {
        $hasMapping = Schema::hasTable('finance_outlet_company_mappings');
        if ($company && ! $hasMapping) {
            throw ValidationException::withMessages(['company_code' => ['Mapping PT outlet belum tersedia.']]);
        }
        $query = DB::table('outlets as o')->select(['o.id', 'o.code', 'o.name']);
        if ($hasMapping) {
            $query->leftJoin('finance_outlet_company_mappings as pm', function ($join): void {
                $join->on('pm.outlet_id', '=', 'o.id')->where('pm.is_active', true);
            })->addSelect('pm.company_code');
            if ($company) $query->where('pm.company_code', $company);
        }
        if ($outletId) $query->where('o.id', $outletId);
        if ($scope = $this->scopeId($request)) $query->where('o.id', $scope);
        if (Schema::hasColumn('outlets', 'is_active')) $query->where('o.is_active', true);
        return $query->orderBy('o.name')->get()->map(function ($row) {
            if (! property_exists($row, 'company_code')) $row->company_code = null;
            return $row;
        });
    }

    public function ensureOutlet(Request $request, string $outletId): void
    {
        abort_unless($this->outlets($request, null, $outletId)->isNotEmpty(), 403, 'Outlet berada di luar cakupan akses Anda.');
    }

    public function audit(Request $request, string $auditId)
    {
        $audit = DB::table('ga_inventory_audits')->where('id', $auditId)->first();
        abort_unless($audit, 404);
        $this->ensureOutlet($request, (string) $audit->outlet_id);
        return $audit;
    }

    public function auditLines(Request $request, string $auditId, int $page = 1): array
    {
        $audit = $this->audit($request, $auditId);
        $rows = DB::table('ga_inventory_audit_lines as l')
            ->leftJoin('ga_audit_damage_quantities_v19 as d', 'd.audit_line_id', '=', 'l.id')
            ->where('l.audit_id', $audit->id)
            ->orderBy('l.item_type')->orderBy('l.item_code_snapshot')->orderBy('l.id')
            ->select(['l.id','l.item_type','l.item_code_snapshot','l.item_name_snapshot','l.system_quantity',
                'l.actual_quantity','l.actual_condition','l.is_checked','l.has_discrepancy',
                'l.actual_location','d.damaged_qty','d.damage_note'])
            ->paginate(100, ['*'], 'page', $page);
        return ['audit' => [
            'id' => $audit->id, 'audit_number' => $audit->audit_number, 'status' => $audit->status,
            'audit_sequence' => (int) $audit->audit_sequence, 'outlet_id' => $audit->outlet_id,
        ], 'items' => $rows->items(), 'pagination' => $this->pagination($rows)];
    }

    public function saveDamage(Request $request, string $auditId, string $lineId, float $qty, ?string $note): array
    {
        $audit = $this->audit($request, $auditId);
        return DB::transaction(function () use ($request, $audit, $lineId, $qty, $note): array {
            $line = DB::table('ga_inventory_audit_lines')->where('id', $lineId)
                ->where('audit_id', $audit->id)->lockForUpdate()->first();
            abort_unless($line, 404);
            if (! $line->is_checked || $line->actual_quantity === null) {
                throw ValidationException::withMessages(['damaged_qty' => ['Qty rusak hanya dapat diisi setelah line audit diperiksa.']]);
            }
            $actual = (float) $line->actual_quantity;
            if ($qty < 0 || $qty > $actual + 0.000001) {
                throw ValidationException::withMessages(['damaged_qty' => ['Qty rusak harus antara 0 dan qty fisik aktual.']]);
            }
            if ($line->item_type === 'ASSET' && abs($qty - round($qty)) > 0.000001) {
                throw ValidationException::withMessages(['damaged_qty' => ['Qty rusak Asset wajib bilangan bulat.']]);
            }
            $before = DB::table('ga_audit_damage_quantities_v19')->where('audit_line_id', $lineId)->lockForUpdate()->first();
            $payload = [
                'damaged_qty' => round($qty, 3), 'damage_note' => $note,
                'updated_by_user_id' => (string) $request->user()->id, 'updated_at' => now(),
            ];
            DB::table('ga_audit_damage_quantities_v19')->updateOrInsert(
                ['audit_line_id' => $lineId], $payload + ['created_at' => $before->created_at ?? now()]
            );
            $this->logChange('DAMAGE', $lineId, $before, $payload, (string) $request->user()->id);
            return ['audit_line_id' => $lineId, 'damaged_qty' => round($qty, 3), 'damage_note' => $note,
                'addendum_after_completion' => $audit->status === 'COMPLETED'];
        }, 3);
    }

    public function purchaseCandidates(Request $request, int $year, int $month, ?string $company, ?string $outletId, int $page = 1): array
    {
        $outletIds = $this->outlets($request, $company, $outletId)->pluck('id')->all();
        [$from, $to] = $this->range($year, $month);
        $paginator = $this->incomingBase($outletIds, $from, $to)
            ->orderByDesc('m.movement_at')->orderByDesc('m.id')->paginate(30, ['*'], 'page', $page);
        return ['items' => $paginator->items(), 'pagination' => $this->pagination($paginator)];
    }

    public function verifyPurchase(Request $request, string $movementId, string $status, float $qty,
        ?string $reference, ?string $note): array
    {
        return DB::transaction(function () use ($request, $movementId, $status, $qty, $reference, $note): array {
            $movement = DB::table('ga_inventory_movements')->where('id', $movementId)->lockForUpdate()->first();
            abort_unless($movement, 404);
            if ($movement->movement_status !== 'MASUK' || $movement->destination_type !== 'OUTLET' || ! $movement->destination_outlet_id) {
                throw ValidationException::withMessages(['movement_id' => ['Hanya pergerakan MASUK ke outlet yang dapat diverifikasi.']]);
            }
            $this->ensureOutlet($request, (string) $movement->destination_outlet_id);
            $actual = (float) $movement->quantity;
            if ($status === 'CONFIRMED') {
                if ($qty <= 0 || $qty > $actual + 0.000001) {
                    throw ValidationException::withMessages(['verified_qty' => ['Qty pembelian harus lebih dari 0 dan tidak melebihi qty MASUK.']]);
                }
                if (! $reference) throw ValidationException::withMessages(['document_reference' => ['Nomor PO/GR/invoice wajib diisi untuk pembelian yang dikonfirmasi.']]);
            } else {
                $qty = 0;
            }
            if ($movement->item_type === 'ASSET' && abs($qty - round($qty)) > 0.000001) {
                throw ValidationException::withMessages(['verified_qty' => ['Qty pembelian Asset harus bilangan bulat.']]);
            }
            $before = DB::table('ga_inventory_purchase_verifications_v19')->where('movement_id', $movementId)->lockForUpdate()->first();
            $payload = [
                'status' => $status, 'verified_qty' => round($qty, 3), 'document_reference' => $reference,
                'verification_note' => $note, 'verified_by_user_id' => (string) $request->user()->id,
                'verified_at' => now(), 'updated_at' => now(),
            ];
            DB::table('ga_inventory_purchase_verifications_v19')->updateOrInsert(
                ['movement_id' => $movementId], $payload + ['created_at' => $before->created_at ?? now()]
            );
            $this->logChange('PURCHASE', $movementId, $before, $payload, (string) $request->user()->id);
            return ['movement_id' => $movementId, 'status' => $status,
                'verified_qty' => round($qty, 3), 'document_reference' => $reference];
        }, 3);
    }

    /** Report assembled from one final audit per outlet and confirmed MASUK only. */
    public function report(Request $request, int $year, int $month, ?string $company, ?string $outletId): array
    {
        $outlets = $this->outlets($request, $company, $outletId);
        $outletIds = $outlets->pluck('id')->all();
        $outletMap = $outlets->keyBy('id');
        $audits = DB::table('ga_inventory_audits')->whereIn('outlet_id', $outletIds)
            ->where('audit_year', $year)->where('audit_month', $month)
            ->orderByDesc('audit_sequence')->orderByDesc('completed_at')->get();
        $finals = $audits->filter(fn ($a) => $a->status === 'COMPLETED')->unique('outlet_id')->values();
        $finalIds = $finals->pluck('id')->all();
        $latestAll = $audits->unique('outlet_id')->keyBy('outlet_id');

        $auditLines = DB::table('ga_inventory_audit_lines as l')
            ->leftJoin('ga_audit_damage_quantities_v19 as d', 'd.audit_line_id', '=', 'l.id')
            ->whereIn('l.audit_id', $finalIds)
            ->select(['l.id','l.audit_id','l.item_type','l.asset_id','l.inventory_item_id','l.item_code_snapshot',
                'l.item_name_snapshot','l.system_quantity','l.actual_quantity','l.actual_condition',
                'l.has_discrepancy','l.is_checked','l.system_location','l.actual_location',
                'd.damaged_qty','d.damage_note'])
            ->orderBy('l.item_code_snapshot')->get();

        [$from, $to] = $this->range($year, $month);
        $movements = $this->incomingBase($outletIds, $from, $to)->orderBy('m.movement_at')->get();
        $auditById = $finals->keyBy('id');
        $items = [];
        $lineDetails = [];
        $purchases = [];
        $damagedTotal = 0.0;
        $pendingDamage = 0;
        $boughtTotal = 0.0;
        $unverifiedMoves = 0;
        foreach ($auditLines as $line) {
            $audit = $auditById->get($line->audit_id);
            if (! $audit) continue;
            $outlet = $outletMap->get($audit->outlet_id);
            $id = $line->item_type === 'ASSET' ? $line->asset_id : $line->inventory_item_id;
            $key = (string) $audit->outlet_id.'|'.$line->item_type.'|'.($id ?: $line->item_code_snapshot);
            $entry = $items[$key] ?? $this->entry($outlet, $line->item_type, (string) $line->item_code_snapshot, (string) $line->item_name_snapshot);
            $entry['audit_quantity'] += (float) ($line->actual_quantity ?? 0);
            if ($line->damaged_qty !== null) {
                $entry['damaged_qty'] += (float) $line->damaged_qty;
                $damagedTotal += (float) $line->damaged_qty;
            } elseif ($line->is_checked && (float) $line->actual_quantity > 0
                && in_array((string) $line->actual_condition, ['Rusak', 'Sedikit Rusak'], true)) {
                $entry['unclassified_damage_lines']++;
                $pendingDamage++;
            }
            $entry['audit_line_count']++;
            $items[$key] = $entry;
            $lineDetails[] = [
                'outlet_code' => $outlet->code ?? '', 'company_code' => $outlet->company_code ?? '',
                'audit_number' => $audit->audit_number, 'audit_sequence' => (int) $audit->audit_sequence,
                'item_type' => $line->item_type, 'item_code' => $line->item_code_snapshot,
                'item_name' => $line->item_name_snapshot, 'system_qty' => (float) $line->system_quantity,
                'actual_qty' => $line->actual_quantity === null ? null : (float) $line->actual_quantity,
                'condition' => $line->actual_condition, 'system_location' => $line->system_location,
                'actual_location' => $line->actual_location, 'damaged_qty' => $line->damaged_qty === null ? null : (float) $line->damaged_qty,
                'damage_note' => $line->damage_note, 'has_discrepancy' => (bool) $line->has_discrepancy,
            ];
        }
        foreach ($movements as $move) {
            $outlet = $outletMap->get($move->destination_outlet_id);
            $id = $move->item_type === 'ASSET' ? $move->asset_id : $move->inventory_item_id;
            $key = (string) $move->destination_outlet_id.'|'.$move->item_type.'|'.($id ?: $move->item_code_snapshot);
            $entry = $items[$key] ?? $this->entry($outlet, $move->item_type, (string) $move->item_code_snapshot, (string) $move->item_name_snapshot);
            if ($move->purchase_status === 'CONFIRMED') {
                $entry['bought_qty'] += (float) $move->verified_qty;
                $boughtTotal += (float) $move->verified_qty;
            } elseif ($move->purchase_status === null) {
                $unverifiedMoves++;
            }
            $items[$key] = $entry;
            $purchases[] = [
                'movement_id' => $move->id, 'movement_number' => $move->movement_number,
                'movement_at' => $move->movement_at, 'outlet_code' => $outlet->code ?? '',
                'company_code' => $outlet->company_code ?? '', 'item_type' => $move->item_type,
                'item_code' => $move->item_code_snapshot, 'item_name' => $move->item_name_snapshot,
                'incoming_qty' => (float) $move->quantity, 'verification_status' => $move->purchase_status ?: 'UNVERIFIED',
                'verified_qty' => (float) ($move->verified_qty ?? 0), 'document_reference' => $move->document_reference,
            ];
        }

        $outletRows = $outlets->map(function ($outlet) use ($finals, $latestAll, $items) {
            $final = $finals->firstWhere('outlet_id', $outlet->id);
            $latest = $latestAll->get($outlet->id);
            $same = collect($items)->where('outlet_id', (string) $outlet->id);
            return [
                'outlet_id' => (string) $outlet->id, 'outlet_code' => $outlet->code,
                'outlet_name' => $outlet->name, 'company_code' => $outlet->company_code,
                'audit_id' => $final->id ?? null, 'audit_number' => $final->audit_number ?? null,
                'audit_sequence' => (int) ($final->audit_sequence ?? 0),
                'has_unfinished_reaudit' => $latest && $latest->status !== 'COMPLETED'
                    && (int) $latest->audit_sequence > (int) ($final->audit_sequence ?? 0),
                'audit_status' => $final ? 'COMPLETED' : ($latest->status ?? 'NOT_AUDITED'),
                'bought_qty' => round($same->sum('bought_qty'), 3),
                'damaged_qty' => round($same->sum('damaged_qty'), 3),
                'pending_damage_lines' => $same->sum('unclassified_damage_lines'),
            ];
        })->all();

        return [
            'period' => ['year' => $year, 'month' => $month],
            'summary' => [
                'outlets' => count($outletRows), 'completed_outlets' => $finals->count(),
                'bought_qty' => round($boughtTotal, 3), 'damaged_qty' => round($damagedTotal, 3),
                'pending_damage_lines' => $pendingDamage, 'unverified_masuk' => $unverifiedMoves,
            ],
            'outlets' => $outletRows, 'items' => array_values($items),
            'lines' => $lineDetails, 'purchase_movements' => $purchases,
            'final_audits' => $finals->map(fn ($audit) => [
                'audit_id' => $audit->id, 'audit_number' => $audit->audit_number,
                'outlet_id' => $audit->outlet_id, 'audit_sequence' => (int) $audit->audit_sequence,
                'completed_at' => $audit->completed_at,
            ])->all(),
        ];
    }

    public function export(Request $request, int $year, int $month, ?string $company, ?string $outletId)
    {
        $report = $this->report($request, $year, $month, $company, $outletId);
        $sheets = [
            ['name' => 'Per Outlet', 'rows' => array_merge([
                ['Periode','PT','Outlet','Status Audit','Nomor Audit Final','Versi Final','Re-Audit Berjalan','Qty Beli Terverifikasi','Qty Rusak Tercatat','Line Rusak Belum Dirinci'],
            ], array_map(fn ($r) => [sprintf('%04d-%02d', $year, $month), $r['company_code'], $r['outlet_code'].' - '.$r['outlet_name'],
                $r['audit_status'], $r['audit_number'], $r['audit_sequence'], $r['has_unfinished_reaudit'] ? 'Ya' : 'Tidak',
                $r['bought_qty'], $r['damaged_qty'], $r['pending_damage_lines']], $report['outlets']))],
            ['name' => 'Rekap Item', 'rows' => array_merge([
                ['PT','Outlet','Jenis','Kode Item','Nama Item','Qty Audit Terakhir','Qty Beli Terverifikasi','Qty Rusak','Line Rusak Belum Dirinci'],
            ], array_map(fn ($r) => [$r['company_code'], $r['outlet_code'], $r['item_type'], $r['item_code'],
                $r['item_name'], $r['audit_quantity'], $r['bought_qty'], $r['damaged_qty'], $r['unclassified_damage_lines']], $report['items']))],
            ['name' => 'Detail Audit Final', 'rows' => array_merge([
                ['PT','Outlet','Nomor Audit','Versi','Jenis','Kode Item','Nama Item','Qty Sistem','Qty Fisik','Kondisi Aktual','Lokasi Sistem','Lokasi Aktual','Qty Rusak (kosong=belum diisi)','Catatan Rusak','Ada Selisih'],
            ], array_map(fn ($r) => [$r['company_code'], $r['outlet_code'], $r['audit_number'], $r['audit_sequence'],
                $r['item_type'], $r['item_code'], $r['item_name'], $r['system_qty'], $r['actual_qty'],
                $r['condition'], $r['system_location'], $r['actual_location'], $r['damaged_qty'],
                $r['damage_note'], $r['has_discrepancy'] ? 'Ya' : 'Tidak'], $report['lines']))],
            ['name' => 'Log Masuk Pembelian', 'rows' => array_merge([
                ['PT','Outlet','No Movement','Tanggal Masuk','Jenis','Kode Item','Nama Item','Qty MASUK','Status Verifikasi','Qty Dibeli','Referensi PO-GR-Invoice'],
            ], array_map(fn ($r) => [$r['company_code'], $r['outlet_code'], $r['movement_number'],
                $r['movement_at'], $r['item_type'], $r['item_code'], $r['item_name'], $r['incoming_qty'],
                $r['verification_status'], $r['verified_qty'], $r['document_reference']], $report['purchase_movements']))],
        ];
        return $this->xlsx->downloadWorkbook(
            sprintf('ga_audit_inventory_%04d%02d_%s.xlsx', $year, $month, now()->format('Ymd_His')),
            $sheets
        );
    }

    private function incomingBase(array $outletIds, string $from, string $to)
    {
        return DB::table('ga_inventory_movements as m')
            ->leftJoin('ga_inventory_purchase_verifications_v19 as v', 'v.movement_id', '=', 'm.id')
            ->where('m.movement_status', 'MASUK')->where('m.destination_type', 'OUTLET')
            ->whereIn('m.destination_outlet_id', $outletIds)
            ->where('m.movement_at', '>=', $from)->where('m.movement_at', '<', $to)
            ->select(['m.id','m.movement_number','m.item_type','m.asset_id','m.inventory_item_id',
                'm.item_code_snapshot','m.item_name_snapshot','m.movement_at','m.quantity','m.destination_outlet_id',
                'v.status as purchase_status','v.verified_qty','v.document_reference','v.verification_note']);
    }

    private function entry(?object $outlet, string $type, string $code, string $name): array
    {
        return [
            'outlet_id' => (string) ($outlet->id ?? ''), 'outlet_code' => $outlet->code ?? '',
            'company_code' => $outlet->company_code ?? null, 'item_type' => $type,
            'item_code' => $code, 'item_name' => $name,
            'audit_quantity' => 0.0, 'bought_qty' => 0.0, 'damaged_qty' => 0.0,
            'unclassified_damage_lines' => 0, 'audit_line_count' => 0,
        ];
    }

    private function logChange(string $type, string $id, ?object $before, array $after, string $actor): void
    {
        DB::table('ga_inventory_audit_i09_changes')->insert([
            'id' => (string) Str::ulid(), 'entity_type' => $type, 'entity_id' => $id,
            'before_data' => $before ? json_encode($before) : null,
            'after_data' => json_encode($after), 'actor_user_id' => $actor, 'created_at' => now(),
        ]);
    }

    private function range(int $year, int $month): array
    {
        $start = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'Asia/Makassar')->startOfMonth();
        return [$start->format('Y-m-d H:i:s'), $start->addMonth()->format('Y-m-d H:i:s')];
    }

    private function scopeId(Request $request): ?string
    {
        $scope = OutletScope::id($request);
        if ($scope) return $scope;
        $adjust = (bool) $request->attributes->get('outlet_scope_can_adjust', $request->user()?->can_adjust_scope ?? false);
        $assigned = trim((string) ($request->user()?->outlet_id ?? ''));
        if (OutletScope::isLocked($request) || ! $adjust) return $assigned !== '' ? $assigned : '__NO_OUTLET__';
        return null;
    }

    private function pagination($page): array
    {
        return ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'total' => $page->total(), 'per_page' => $page->perPage()];
    }
}
