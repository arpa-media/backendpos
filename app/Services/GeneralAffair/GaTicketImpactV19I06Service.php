<?php

namespace App\Services\GeneralAffair;

use App\Models\GeneralAffair\Ticket;
use App\Models\GeneralAffair\TicketEvent;
use App\Models\User;
use App\Services\UserManagementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * V19-I06 — Only the ten EXACT combinations visible in ticketing slide 26
 * are authoritative. The other 22 combinations require an audited GA override
 * until the linked 32-row classification spreadsheet is supplied.
 */
class GaTicketImpactV19I06Service
{
    public const DIMENSIONS = [
        'keselamatan' => 'Keselamatan',
        'customer_experience' => 'Customer Experience',
        'operasional' => 'Operasional',
        'estetika' => 'Estetika',
        'direct_impact' => 'Direct Impact / Kerugian',
    ];

    public const EXAMPLES = [
        '11111' => 'Q1',
        '11101' => 'Q1',
        '01111' => 'Q1',
        '00001' => 'Q1',
        '01110' => 'Q2',
        '01000' => 'Q2',
        '00101' => 'Q2',
        '01100' => 'Q3',
        '00100' => 'Q3',
        '00010' => 'Q4',
    ];

    public const QUADRANTS = [
        'Q1' => ['priority' => 'P1', 'label' => 'Utama — Urgent & Important', 'sla' => '0–24 jam'],
        'Q2' => ['priority' => 'P2', 'label' => 'Tinggi — Important & Not Urgent', 'sla' => '3 hari'],
        'Q3' => ['priority' => 'P3', 'label' => 'Sedang — Urgent & Not Important', 'sla' => '7–14 hari'],
        'Q4' => ['priority' => 'P4', 'label' => 'Rendah — Not Really Urgent & Not Really Important', 'sla' => '18–30 hari'],
    ];

