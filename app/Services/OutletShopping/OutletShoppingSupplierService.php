<?php

namespace App\Services\OutletShopping;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** V21-I02: one FnB supplier catalogue shared across outlets; preserve historic IDs. */
class OutletShoppingSupplierService
{
    // The legacy outlet_id column is retained for historical rows and foreign
    // document references. New global rows use this non-outlet origin marker.
    private const GLOBAL_ORIGIN = 'GLOBAL';

    // Keep the old outletId argument for callers from earlier V20 deployments.
    // It no longer filters the shared supplier master.
    public function paginate(string $outletId, array $filters): array
    {
        $query = DB::table('fnb_os_suppliers');
        $status = (string) ($filters['status'] ?? 'active');
        if ($status === 'active') $query->where('is_active', true);
        if ($status === 'inactive') $query->where('is_active', false);
        if (trim((string) ($filters['q'] ?? '')) !== '') {
            $q = addcslashes(trim((string) $filters['q']), '%_\\');
            $query->where(function ($builder) use ($q): void {
                $builder->where('name', 'like', "%{$q}%")
                    ->orWhere('pic_name', 'like', "%{$q}%")
                    ->orWhere('whatsapp_digits', 'like', "%{$q}%");
            });
        }
        $result = $query->select([
            'id', 'name', 'address_or_notes', 'pic_name', 'whatsapp_raw',
            'whatsapp_digits', 'email', 'is_active', 'lock_version',
            'created_at', 'updated_at', 'deactivated_at',
        ])->orderBy('name')->orderBy('id')->paginate(min(max((int) ($filters['per_page'] ?? 20), 5), 100));
        return [
            'items' => array_map(fn ($row) => $this->serialize($row), $result->items()),
            'pagination' => [
                'total' => $result->total(), 'per_page' => $result->perPage(),
                'current_page' => $result->currentPage(), 'last_page' => $result->lastPage(),
                'from' => $result->firstItem(), 'to' => $result->lastItem(),
            ],
        ];
    }

    public function options(string $outletId): array
    {
        return DB::table('fnb_os_suppliers')
            ->where('is_active', true)->orderBy('name')->limit(500)
            ->get(['id', 'name', 'whatsapp_digits', 'pic_name'])
            ->map(fn ($row) => (array) $row)->all();
    }

    public function show(string $id, string $outletId): array
    {
        $row = $this->findOrFail($id, $outletId);
        $events = DB::table('fnb_os_supplier_events')->where('supplier_id', $id)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(50)
            ->get(['id', 'event_code', 'actor_user_id', 'created_at'])
            ->map(fn ($event) => (array) $event)->all();
        return [...$this->serialize($row), 'events' => $events];
    }

