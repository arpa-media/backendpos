<?php

namespace App\Services\ErpV11;

use App\Services\Finance\FinanceF02MappingAccountRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class I09CompanyCoaMappingService
{
    public const PAYMENT_ROLES = ['PAYMENT_RECEIVABLE', 'PAYMENT_BANK', 'PAYMENT_MDR_EXPENSE', 'PAYMENT_ADMIN_FEE'];
    public const OUTLET_ROLES = ['OUTLET_CASH', 'OUTPUT_TAX', 'SALES_REVENUE', 'DISCOUNT', 'ROUNDING', 'STOCK_INVENTORY', 'STOCK_PAYABLE'];
    public const COMPANY_ROLES = ['GENERAL_BANK', 'GENERAL_EXPENSE', 'GENERAL_PAYABLE'];
    public const ROLES = [
        'PAYMENT_RECEIVABLE', 'PAYMENT_BANK', 'PAYMENT_MDR_EXPENSE', 'PAYMENT_ADMIN_FEE',
        'OUTLET_CASH', 'OUTPUT_TAX', 'SALES_REVENUE', 'DISCOUNT', 'ROUNDING',
        'STOCK_INVENTORY', 'STOCK_PAYABLE', 'GENERAL_BANK', 'GENERAL_EXPENSE', 'GENERAL_PAYABLE',
    ];

    public function assertReady(): void
    {
        foreach (['finance_v11_coa_mappings', 'finance_v11_company_coas', 'finance_outlet_company_mappings', 'payment_methods', 'outlet_payment_method'] as $table) {
            if (! Schema::hasTable($table)) {
                throw ValidationException::withMessages(['setup' => ["Missing {$table}. Apply I08/I09 migrations."]]);
            }
        }
    }

    public function validateScope(string $company, ?string $outlet, ?string $payment, string $role): void
    {
        $company = strtoupper(trim($company));
        if (! in_array($company, ['BKJB', 'MDMF', 'APB'], true)
            || ! DB::table('finance_companies')->where('code', $company)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['company_code' => ['PT tidak dikenal atau tidak aktif.']]);
        }
        if (! in_array($role, self::ROLES, true)) {
            throw ValidationException::withMessages(['mapping_type' => ['Jenis mapping tidak diizinkan.']]);
        }
        if (in_array($role, self::PAYMENT_ROLES, true) && (!$outlet || !$payment)) {
            throw ValidationException::withMessages(['payment_method_id' => ['Mapping payment wajib memilih outlet dan metode pembayaran.']]);
        }
        if (in_array($role, self::OUTLET_ROLES, true) && (!$outlet || $payment)) {
            throw ValidationException::withMessages(['outlet_id' => ['Mapping outlet wajib memilih outlet tanpa payment method.']]);
        }
        if (in_array($role, self::COMPANY_ROLES, true) && ($outlet || $payment)) {
            throw ValidationException::withMessages(['outlet_id' => ['Mapping umum PT tidak boleh memiliki outlet/payment method.']]);
        }
        if ($outlet) {
            $matched = DB::table('finance_outlet_company_mappings')
                ->where('outlet_id', $outlet)->where('company_code', $company)->where('is_active', true)->exists();
            if (! $matched || ! DB::table('outlets')->where('id', $outlet)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['outlet_id' => ['Outlet tidak aktif atau mapping PT Finance tidak sesuai.']]);
            }
        }
        if ($payment) {
            if (! $outlet || ! I05OutletPaymentScope::existsForOutlet($outlet, $payment)) {
                throw ValidationException::withMessages(['payment_method_id' => ['Metode pembayaran tidak aktif atau tidak tersedia pada outlet yang dipilih.']]);
            }
        }
    }

    public function upsert(array $data, ?string $actor): array
    {
        $this->assertReady();
        $company = strtoupper((string) $data['company_code']);
        $outlet = $data['outlet_id'] ?: null;
        $payment = $data['payment_method_id'] ?: null;
        $role = (string) $data['mapping_type'];
        $this->validateScope($company, $outlet, $payment, $role);
        $coa = DB::table('finance_v11_company_coas')->where('id', $data['coa_id'])
            ->where('company_code', $company)->where('is_active', true)->where('is_postable', true)
            ->where('is_header', false)->first(['id', 'code', 'name', 'account_type']);
        if (! $coa) {
            throw ValidationException::withMessages(['coa_id' => ['CoA tidak aktif, bukan detail postable, atau berasal dari PT lain.']]);
        }
        if (! FinanceF02MappingAccountRules::allows($role, (string) $coa->account_type, (string) $coa->name)) {
            throw ValidationException::withMessages(['coa_id' => [
                'Kategori akun V11 tidak sesuai fungsi mapping. Periksa Aset, Liabilitas, Pendapatan, atau Beban pada master CoA.',
            ]]);
        }
        $key = self::mappingKey($company, $outlet, $payment, $role);
        $notes = trim((string) ($data['notes'] ?? ''));
        $active = (bool) ($data['is_active'] ?? true);
        return DB::transaction(function () use ($key, $company, $outlet, $payment, $role, $coa, $notes, $active, $actor): array {
            $old = DB::table('finance_v11_coa_mappings')->where('mapping_key', $key)->lockForUpdate()->first();
            $record = [
                'company_code' => $company, 'outlet_id' => $outlet, 'payment_method_id' => $payment,
                'mapping_type' => $role, 'coa_id' => $coa->id, 'notes' => $notes ?: null,
                'is_active' => $active, 'updated_by_user_id' => $actor,
            ];
            if ($old && (string) $old->coa_id === (string) $coa->id
                && (bool) $old->is_active === $active && (string) ($old->notes ?? '') === $notes) {
                return ['status' => 'UNCHANGED', 'id' => (string) $old->id, 'coa_code' => (string) $coa->code];
            }
            $id = $old ? (string) $old->id : (string) Str::ulid();
            if ($old) {
                DB::table('finance_v11_coa_mappings')->where('id', $id)->update([...$record, 'updated_at' => now()]);
            } else {
                DB::table('finance_v11_coa_mappings')->insert([...$record, 'id' => $id, 'mapping_key' => $key, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('finance_v11_coa_mapping_audits')->insert([
                'id' => (string) Str::ulid(), 'mapping_id' => $id,
                'action' => $old ? 'UPDATED' : 'CREATED', 'actor_user_id' => $actor,
                'before_value' => $old ? json_encode((array) $old) : null,
                'after_value' => json_encode([...$record, 'coa_code' => $coa->code, 'mapping_key' => $key]),
                'created_at' => now(),
            ]);
            return ['status' => $old ? 'UPDATED' : 'CREATED', 'id' => $id, 'coa_code' => (string) $coa->code];
        }, 3);
    }

    public static function mappingKey(string $company, ?string $outlet, ?string $payment, string $role): string
    {
        return hash('sha256', implode('|', [strtoupper($company), $outlet ?: '_', $payment ?: '_', $role]));
    }
}
