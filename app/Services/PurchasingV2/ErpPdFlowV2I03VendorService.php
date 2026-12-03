<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\PurchasingV2\ErpPdFlowV2I03Vendor as Vendor;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Global vendor master. No company_code, outlet_id, PR state or GL writes. */
final class ErpPdFlowV2I03VendorService
{
    public function index(string $search, string $status, int $perPage): array
    {
        $query = Vendor::query();
        if ($status === 'active') $query->where('is_active', true);
        if ($status === 'inactive') $query->where('is_active', false);
        if ($search !== '') {
            $needle = '%'.addcslashes($search, '%_\\').'%';
            $query->where(static function ($q) use ($needle): void {
                $q->where('name', 'like', $needle)
                    ->orWhere('pic_name', 'like', $needle)
                    ->orWhere('email', 'like', $needle)
                    ->orWhere('notes', 'like', $needle);
            });
        }
        $page = $query->orderBy('name')->orderBy('id')->paginate($perPage);
        return [
            'items' => $page->getCollection()->map(fn (Vendor $row) => $this->publicRow($row))->values()->all(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'scope' => 'GLOBAL_ALL_PT',
        ];
    }

    public function show(string $id): array
    {
        $row = Vendor::query()->whereKey($id)->firstOrFail();
        return $this->publicRow($row);
    }

    public function store(User $actor, array $input): array
    {
        return $this->uniqueGuard(function () use ($actor, $input): array {
            return DB::transaction(function () use ($actor, $input): array {
                $fields = $this->inputFields($input, null);
                $key = self::vendorKey((string)$fields['name']);
                if (DB::table('pd_v2_vendors')->where('vendor_key', $key)->exists()) {
                    throw new ConflictHttpException('Vendor dengan nama setara sudah terdaftar. Pilih vendor existing.');
                }
                $id = (string)Str::ulid();
                $now = now();
                $data = array_merge($fields, [
                    'id' => $id, 'vendor_key' => $key, 'is_active' => true,
                    'version' => 1, 'created_by_user_id' => (string)$actor->getKey(),
                    'updated_by_user_id' => (string)$actor->getKey(),
                    'archived_at' => null, 'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('pd_v2_vendors')->insert($data);
                $record = Vendor::query()->whereKey($id)->firstOrFail();
                $after = $this->publicRow($record);
                $this->event($id, 'CREATED', null, 1, null, $after, $actor);
                return $after;
            }, 3);
        });
    }

    public function update(User $actor, string $id, array $input, int $expectedVersion): array
    {
        return $this->uniqueGuard(function () use ($actor, $id, $input, $expectedVersion): array {
            return DB::transaction(function () use ($actor, $id, $input, $expectedVersion): array {
                $row = DB::table('pd_v2_vendors')->where('id', $id)->lockForUpdate()->first();
                if (!$row) abort(404, 'Vendor tidak ditemukan.');
                if ((int)$row->version !== $expectedVersion) {
                    throw new ConflictHttpException('Vendor telah diubah pengguna lain. Muat ulang sebelum menyimpan.');
                }
                $before = $this->publicRow($row);
                $fields = $this->inputFields($input, $row);
                if (array_key_exists('name', $fields)) {
                    $fields['vendor_key'] = self::vendorKey((string)$fields['name']);
                    if (DB::table('pd_v2_vendors')->where('vendor_key', $fields['vendor_key'])
                        ->where('id', '!=', $id)->exists()) {
                        throw new ConflictHttpException('Nama vendor sudah digunakan vendor lain.');
                    }
                }
                if ($fields === []) return $before;
                $version = (int)$row->version + 1;
                DB::table('pd_v2_vendors')->where('id', $id)->update(array_merge($fields, [
                    'version' => $version, 'updated_by_user_id' => (string)$actor->getKey(),
                    'updated_at' => now(),
                ]));
                $after = $this->publicRow(Vendor::query()->whereKey($id)->firstOrFail());
                $this->event($id, 'UPDATED', (int)$row->version, $version, $before, $after, $actor);
                return $after;
            }, 3);
        });
    }

    public function archive(User $actor, string $id, int $expectedVersion): array
    {
        return $this->uniqueGuard(function () use ($actor, $id, $expectedVersion): array {
            return DB::transaction(function () use ($actor, $id, $expectedVersion): array {
                $row = DB::table('pd_v2_vendors')->where('id', $id)->lockForUpdate()->first();
                if (!$row) abort(404, 'Vendor tidak ditemukan.');
                if ((int)$row->version !== $expectedVersion) {
                    throw new ConflictHttpException('Versi vendor berubah. Muat ulang sebelum mengarsipkan.');
                }
                $before = $this->publicRow($row);
                if (!(bool)$row->is_active) return $before;
                $version = (int)$row->version + 1;
                DB::table('pd_v2_vendors')->where('id', $id)->update([
                    'is_active' => false, 'archived_at' => now(), 'version' => $version,
                    'updated_by_user_id' => (string)$actor->getKey(), 'updated_at' => now(),
                ]);
                $after = $this->publicRow(Vendor::query()->whereKey($id)->firstOrFail());
                $this->event($id, 'ARCHIVED', (int)$row->version, $version, $before, $after, $actor);
                return $after;
            }, 3);
        });
    }

    public function restore(User $actor, string $id, int $expectedVersion): array
    {
        return $this->uniqueGuard(function () use ($actor, $id, $expectedVersion): array {
            return DB::transaction(function () use ($actor, $id, $expectedVersion): array {
                $row = DB::table('pd_v2_vendors')->where('id', $id)->lockForUpdate()->first();
                if (!$row) abort(404, 'Vendor tidak ditemukan.');
                if ((int)$row->version !== $expectedVersion) {
                    throw new ConflictHttpException('Versi vendor berubah. Muat ulang sebelum aktivasi.');
                }
                $before = $this->publicRow($row);
                if ((bool)$row->is_active) return $before;
                $version = (int)$row->version + 1;
                DB::table('pd_v2_vendors')->where('id', $id)->update([
                    'is_active' => true, 'archived_at' => null, 'version' => $version,
                    'updated_by_user_id' => (string)$actor->getKey(), 'updated_at' => now(),
                ]);
                $after = $this->publicRow(Vendor::query()->whereKey($id)->firstOrFail());
                $this->event($id, 'RESTORED', (int)$row->version, $version, $before, $after, $actor);
                return $after;
            }, 3);
        });
    }

    private function inputFields(array $input, ?object $old): array
    {
        $fields = [];
        $map = [
            'name' => 180, 'address' => 4000, 'pic_name' => 120, 'whatsapp' => 32,
            'email' => 190, 'notes' => 2000, 'bank_name' => 120, 'bank_account_holder' => 180,
        ];
        foreach ($map as $field => $max) {
            if (!array_key_exists($field, $input)) continue;
            $value = trim((string)($input[$field] ?? ''));
            if (mb_strlen($value) > $max) {
                throw ValidationException::withMessages([$field => 'Panjang input melebihi batas.']);
            }
            $fields[$field] = $value === '' ? null : $value;
        }
        if ($old === null && empty($fields['name'])) {
            throw ValidationException::withMessages(['name' => 'Nama vendor wajib diisi.']);
        }
        if (array_key_exists('name', $fields) && ($fields['name'] === null || mb_strlen($fields['name']) < 2)) {
            throw ValidationException::withMessages(['name' => 'Nama vendor minimal 2 karakter.']);
        }
        if (!empty($fields['email']) && !filter_var($fields['email'], FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['email' => 'Email vendor tidak valid.']);
        }
        if (!empty($fields['whatsapp'])) {
            $digits = preg_replace('/\D/', '', $fields['whatsapp']);
            if (strlen($digits) < 8 || strlen($digits) > 18) {
                throw ValidationException::withMessages(['whatsapp' => 'Nomor WA harus 8–18 digit.']);
            }
        }

        // ERP_RA_V1_I04_VENDOR_NPWP_FIELDS: no plaintext NPWP in DB, API or audit.
        $clearNpwp = (bool)($input['clear_npwp'] ?? false);
        $inputNpwp = trim((string)($input['npwp_number'] ?? ''));
        if ($clearNpwp && $inputNpwp !== '') {
            throw ValidationException::withMessages(['npwp_pin' => 'Hapus dan ubah NPWP tidak dapat digabung.']);
        }
        if ($clearNpwp) {
            $fields['npwp_ciphertext'] = null;
            $fields['npwp_last4'] = null;
        } elseif ($inputNpwp !== '') {
            if (!preg_match('/^[0-9.\-\s]+$/', $inputNpwp)) {
                throw ValidationException::withMessages(['npwp_pin' => 'NPWP hanya boleh berisi angka, titik, spasi, atau tanda hubung.']);
            }
            $digits = preg_replace('/\D/', '', $inputNpwp);
            if (!in_array(strlen($digits), [15, 16], true)) {
                throw ValidationException::withMessages(['npwp_pin' => 'NPWP harus 15 atau 16 digit.']);
            }
            if ((string)config('app.key') === '') throw new \RuntimeException('APP_KEY diperlukan untuk NPWP terenkripsi.');
            $fields['npwp_ciphertext'] = Crypt::encryptString($digits);
            $fields['npwp_last4'] = substr($digits, -4);
        }

        $clear = (bool)($input['clear_bank_account'] ?? false);
        $provided = trim((string)($input['bank_account_number'] ?? ''));
        if ($clear && $provided !== '') {
            throw ValidationException::withMessages(['bank_account_number' => 'Hapus dan ganti rekening tidak dapat digabung.']);
        }
        if ($clear) {
            $fields['bank_account_ciphertext'] = null;
            $fields['bank_account_last4'] = null;
            $fields['bank_account_fingerprint'] = null;
        } elseif ($provided !== '') {
            if (!preg_match('/^[0-9\s\-]+$/', $provided)) {
                throw ValidationException::withMessages(['bank_account_number' => 'Rekening hanya boleh berisi angka, spasi, atau tanda hubung.']);
            }
            $number = preg_replace('/\D/', '', $provided);
            if (strlen($number) < 6 || strlen($number) > 34) {
                throw ValidationException::withMessages(['bank_account_number' => 'Panjang rekening harus 6–34 digit.']);
            }
            $bank = trim((string)($fields['bank_name'] ?? $old?->bank_name ?? ''));
            if ($bank === '') {
                throw ValidationException::withMessages(['bank_name' => 'Bank wajib diisi apabila nomor rekening diinput.']);
            }
            $appKey = (string)config('app.key');
            if ($appKey === '') throw new \RuntimeException('APP_KEY belum dikonfigurasi untuk enkripsi rekening.');
            $fields['bank_account_ciphertext'] = Crypt::encryptString($number);
            $fields['bank_account_last4'] = substr($number, -4);
            $fields['bank_account_fingerprint'] = hash_hmac('sha256', Str::lower($bank).'|'.$number, $appKey);
        } elseif ($old !== null && !empty($old->bank_account_ciphertext)
            && array_key_exists('bank_name', $fields)
            && Str::lower((string)$fields['bank_name']) !== Str::lower((string)$old->bank_name)) {
            throw ValidationException::withMessages(['bank_account_number' => 'Ganti bank memerlukan input ulang nomor rekening.']);
        }

        return $fields;
    }

    private static function vendorKey(string $name): string
    {
        $normalized = preg_replace('/[^\pL\pN]+/u', '', Str::lower(trim($name)));
        if ($normalized === '' || $normalized === null) {
            throw ValidationException::withMessages(['name' => 'Nama vendor tidak valid.']);
        }
        return hash('sha256', $normalized);
    }

    /** Explicit allowlist: never serialize encrypted account, fingerprint or vendor key. */
    private function publicRow(object $row): array
    {
        $last = trim((string)($row->bank_account_last4 ?? ''));
        $npwpLast4 = trim((string)($row->npwp_last4 ?? ''));
        return [
            'id' => (string)$row->id, 'name' => (string)$row->name,
            'notes' => $row->notes ?? null,
            'npwp_masked' => $npwpLast4 !== '' ? '••••'.$npwpLast4 : null,
            'has_npwp' => $npwpLast4 !== '',
            'address' => $row->address, 'pic_name' => $row->pic_name,
            'whatsapp' => $row->whatsapp, 'email' => $row->email,
            'bank_name' => $row->bank_name, 'bank_account_holder' => $row->bank_account_holder,
            'bank_account_masked' => $last !== '' ? '••••'.$last : null,
            'has_bank_account' => $last !== '',
            'is_active' => (bool)$row->is_active, 'version' => (int)$row->version,
            'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
        ];
    }

    private function event(string $id, string $type, ?int $from, int $to,
        ?array $before, array $after, User $actor): void
    {
        DB::table('pd_v2_vendor_events')->insert([
            'id' => (string)Str::ulid(), 'vendor_id' => $id, 'event_type' => $type,
            'from_version' => $from, 'to_version' => $to,
            'before_safe' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_safe' => json_encode($after, JSON_THROW_ON_ERROR),
            'actor_user_id' => (string)$actor->getKey(), 'created_at' => now(),
        ]);
    }

    private function uniqueGuard(callable $run): array
    {
        try { return $run(); }
        catch (QueryException $e) {
            if (in_array((string)$e->getCode(), ['23000', '23505'], true)) {
                throw new ConflictHttpException('Nama atau rekening vendor sudah dipakai. Periksa vendor existing.');
            }
            throw $e;
        }
    }
}