    public function create(string $outletId, array $payload, ?User $actor): array
    {
        $outletId = self::GLOBAL_ORIGIN;
        $data = $this->normalized($payload);
        $key = trim((string) $payload['client_create_key']);
        $hash = $this->intentHash($data);
        // Fast path for a delayed HTTP retry, even after the supplier was edited.
        $existing = DB::table('fnb_os_suppliers')->where('client_create_key', $key)->first();
        if ($existing) {
            $this->assertSameCreate($existing, $hash);
            return $this->show((string) $existing->id, $outletId);
        }

        $id = DB::transaction(function () use ($outletId, $data, $key, $hash, $actor): string {
            $retry = DB::table('fnb_os_suppliers')->where('client_create_key', $key)->first();
            if ($retry) {
                $this->assertSameCreate($retry, $hash);
                return (string) $retry->id;
            }
            // Existing per-outlet suppliers are already global records: do not
            // create a second master row with the same normalized name.
            $this->assertNameAvailable($outletId, $data['name_key'], '');
            $id = (string) Str::ulid();
            $now = now();
            $inserted = DB::table('fnb_os_suppliers')->insertOrIgnore([
                ...$data, 'id' => $id, 'outlet_id' => $outletId,
                'is_active' => true, 'lock_version' => 1,
                'client_create_key' => $key, 'create_payload_hash' => $hash,
                'created_by_user_id' => $actor?->id,
                'updated_by_user_id' => $actor?->id,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            if (! $inserted) {
                $retry = DB::table('fnb_os_suppliers')->where('client_create_key', $key)->first();
                if ($retry) {
                    $this->assertSameCreate($retry, $hash);
                    return (string) $retry->id;
                }
                $this->duplicateName();
            }
            $this->recordEvent($id, 'created', $actor, null, $this->auditSnapshot($data, true));
            return $id;
        }, 3);

        return $this->show($id, $outletId);
    }

    public function update(string $id, string $outletId, array $payload, ?User $actor): array
    {
        $data = $this->normalized($payload);
        try {
            DB::transaction(function () use ($id, $outletId, $payload, $actor, $data): void {
                $old = $this->lockSupplier($id, $outletId);
                $this->checkVersion($old, (int) $payload['lock_version']);
                if (! $old->is_active) {
                    throw ValidationException::withMessages(['status' => ['Supplier nonaktif. Aktifkan kembali sebelum mengubah data.']]);
                }
                // Legacy deployments may have two supplier IDs with identical
                // names across outlets; preserve both and allow contact edits.
                if ($data['name_key'] !== (string) $old->name_key) {
                    $this->assertNameAvailable($outletId, $data['name_key'], $id);
                }
                DB::table('fnb_os_suppliers')->where('id', $id)->update([
                    ...$data,
                    'lock_version' => (int) $old->lock_version + 1,
                    'updated_by_user_id' => $actor?->id,
                    'updated_at' => now(),
                    // Original create_payload_hash is immutable for idempotent retries.
                ]);
                $this->recordEvent(
                    $id, 'updated', $actor, $this->auditSnapshot((array) $old, (bool) $old->is_active),
                    $this->auditSnapshot($data, true)
                );
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            $this->duplicateName();
        }
        return $this->show($id, $outletId);
    }

    public function deactivate(string $id, string $outletId, int $version, ?User $actor): array
    {
        DB::transaction(function () use ($id, $outletId, $version, $actor): void {
            $row = $this->lockSupplier($id, $outletId);
            if (! $row->is_active) return; // Retry is a no-op; do not duplicate audit.
            $this->checkVersion($row, $version);
            DB::table('fnb_os_suppliers')->where('id', $id)->update([
                'is_active' => false,
                'lock_version' => (int) $row->lock_version + 1,
                'deactivated_at' => now(),
                'deactivated_by_user_id' => $actor?->id,
                'updated_by_user_id' => $actor?->id,
                'updated_at' => now(),
            ]);
            $this->recordEvent($id, 'deactivated', $actor,
                $this->auditSnapshot((array) $row, true),
                $this->auditSnapshot((array) $row, false));
        }, 3);
        return $this->show($id, $outletId);
    }

    public function reactivate(string $id, string $outletId, int $version, ?User $actor): array
    {
        DB::transaction(function () use ($id, $outletId, $version, $actor): void {
            $row = $this->lockSupplier($id, $outletId);
            if ($row->is_active) return;
            $this->checkVersion($row, $version);
            DB::table('fnb_os_suppliers')->where('id', $id)->update([
                'is_active' => true,
                'lock_version' => (int) $row->lock_version + 1,
                'deactivated_at' => null, 'deactivated_by_user_id' => null,
                'updated_by_user_id' => $actor?->id, 'updated_at' => now(),
            ]);
            $this->recordEvent($id, 'reactivated', $actor,
                $this->auditSnapshot((array) $row, false),
                $this->auditSnapshot((array) $row, true));
        }, 3);
        return $this->show($id, $outletId);
    }

    /**
     * Future PO/Request code must copy these fields into its own document row;
     * never render historical documents from current supplier master values.
     */
    public function snapshotForDocument(string $supplierId, string $outletId): array
    {
        $row = $this->findOrFail($supplierId, $outletId);
        if (! $row->is_active) {
            throw ValidationException::withMessages(['supplier_id' => ['Supplier nonaktif tidak dapat dipilih untuk order baru.']]);
        }
        return [
            'supplier_id' => (string) $row->id,
            'supplier_name_snapshot' => (string) $row->name,
            'supplier_address_snapshot' => $row->address_or_notes,
            'supplier_pic_snapshot' => (string) $row->pic_name,
            'supplier_whatsapp_snapshot' => (string) $row->whatsapp_digits,
            'supplier_email_snapshot' => $row->email,
        ];
    }

    /** @return array<string, mixed> */
    private function normalized(array $payload): array
    {
        $name = Str::squish(trim((string) $payload['name']));
        $pic = Str::squish(trim((string) $payload['pic_name']));
        $raw = trim((string) $payload['whatsapp']);
        $email = trim((string) ($payload['email'] ?? ''));
        if ($name === '' || $pic === '') {
            throw ValidationException::withMessages(['name' => ['Nama supplier dan PIC wajib diisi.']]);
        }
        return [
            'name' => $name,
            'name_key' => Str::lower($name),
            'address_or_notes' => $this->nullableTrim($payload['address_or_notes'] ?? null),
            'pic_name' => $pic,
            'whatsapp_raw' => $raw,
            'whatsapp_digits' => $this->normalizeWhatsapp($raw),
            'email' => $email === '' ? null : Str::lower($email),
        ];
    }

    private function normalizeWhatsapp(string $raw): string
    {
        if (! preg_match('/^\+?[0-9\s().-]+$/u', $raw)) {
            throw ValidationException::withMessages(['whatsapp' => ['Nomor WhatsApp hanya boleh angka, +, spasi, (), titik, atau tanda hubung.']]);
        }
        $digits = preg_replace('/\D+/', '', $raw);
        if (str_starts_with($raw, '+')) {
            // Preserve explicit international country code, without the +.
            if (str_starts_with($digits, '0')) {
                throw ValidationException::withMessages(['whatsapp' => ['Gunakan kode negara valid setelah +.']]);
            }
        } elseif (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '62'.$digits;
        }
        if (! preg_match('/^[1-9][0-9]{7,14}$/', $digits)) {
            throw ValidationException::withMessages(['whatsapp' => ['Nomor WhatsApp harus 8–15 digit internasional yang valid.']]);
        }
        return $digits;
    }

    private function intentHash(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function assertSameCreate(object $row, string $hash): void
    {
        if (! hash_equals((string) $row->create_payload_hash, $hash)) {
            throw ValidationException::withMessages(['client_create_key' => ['Idempotency key digunakan pada data supplier berbeda. Buat draft supplier baru.']]);
        }
    }

    private function duplicateName(): never
    {
        throw ValidationException::withMessages(['name' => ['Nama supplier sudah terdaftar pada master global. Gunakan supplier yang tersedia.']]);
    }

    private function assertNameAvailable(string $outletId, string $nameKey, string $exceptId): void
    {
        if (DB::table('fnb_os_suppliers')->where('name_key', $nameKey)
            ->where('id', '!=', $exceptId)->exists()) {
            $this->duplicateName();
        }
    }

    private function checkVersion(object $row, int $lockVersion): void
    {
        if ((int) $row->lock_version !== $lockVersion) {
            throw ValidationException::withMessages(['lock_version' => ['Supplier telah berubah. Muat ulang sebelum menyimpan.']]);
        }
    }

    private function lockSupplier(string $id, string $outletId): object
    {
        $row = DB::table('fnb_os_suppliers')->where('id', $id)
            ->lockForUpdate()->first();
        abort_unless($row, 404, 'Supplier tidak ditemukan.');
        return $row;
    }

    private function findOrFail(string $id, string $outletId): object
    {
        $row = DB::table('fnb_os_suppliers')->where('id', $id)
            ->first();
        abort_unless($row, 404, 'Supplier tidak ditemukan.');
        return $row;
    }

    private function recordEvent(string $supplierId, string $code, ?User $actor, ?array $before, ?array $after): void
    {
        DB::table('fnb_os_supplier_events')->insert([
            'id' => (string) Str::ulid(), 'supplier_id' => $supplierId,
            'actor_user_id' => $actor?->id, 'event_code' => $code,
            'before_snapshot' => $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'after_snapshot' => $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function auditSnapshot(array $values, bool $active): array
    {
        return [
            'name' => $values['name'], 'address_or_notes' => $values['address_or_notes'] ?? null,
            'pic_name' => $values['pic_name'],
            'whatsapp_digits' => $values['whatsapp_digits'],
            'email' => $values['email'] ?? null, 'is_active' => $active,
        ];
    }

    private function serialize(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'name' => (string) $row->name,
            'address_or_notes' => $row->address_or_notes,
            'pic_name' => (string) $row->pic_name,
            'whatsapp' => (string) $row->whatsapp_raw,
            'whatsapp_digits' => (string) $row->whatsapp_digits,
            'email' => $row->email,
            'is_active' => (bool) $row->is_active,
            'lock_version' => (int) $row->lock_version,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
            'deactivated_at' => $row->deactivated_at,
        ];
    }

    private function nullableTrim(mixed $value): ?string
    {
        $normalized = trim((string) ($value ?? ''));
        return $normalized === '' ? null : $normalized;
    }
}