    public function contract(): array
    {
        return [
            'dimensions' => collect(self::DIMENSIONS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all(),
            'examples' => self::EXAMPLES,
            'quadrants' => self::QUADRANTS,
            'known_patterns' => count(self::EXAMPLES),
            'total_patterns' => 32,
            'requires_manual_override_for_unknown' => true,
        ];
    }

    public function classify(Request $request, bool $requesterMode, ?Ticket $existing = null): ?array
    {
        // Compatibility: older requesters/POS builds sending impact_priority but
        // not the new checklist continue through the original controller.
        if (! $request->exists('impact_checklist')) {
            if ($request->filled('classification_override') || $request->filled('linked_asset_type') || $request->filled('linked_asset_id')) {
                throw ValidationException::withMessages(['impact_checklist' => ['Checklist wajib disertakan saat menggunakan klasifikasi atau tautan asset baru.']]);
            }
            return null;
        }

        $rules = [
            'impact_checklist' => ['required', 'array'],
            'classification_override' => ['nullable', Rule::in(array_keys(self::QUADRANTS))],
            'classification_override_reason' => ['nullable', 'string', 'max:1000'],
            'linked_asset_type' => ['nullable', Rule::in(['ASSET', 'INVENTORY'])],
            'linked_asset_id' => ['nullable', 'ulid'],
        ];
        foreach (self::DIMENSIONS as $key => $label) {
            $rules['impact_checklist.'.$key] = ['required', 'boolean'];
        }
        $values = $request->validate($rules);
        $checklist = (array) $values['impact_checklist'];
        $pattern = implode('', array_map(fn ($key) => (int) (bool) $checklist[$key], array_keys(self::DIMENSIONS)));
        $i14Requester = $requesterMode && $request->attributes->get('ga_i14_ticketing') === true;
        if ($pattern === '00000' && ! $i14Requester) {
            throw ValidationException::withMessages(['impact_checklist' => ['Pilih minimal satu dampak pada checklist.']]);
        }

        $known = self::EXAMPLES[$pattern] ?? null;
        // I14 requester fallback ONLY. Existing manager and legacy requester contracts are unchanged.
        $fallbackQ4 = $i14Requester && $known === null;
        if ($fallbackQ4) $known = 'Q4';
        $override = (string) ($values['classification_override'] ?? '');
        $reason = trim((string) ($values['classification_override_reason'] ?? ''));

        if ($known !== null && $override !== '') {
            throw ValidationException::withMessages(['classification_override' => ['Pola ini sudah ditetapkan pada PPT; klasifikasi tidak dapat ditimpa.']]);
        }
        if ($known === null && $override === '') {
            throw ValidationException::withMessages(['impact_checklist' => [
                'Kombinasi '.$pattern.' belum tercantum pada 10 pola PPT. GA berizin update harus menentukan Q1–Q4 dengan alasan, sampai spreadsheet 32 pola tersedia.',
            ]]);
        }
        if ($known === null && ($requesterMode || ! $this->canOverride($request->user()))) {
            throw ValidationException::withMessages(['classification_override' => ['Hanya petugas GA dengan izin update Ticketing dapat mengonfirmasi kombinasi yang belum terdaftar.']]);
        }
        if ($known === null && mb_strlen($reason) < 10) {
            throw ValidationException::withMessages(['classification_override_reason' => ['Alasan klasifikasi manual minimal 10 karakter untuk audit.']]);
        }

        $outletId = (string) ($request->input('outlet_id') ?: $existing?->outlet_id ?: '');
        $linkedType = (string) ($values['linked_asset_type'] ?? '');
        $linkedId = (string) ($values['linked_asset_id'] ?? '');
        if (($linkedType === '') !== ($linkedId === '')) {
            throw ValidationException::withMessages(['linked_asset_id' => ['Jenis dan ID kartu asset/inventory harus diisi berpasangan.']]);
        }
        if ($requesterMode && $linkedId !== '') {
            throw ValidationException::withMessages(['linked_asset_id' => ['Penautan kartu asset hanya dapat dilakukan petugas GA.']]);
        }

        $asset = $linkedId !== '' ? $this->resolveAsset($outletId, $linkedType, $linkedId) : null;
        $quadrant = $known ?: $override;
        return [
            'pattern' => $pattern,
            'quadrant' => $quadrant,
            'priority' => self::QUADRANTS[$quadrant]['priority'],
            'rule_source' => $fallbackQ4 ? 'I14_REQUESTER_FALLBACK_Q4' : ($known !== null ? 'PPT_SLIDE_26' : 'GA_MANUAL_CONFIRMED'),
            'rule_note' => $fallbackQ4 ? 'Checklist '.$pattern.' belum terpetakan pada 10 pola resmi; otomatis Q4 untuk pengajuan pemohon I14, menunggu verifikasi GA.'
                : ($known !== null ? 'Kombinasi '.$pattern.' sesuai tabel PPT Ticketing GA halaman 26.' : $reason),
            'linked_asset_type' => $linkedType !== '' ? $linkedType : null,
            'linked_asset_id' => $linkedId !== '' ? $linkedId : null,
            'linked_asset_label' => $asset['label'] ?? null,
        ];
    }

    public function persist(Ticket $ticket, array $decision, ?User $actor): void
    {
        $table = DB::table('ga_ticket_impact_classifications');
        $before = $table->where('ticket_id', (string) $ticket->id)->first();
        $fields = [
            'pattern' => $decision['pattern'],
            'quadrant' => $decision['quadrant'],
            'priority' => $decision['priority'],
            'rule_source' => $decision['rule_source'],
            'rule_note' => $decision['rule_note'],
            'linked_asset_type' => $decision['linked_asset_type'],
            'linked_asset_id' => $decision['linked_asset_id'],
            'linked_asset_label' => $decision['linked_asset_label'],
            'classified_by_user_id' => $actor?->id,
            'updated_at' => now(),
        ];
        $different = ! $before;
        if ($before) {
            foreach (['pattern', 'quadrant', 'rule_source', 'rule_note', 'linked_asset_type', 'linked_asset_id'] as $field) {
                if ((string) ($before->{$field} ?? '') !== (string) ($fields[$field] ?? '')) $different = true;
            }
        }
        if (! $different) return;

        if ($before) {
            $table->where('ticket_id', (string) $ticket->id)->update($fields);
        } else {
            $table->insert(['ticket_id' => (string) $ticket->id, 'created_at' => now()] + $fields);
        }

        TicketEvent::query()->create([
            'ticket_id' => (string) $ticket->id,
            'event_type' => 'IMPACT_CLASSIFIED',
            'actor_user_id' => $actor?->id,
            'actor_name_snapshot' => $actor?->name ?: $actor?->username ?: 'System',
            'summary' => sprintf('Klasifikasi checklist %s: %s (%s), sumber %s.', $decision['pattern'], $decision['quadrant'], $decision['priority'], $decision['rule_source']),
            'from_status' => (string) $ticket->status,
            'to_status' => (string) $ticket->status,
            'meta' => ['before' => $before ? (array) $before : null, 'after' => $decision],
            'event_at' => now(),
        ]);
    }

    public function lookup(string $ticketId): ?array
    {
        $row = DB::table('ga_ticket_impact_classifications')->where('ticket_id', $ticketId)->first();
        return $row ? $this->formatRow($row) : null;
    }

    public function lookupMany(array $ticketIds): array
    {
        if ($ticketIds === []) return [];
        return DB::table('ga_ticket_impact_classifications')->whereIn('ticket_id', $ticketIds)
            ->get()->mapWithKeys(fn ($row) => [(string) $row->ticket_id => $this->formatRow($row)])->all();
    }

    public function assetsForOutlet(string $outletId): array
    {
        $assets = DB::table('ga_assets')->where('outlet_id', $outletId)->whereNull('deleted_at')
            ->orderBy('asset_code')->limit(150)->get(['id', 'asset_code', 'item_name']);
        $inventory = DB::table('ga_inventory_items')->where('outlet_id', $outletId)->whereNull('deleted_at')
            ->orderBy('inventory_code')->limit(150)->get(['id', 'inventory_code', 'item_name']);
        return [
            'assets' => $assets->map(fn ($row) => ['id' => (string) $row->id, 'type' => 'ASSET', 'label' => $row->asset_code.' · '.$row->item_name])->all(),
            'inventory' => $inventory->map(fn ($row) => ['id' => (string) $row->id, 'type' => 'INVENTORY', 'label' => $row->inventory_code.' · '.$row->item_name])->all(),
        ];
    }

    private function resolveAsset(string $outletId, string $type, string $id): array
    {
        $asset = $type === 'ASSET'
            ? DB::table('ga_assets')->where('outlet_id', $outletId)->whereNull('deleted_at')->where('id', $id)->first(['asset_code', 'item_name'])
            : DB::table('ga_inventory_items')->where('outlet_id', $outletId)->whereNull('deleted_at')->where('id', $id)->first(['inventory_code', 'item_name']);
        if (! $asset) {
            throw ValidationException::withMessages(['linked_asset_id' => ['Kartu asset/inventory tidak ditemukan pada outlet ticket ini.']]);
        }
        return ['label' => ($asset->asset_code ?? $asset->inventory_code).' · '.$asset->item_name];
    }

    private function canOverride(?User $actor): bool
    {
        if (! $actor) return false;
        if ($actor->can('ga.ticketing.update')) return true;
        $snapshot = app(UserManagementService::class)->currentSessionSnapshot($actor);
        if (in_array('ga.ticketing.update', (array) ($snapshot['permissions'] ?? []), true)) return true;
        foreach ((array) data_get($snapshot, 'access.menus', []) as $menu) {
            if (! is_array($menu)) continue;
            if (($menu['permission_update'] ?? null) === 'ga.ticketing.update'
                && in_array($menu['can_edit'] ?? false, [true, 1, '1'], true)
                && ! in_array($menu['is_active'] ?? true, [false, 0, '0'], true)) return true;
        }
        return false;
    }

    private function formatRow(object $row): array
    {
        $flags = str_split((string) $row->pattern);
        $checklist = [];
        foreach (array_keys(self::DIMENSIONS) as $index => $key) {
            $checklist[$key] = ($flags[$index] ?? '0') === '1';
        }
        return [
            'checklist' => $checklist,
            'pattern' => (string) $row->pattern,
            'quadrant' => (string) $row->quadrant,
            'priority' => (string) $row->priority,
            'rule_source' => (string) $row->rule_source,
            'rule_note' => (string) $row->rule_note,
            'linked_asset_type' => $row->linked_asset_type,
            'linked_asset_id' => $row->linked_asset_id,
            'linked_asset_label' => $row->linked_asset_label,
            'sla' => self::QUADRANTS[(string) $row->quadrant]['sla'] ?? null,
        ];
    }
}
