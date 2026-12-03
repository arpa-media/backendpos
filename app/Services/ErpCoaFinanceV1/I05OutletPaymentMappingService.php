<?php

namespace App\Services\ErpCoaFinanceV1;

use App\Services\ErpV11\I05OutletPaymentScope;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Shadow canonical mapping; intentionally not consumed by posting/settlement yet. */
final class I05OutletPaymentMappingService
{
    public const ALIASES = [
        'BKJB' => ['OUT01' => 'CFT', 'OUT02' => 'KJN', 'OUT03' => 'SWJ', 'OUT04' => 'MDC',
            'OUT05' => 'BGN', 'OUT06' => 'FEB', 'OUT07' => 'DPN', 'OUT08' => 'IJN',
            'OUT09' => 'KPD', 'OUT10' => 'MOG', 'OUT11' => 'SMR', 'OUT12' => 'SHT', 'OUT13' => 'SKN'],
        'MDMF' => ['OUT01' => 'TNS', 'OUT02' => 'KTA', 'OUT03' => 'FIA', 'OUT04' => 'BJ',
            'OUT05' => 'BD', 'OUT06' => 'MCP', 'OUT07' => 'MTS', 'OUT08' => 'BGE', 'OUT09' => 'BJB'],
        'APB' => [], // Finance must explicitly assign APB's independent OUT aliases.
    ];
    public const PAYMENT_ROLES = [
        'PAYMENT_RECEIVABLE', 'PAYMENT_SETTLEMENT', 'PAYMENT_BANK',
        'PAYMENT_MDR_EXPENSE', 'PAYMENT_ADMIN_FEE',
    ];
    public const ALIAS_TABLE = 'finance_v1_i05_outlet_aliases';
    public const MAP_TABLE = 'finance_v1_i05_payment_coa_mappings';
    public const AUDIT_TABLE = 'finance_v1_i05_mapping_audits';

    public function readiness(string $company): string
    {
        foreach (['finance_companies', 'outlets', 'payment_methods', 'outlet_payment_method',
            'finance_outlet_company_mappings', I03CanonicalCoaService::MASTER,
            self::ALIAS_TABLE, self::MAP_TABLE, self::AUDIT_TABLE] as $table) {
            if (! Schema::hasTable($table)) return 'MIGRATION_REQUIRED';
        }
        if (! DB::table('finance_companies')->where('code', $company)->where('is_active', true)->exists()) {
            return 'COMPANY_INACTIVE';
        }
        $total = DB::table(I03CanonicalCoaService::MASTER)->where('company_code', $company)->count();
        if ($total === 0) return 'IMPORT_REQUIRED';
        if ($total !== I03CanonicalCoaService::EXPECTED[$company]) return 'DATA_INTEGRITY_BLOCKED';
        $postable = DB::table(I03CanonicalCoaService::MASTER)->where('company_code', $company)
            ->where('is_postable', true)->where('is_header', false)->where('is_active', true)->count();
        if ($postable !== $total - 113) return 'DATA_INTEGRITY_BLOCKED';
        $invalid = DB::table(I03CanonicalCoaService::MASTER)->where('company_code', $company)
            ->where(function ($q): void {
                $q->where('workbook_sha256', '<>', I03CanonicalCoaService::WORKBOOK_SHA256)
                  ->orWhere(function ($inner): void {
                      $inner->where('is_header', true)->where('is_postable', true);
                  });
            })->exists();
        return $invalid ? 'DATA_INTEGRITY_BLOCKED' : 'READY';
    }

    public function assertReady(string $company): void
    {
        $status = $this->readiness($company);
        if ($status !== 'READY') {
            throw ValidationException::withMessages(['setup' => ["Canonical I05 {$company}: {$status}; jalankan I03 VERIFY terlebih dahulu."]]);
        }
    }

