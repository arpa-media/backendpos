<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Services\ErpRaV1\I12I13FinanceAuthority;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** F01: constrained V11 master edit. No GP/GL, legacy COA, or permission writes. */
final class FinanceF01V11CoaEditService
{
    private const MASTER = 'finance_v11_company_coas';
    private const AUDIT = 'finance_f01_v11_coa_edit_audits';
    private const MAP_REFS = [
        ['finance_v11_coa_mappings', 'coa_id'],
        ['finance_pd_v2_policy_b_maps', 'v11_coa_id'],
        ['finance_v11_i10_coa_gl_bridges', 'v11_coa_id'],
        ['finance_v11_i13_payroll_maps', 'v11_coa_id'],
        ['finance_v11_i14_account_maps', 'v11_coa_id'],
        ['finance_v11_i15_account_maps', 'v11_coa_id'],
        ['finance_v11_i16_maps', 'v11_coa_id'],
        ['finance_v11_i17_maps', 'v11_coa_id'],
        ['finance_v11_i18_maps', 'v11_coa_id'],
    ];

    public function __construct(private readonly I12I13FinanceAuthority $rights) {}

    public function update(Request $request, string $id, array $data): array
    {
        $actor = $this->rights->actor($request, true);
        $company = (string) $data['company_code'];
        $this->assertScope($request, $company);
        if (!Schema::hasTable(self::MASTER) || !Schema::hasTable(self::AUDIT)) {
            throw ValidationException::withMessages(['setup' => ['Master/audit CoA F01 belum tersedia; jalankan migrasi F01.']]);
        }
        $code = strtoupper(trim((string) $data['code']));
        $name = trim((string) $data['name']);
        $type = (string) $data['account_type'];
        $normal = $data['normal_balance'] ?? null;

        return DB::transaction(function () use ($actor, $company, $id, $data, $code, $name, $type, $normal): array {
            $query = DB::table(self::MASTER)->where('id', $id)->where('company_code', $company);
            $old = (clone $query)->lockForUpdate()->first();
            if (!$old || !(bool) $old->is_active) {
                throw ValidationException::withMessages(['account' => ['Akun CoA tidak ditemukan atau tidak aktif dalam PT ini.']]);
            }
            foreach (['code' => 'expected_code', 'name' => 'expected_name',
                'account_type' => 'expected_account_type', 'normal_balance' => 'expected_normal_balance'] as $column => $expected) {
                if (($old->{$column} ?? null) !== ($data[$expected] ?? null)) {
                    throw ValidationException::withMessages(['account' => ['Data CoA sudah berubah. Tutup modal dan muat ulang.']]);
                }
            }
            if ((bool) $old->is_postable && !(bool) $old->is_header && $normal === null) {
                throw ValidationException::withMessages(['normal_balance' => ['Akun transaksi wajib memiliki saldo normal Debit/Kredit.']]);
            }
            if ($code !== (string) $old->code && DB::table(self::MASTER)
                ->where('company_code', $company)->where('code', $code)->where('id', '<>', $id)->exists()) {
                throw ValidationException::withMessages(['code' => ['Kode akun sudah digunakan pada PT ini.']]);
            }
            $classificationChanged = $type !== (string) $old->account_type || $normal !== ($old->normal_balance ?? null);
            if ($classificationChanged) {
                if ($this->hasExistingLedgerOrMapping($company, $id)) {
                    throw ValidationException::withMessages(['account_type' => ['Akun sudah digunakan jurnal/mapping. Perubahan kategori atau saldo normal memerlukan peninjauan mapping dan histori terlebih dahulu.']]);
                }
                $this->assertHierarchy($company, $id, $old->parent_account_id, $type);
            }

            $changes = [];
            foreach (['code' => $code, 'name' => $name, 'account_type' => $type, 'normal_balance' => $normal] as $field => $value) {
                if (($old->{$field} ?? null) !== $value) $changes[] = $field;
            }
            if (!$changes) return ['status' => 'UNCHANGED', 'database_writes' => 0, 'gl_posted' => false];

            $now = now();
            (clone $query)->update([
                'code' => $code, 'name' => $name, 'account_type' => $type,
                'normal_balance' => $normal, 'updated_at' => $now,
            ]);
            DB::table(self::AUDIT)->insert([
                'id' => (string) Str::ulid(), 'company_code' => $company, 'company_coa_id' => $id,
                'old_code' => (string) $old->code, 'new_code' => $code,
                'old_name' => (string) $old->name, 'new_name' => $name,
                'old_account_type' => (string) $old->account_type, 'new_account_type' => $type,
                'old_normal_balance' => $old->normal_balance,
                'new_normal_balance' => $normal,
                'changed_fields' => implode(',', $changes),
                'actor_user_id' => (string) $actor->getKey(), 'created_at' => $now,
            ]);
            return ['status' => 'UPDATED', 'changed_fields' => $changes,
                'company_code' => $company, 'company_coa_id' => $id,
                'database_writes' => 2, 'gl_posted' => false];
        }, 3);
    }

    private function assertScope(Request $request, string $company): void
    {
        if (!DB::table('finance_companies')->where('code', $company)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['company_code' => ['PT tidak aktif.']]);
        }
        $scope = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        $corporate = (bool) $request->attributes->get('outlet_scope_can_adjust', false)
            && !OutletScope::isLocked($request);
        if ($corporate) return;
        $allowed = array_values(array_filter(array_map('strval', $scope['outlet_ids'] ?? [])));
        if (!$allowed || !Schema::hasTable('finance_outlet_company_mappings')
            || !DB::table('finance_outlet_company_mappings')->where('company_code', $company)
                ->where('is_active', true)->whereIn('outlet_id', $allowed)->exists()) {
            abort(403, 'PT di luar scope Access Matrix pengguna.');
        }
    }

    private function hasExistingLedgerOrMapping(string $company, string $id): bool
    {
        if (Schema::hasTable('finance_pt_journal_lines')
            && DB::table('finance_pt_journal_lines')->where('company_code', $company)->where('company_coa_id', $id)->exists()) return true;
        foreach (self::MAP_REFS as [$table, $column]) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)
                && DB::table($table)->where($column, $id)->exists()) return true;
        }
        return false;
    }

    private function assertHierarchy(string $company, string $id, ?string $parentId, string $type): void
    {
        if ($parentId !== null) {
            $parent = DB::table(self::MASTER)->where('id', $parentId)->where('company_code', $company)->first(['account_type']);
            if (!$parent || (string) $parent->account_type !== $type) {
                throw ValidationException::withMessages(['account_type' => ['Kategori harus sesuai induk akun dalam PT yang sama.']]);
            }
        }
        if (DB::table(self::MASTER)->where('company_code', $company)
            ->where('parent_account_id', $id)->where('account_type', '<>', $type)->exists()) {
            throw ValidationException::withMessages(['account_type' => ['Kategori induk harus sesuai dengan semua akun anak.']]);
        }
    }
}