    /** @return array<int, string> Authorization is independent of the chosen company_code query param. */
    public function allowedOutlets(Request $request, string $company): array
    {
        $scope = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        $corporate = (bool) $request->attributes->get('outlet_scope_can_adjust', false)
            && ! OutletScope::isLocked($request);
        $query = DB::table('finance_outlet_company_mappings as f')
            ->join('outlets as o', 'o.id', '=', 'f.outlet_id')
            ->where('f.company_code', $company)->where('f.is_active', true)->where('o.is_active', true);
        $ids = array_values(array_filter(array_map('strval', $scope['outlet_ids'] ?? [])));
        if (! $corporate) {
            if ($ids === []) abort(403, 'Anda tidak memiliki scope outlet Finance.');
            $query->whereIn('f.outlet_id', $ids);
        }
        $allowed = $query->pluck('f.outlet_id')->map(static fn ($id) => (string) $id)->all();
        if ($allowed === []) abort(403, 'PT/outlet di luar akses Finance Anda.');
        return $allowed;
    }

    public function requireOutlet(string $company, string $outlet, array $allowed): void
    {
        if (! in_array($outlet, $allowed, true)
            || ! DB::table('finance_outlet_company_mappings')
                ->where('company_code', $company)->where('outlet_id', $outlet)
                ->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['outlet_id' => ['Outlet tidak aktif atau di luar PT dan scope pengguna.']]);
        }
    }

    public function catalogs(string $company, array $allowed): array
    {
        $status = $this->readiness($company);
        $base = [
            'company_code' => $company, 'read_only_posting' => true,
            'combined_report_policy' => 'BKJB_MDMF_ONLY_APB_SEPARATE',
            'status' => $status, 'roles' => self::PAYMENT_ROLES,
            'alias_options' => collect(self::ALIASES[$company])->map(fn ($short, $code) => [
                'company_outlet_code' => $code, 'outlet_short_code' => $short,
            ])->values()->all(),
            'outlets' => [], 'payment_methods' => [], 'aliases' => [],
            'coas' => [], 'mappings' => [],
        ];
        if ($status !== 'READY') return $base;
        $base['outlets'] = DB::table('outlets')->whereIn('id', $allowed)->orderBy('name')->get(['id', 'name'])->all();
        $base['payment_methods'] = I05OutletPaymentScope::forOutlets($allowed)
            ->orderBy('opm.outlet_id')->orderBy('pm.name')->get([
                'opm.outlet_id', 'pm.id', 'pm.name', 'pm.type',
            ])->all();
        $base['aliases'] = DB::table(self::ALIAS_TABLE)->where('company_code', $company)
            ->whereIn('outlet_id', $allowed)->orderBy('company_outlet_code')->get([
                'id', 'outlet_id', 'company_outlet_code', 'outlet_short_code', 'is_active', 'updated_at',
            ])->all();
        $base['coas'] = DB::table(I03CanonicalCoaService::MASTER)
            ->where('company_code', $company)->where('workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256)
            ->where('is_active', true)->where('is_header', false)->where('is_postable', true)
            ->orderBy('code')->get(['id', 'code', 'name', 'account_type'])->all();
        $base['mappings'] = DB::table(self::MAP_TABLE.' as m')
            ->join(I03CanonicalCoaService::MASTER.' as c', 'c.id', '=', 'm.canonical_coa_id')
            ->where('m.company_code', $company)->whereIn('m.outlet_id', $allowed)
            ->orderBy('m.outlet_id')->orderBy('m.payment_method_id')->orderBy('m.mapping_role')
            ->get(['m.id', 'm.outlet_id', 'm.payment_method_id', 'm.mapping_role', 'm.canonical_coa_id',
                'm.is_active', 'm.notes', 'm.updated_at', 'c.code as coa_code', 'c.name as coa_name'])->all();
        return $base;
    }

    public function upsertAlias(array $data, string $actor, array $allowed): array
    {
        $company = $data['company_code'];
        $outlet = $data['outlet_id'];
        $code = strtoupper(trim($data['company_outlet_code']));
        $short = strtoupper(trim($data['outlet_short_code']));
        $this->assertReady($company);
        $this->requireOutlet($company, $outlet, $allowed);
        $expected = self::ALIASES[$company];
        if ($company !== 'APB' && ($expected[$code] ?? null) !== $short) {
            throw ValidationException::withMessages(['company_outlet_code' => ['Pasangan kode OUT dan alias PT tidak sesuai daftar yang disetujui.']]);
        }
        if ($company === 'APB' && (! preg_match('/^OUT[0-9]{2}$/', $code)
            || ! preg_match('/^[A-Z0-9]{2,12}$/', $short))) {
            throw ValidationException::withMessages(['company_outlet_code' => ['APB memerlukan pasangan kode OUTxx dan alias unik yang disetujui Finance.']]);
        }
        // Every OUTxx must actually occur as a postable settlement detail in this PT's I03 master.
        $exists = DB::table(I03CanonicalCoaService::MASTER)
            ->where('company_code', $company)->where('is_postable', true)
            ->where('name', 'like', 'Settlement QRIS '.$code)->exists();
        if (! $exists) {
            throw ValidationException::withMessages(['company_outlet_code' => ['Kode outlet tidak ada pada akun settlement detail canonical PT ini.']]);
        }
        return DB::transaction(function () use ($company, $outlet, $code, $short, $actor): array {
            $duplicate = DB::table(self::ALIAS_TABLE)
                ->where('company_code', $company)
                ->where(fn ($q) => $q->where('company_outlet_code', $code)->orWhere('outlet_short_code', $short))
                ->where('outlet_id', '<>', $outlet)->exists();
            if ($duplicate) throw ValidationException::withMessages(['company_outlet_code' => ['Kode OUT atau alias sudah digunakan outlet lain.']]);
            $old = DB::table(self::ALIAS_TABLE)->where('outlet_id', $outlet)->lockForUpdate()->first();
            if ($old && (string) $old->company_code !== $company) {
                throw ValidationException::withMessages(['outlet_id' => ['Alias outlet sudah terikat PT lain; tidak dapat dipindah otomatis.']]);
            }
            if ($old && ((string) $old->company_outlet_code !== $code || (string) $old->outlet_short_code !== $short)
                && DB::table(self::MAP_TABLE)->where('outlet_id', $outlet)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['outlet_id' => ['Alias sudah dipakai mapping pembayaran aktif. Nonaktifkan/review mapping sebelum mengubah alias.']]);
            }
            if ($old && $old->company_outlet_code === $code && $old->outlet_short_code === $short && (bool) $old->is_active) {
                return ['status' => 'UNCHANGED', 'id' => $old->id];
            }
            $id = $old?->id ?? (string) Str::ulid();
            $record = ['company_code' => $company, 'outlet_id' => $outlet,
                'company_outlet_code' => $code, 'outlet_short_code' => $short,
                'is_active' => true, 'updated_by_user_id' => $actor, 'updated_at' => now()];
            if ($old) DB::table(self::ALIAS_TABLE)->where('id', $id)->update($record);
            else DB::table(self::ALIAS_TABLE)->insert([...$record, 'id' => $id, 'created_at' => now()]);
            $this->audit('ALIAS', $id, $old ? 'UPDATED' : 'CREATED', $old, $record, $actor);
            return ['status' => $old ? 'UPDATED' : 'CREATED', 'id' => $id];
        }, 3);
    }

    public static function mappingKey(string $company, string $outlet, string $payment, string $role): string
    {
        return hash('sha256', implode('|', [$company, $outlet, $payment, $role]));
    }

    public function upsertMapping(array $data, string $actor, array $allowed): array
    {
        $company = $data['company_code'];
        $outlet = $data['outlet_id'];
        $payment = $data['payment_method_id'];
        $role = $data['mapping_role'];
        $active = (bool) ($data['is_active'] ?? true);
        $this->assertReady($company);
        $this->requireOutlet($company, $outlet, $allowed);
        if (! I05OutletPaymentScope::existsForOutlet($outlet, $payment)) {
            throw ValidationException::withMessages(['payment_method_id' => ['Payment method tidak aktif untuk outlet ini.']]);
        }
        $alias = DB::table(self::ALIAS_TABLE)->where('outlet_id', $outlet)
            ->where('company_code', $company)->where('is_active', true)->first();
        if (! $alias) throw ValidationException::withMessages(['outlet_id' => ['Tentukan dan simpan alias outlet canonical terlebih dahulu.']]);
        $coa = DB::table(I03CanonicalCoaService::MASTER)->where('id', $data['canonical_coa_id'])
            ->where('company_code', $company)->where('workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256)
            ->where('is_active', true)->where('is_header', false)->where('is_postable', true)->first();
        if (! $coa) throw ValidationException::withMessages(['canonical_coa_id' => ['Hanya akun detail postable aktif milik PT terpilih yang diizinkan.']]);
        $method = DB::table('payment_methods')->where('id', $payment)->first(['name', 'type']);
        $this->validateAccountRole($role, (string) $coa->code, (string) $coa->name, (string) $alias->company_outlet_code, $method);
        $key = self::mappingKey($company, $outlet, $payment, $role);
        $notes = trim((string) ($data['notes'] ?? ''));
        return DB::transaction(function () use ($key, $company, $outlet, $payment, $role, $coa, $active, $notes, $actor): array {
            $old = DB::table(self::MAP_TABLE)->where('mapping_key', $key)->lockForUpdate()->first();
            if ($old && (string) $old->canonical_coa_id === (string) $coa->id
                && (bool) $old->is_active === $active && (string) ($old->notes ?? '') === $notes) {
                return ['status' => 'UNCHANGED', 'id' => $old->id, 'coa_code' => $coa->code];
            }
            $id = $old?->id ?? (string) Str::ulid();
            $record = ['company_code' => $company, 'outlet_id' => $outlet,
                'payment_method_id' => $payment, 'mapping_role' => $role,
                'canonical_coa_id' => $coa->id, 'is_active' => $active,
                'notes' => $notes ?: null, 'updated_by_user_id' => $actor, 'updated_at' => now()];
            if ($old) DB::table(self::MAP_TABLE)->where('id', $id)->update($record);
            else DB::table(self::MAP_TABLE)->insert([...$record, 'id' => $id,
                'mapping_key' => $key, 'created_at' => now()]);
            $this->audit('PAYMENT', $id, $old ? 'UPDATED' : 'CREATED', $old, $record, $actor);
            return ['status' => $old ? 'UPDATED' : 'CREATED', 'id' => $id, 'coa_code' => $coa->code];
        }, 3);
    }

    public function validateAccountRole(string $role, string $code, string $name, string $outCode, ?object $method): void
    {
        $methodName = strtolower((string) ($method?->name ?? ''));
        $type = strtoupper((string) ($method?->type ?? ''));
        $valid = match ($role) {
            'PAYMENT_RECEIVABLE' => $code === '1040101' && $name === 'Piutang Usaha IDR',
            'PAYMENT_SETTLEMENT' => $type !== 'CASH' && str_ends_with($name, ' '.$outCode)
                && (bool) preg_match('/^Settlement (QRIS|GoPay|ShopeePay|GrabPay|EDC) OUT[0-9]{2}$/i', $name)
                && $this->settlementMatchesMethod($name, $type, $methodName),
            'PAYMENT_BANK' => (bool) preg_match('/^102[0-9]{4,}$/', $code),
            'PAYMENT_MDR_EXPENSE' => $type !== 'CASH' && str_starts_with($code, '60303')
                && str_starts_with($name, 'Biaya '),
            'PAYMENT_ADMIN_FEE' => str_starts_with($code, '90102') && str_starts_with($name, 'Biaya Administrasi Bank'),
            default => false,
        };
        if (! $valid) throw ValidationException::withMessages([
            'canonical_coa_id' => ['Jenis akun canonical tidak sesuai peran mapping, tipe payment, atau kode outlet.'],
        ]);
    }

    private function settlementMatchesMethod(string $coaName, string $type, string $methodName): bool
    {
        if (str_starts_with($coaName, 'Settlement QRIS ')) return $type === 'QRIS' || str_contains($methodName, 'qris');
        if (str_starts_with($coaName, 'Settlement EDC ')) return in_array($type, ['CARD', 'EDC'], true) || str_contains($methodName, 'edc');
        foreach (['gopay' => 'GoPay', 'shopeepay' => 'ShopeePay', 'grabpay' => 'GrabPay'] as $needle => $wallet) {
            if (str_starts_with($coaName, 'Settlement '.$wallet.' ')) return str_contains($methodName, $needle);
        }
        return false;
    }

    private function audit(string $entity, string $id, string $action, ?object $before, array $after, string $actor): void
    {
        DB::table(self::AUDIT_TABLE)->insert(['id' => (string) Str::ulid(), 'entity' => $entity,
            'entity_id' => $id, 'action' => $action,
            'before_value' => $before ? json_encode((array) $before, JSON_UNESCAPED_UNICODE) : null,
            'after_value' => json_encode($after, JSON_UNESCAPED_UNICODE),
            'actor_user_id' => $actor, 'created_at' => now()]);
    }
}
