<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Services\Finance\CompanyCoaAccountResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Company CoA (V11) is the sole user-facing account catalogue.
 * Reuses the existing Policy B template table; request ULIDs are NEVER required.
 * Posting, bank crosswalk approval, journal and historical PR are untouched.
 */
final class I12I13UnifiedCompanyMappingService
{
    private const MAP = 'finance_pd_v2_policy_b_maps';
    private const AUDIT = 'erp_ra_i12_i13_template_audits';
    private const COA_AUDIT = 'erp_ra_i12_i13_coa_name_audits';
    private const ROLES = ['AP_PO', 'PO_COST_OR_ASSET', 'BANK_CASH'];
    private const TYPES = [
        'AP_PO' => ['LIABILITY'],
        'PO_COST_OR_ASSET' => ['ASSET', 'EXPENSE', 'OTHER_EXPENSE', 'COGS'],
        'BANK_CASH' => ['ASSET'],
    ];

    public function __construct(
        private readonly I12I13FinanceAuthority $rights,
        private readonly CompanyCoaAccountResolver $coaResolver,
    ) {}

    private static function company(string $code): string
    {
        $company = strtoupper(trim($code));
        if (!in_array($company, ['BKJB', 'MDMF'], true)
            || !DB::table('finance_companies')->where('code', $company)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['company_code' => ['Perusahaan tidak tersedia untuk Finance TKJ.']]);
        }
        return $company;
    }

    private static function category(string $value): string
    {
        $code = strtoupper(trim($value));
        if (preg_match('/^[A-Z0-9_]{2,40}$/D', $code) !== 1) {
            throw ValidationException::withMessages(['category_code' => ['Kategori transaksi tidak valid.']]);
        }
        return $code;
    }

    private static function ready(bool $write): void
    {
        foreach (['finance_pd_v2_policy_b_maps', 'finance_v11_company_coas',
            'finance_treasury_accounts', 'finance_companies', 'pur_v2_requests', 'finance_general_postings'] as $table) {
            if (!Schema::hasTable($table)) {
                throw ValidationException::withMessages(['setup' => ['Master Finance belum tersedia: '.$table]]);
            }
        }
        if ($write && (!Schema::hasTable(self::AUDIT) || !Schema::hasTable(self::COA_AUDIT))) {
            throw ValidationException::withMessages(['setup' => ['Migrasi audit I12–I13 belum diterapkan.']]);
        }
    }

    private static function identity(string $company, string $category, string $role, string $bank): array
    {
        if (!in_array($role, self::ROLES, true)) {
            throw ValidationException::withMessages(['role' => ['Jenis akun Purchase tidak dikenal.']]);
        }
        $descriptorCategory = $role === 'PO_COST_OR_ASSET' ? $category : '';
        $descriptorBank = $role === 'BANK_CASH' ? $bank : '';
        if ($role === 'BANK_CASH' && $descriptorBank === '') {
            throw ValidationException::withMessages(['treasury_account_id' => ['Pilih rekening Treasury untuk akun Bank.']]);
        }
        $key = hash('sha256', implode('|', [$company, 'PT', $role, $descriptorCategory, $descriptorBank]));
        return ['key' => $key, 'category' => $descriptorCategory, 'bank' => $descriptorBank];
    }

    private static function bank(string $company, string $bankId): ?object
    {
        if ($bankId === '') return null;
        $bank = DB::table('finance_treasury_accounts')->where('id', $bankId)
            ->where('company_code', $company)->where('account_type', 'BANK')
            ->where('is_active', true)->first(['id', 'code', 'name', 'bank_name', 'finance_coa_id']);
        if (!$bank) {
            throw ValidationException::withMessages(['treasury_account_id' => ['Rekening Bank tidak tersedia pada PT ini.']]);
        }
        return $bank;
    }

    public function catalog(Request $request, string $companyInput, string $categoryInput = 'PURCHASE', string $bankId = ''): array
    {
        $this->rights->actor($request, false);
        self::ready(false);
        $company = self::company($companyInput);
        $category = self::category($categoryInput);
        $selectedBank = self::bank($company, $bankId);
        $accounts = DB::table('finance_v11_company_coas')->where('company_code', $company)
            ->where('is_active', true)->where('is_postable', true)->where('is_header', false)
            ->orderBy('code')->limit(1501)->get(['id', 'code', 'name', 'account_type']);
        if ($accounts->count() > 1500) {
            throw ValidationException::withMessages(['company_code' => ['Daftar akun melebihi batas aman. Hubungi Finance Controller.']]);
        }
        $banks = DB::table('finance_treasury_accounts')->where('company_code', $company)
            ->where('account_type', 'BANK')->where('is_active', true)
            ->orderBy('code')->limit(151)->get(['id', 'code', 'name', 'bank_name']);
        if ($banks->count() > 150) {
            throw ValidationException::withMessages(['treasury_account_id' => ['Daftar rekening terlalu banyak. Audit master terlebih dahulu.']]);
        }
        $categories = DB::table('pur_v2_requests')->where('company_code', $company)
            ->where('mode', 'PENGAJUAN')->whereNotNull('category_code')
            ->distinct()->orderBy('category_code')->limit(35)->pluck('category_code')->map('strval')->all();
        $categories = array_values(array_unique(array_filter(array_merge(['PURCHASE'], $categories),
            static fn (string $c): bool => preg_match('/^[A-Z0-9_]{2,40}$/D', $c) === 1)));
        $records = [];
        foreach (self::ROLES as $role) {
            if ($role === 'BANK_CASH' && $bankId === '') {
                $records[$role] = ['role' => $role, 'coa_id' => null, 'revision' => 0, 'active' => false];
                continue;
            }
            $d = self::identity($company, $category, $role, $bankId);
            $row = DB::table(self::MAP)->where('mapping_key', $d['key'])
                    ->where('company_code', $company)->whereNull('outlet_id')
                    ->where('role', $role)->where('category_code', $d['category'])
                    ->where('treasury_account_id', $d['bank'])->first();
            $records[$role] = [
                'role' => $role, 'coa_id' => $row?->v11_coa_id,
                'revision' => $row ? (int) $row->revision : 0,
                'active' => $row ? (bool) $row->is_active : false,
            ];
        }
        return [
            'contract' => 'ERP-RA-V1-I12-I13', 'company_code' => $company,
            'category_code' => $category, 'bank_id' => $selectedBank?->id,
            'accounts' => $accounts, 'banks' => $banks, 'categories' => $categories,
            'roles' => $records, 'scope' => 'PT_GLOBAL', 'request_id_required' => false,
            'gp_drafts_created' => 0, 'gl_posted' => false,
        ];
    }

    public function save(Request $request, array $input): array
    {
        $actor = $this->rights->actor($request, true);
        self::ready(true);
        $company = self::company((string) $input['company_code']);
        $category = self::category((string) $input['category_code']);
        $role = (string) $input['role'];
        $bankId = trim((string) ($input['treasury_account_id'] ?? ''));
        $descriptor = self::identity($company, $category, $role, $bankId);
        if ($role === 'BANK_CASH') self::bank($company, $descriptor['bank']);
        $coa = $this->coaResolver->activePostableAccount($company, (string) $input['company_coa_id']);
        if (!in_array($coa['account_type'], self::TYPES[$role], true)) {
            throw ValidationException::withMessages(['company_coa_id' => ['Jenis akun tidak sesuai peran Purchase.']]);
        }
        return DB::transaction(function () use ($actor, $company, $category, $role, $descriptor, $coa, $input): array {
            $pt = DB::table('finance_companies')->where('code', $company)->lockForUpdate()->first(['is_active']);
            if (!$pt || !$pt->is_active) {
                throw ValidationException::withMessages(['company_code' => ['PT tidak aktif.']]);
            }
            $old = DB::table(self::MAP)->where('mapping_key', $descriptor['key'])->lockForUpdate()->first();
            if ($old && ((string) $old->company_code !== $company || $old->outlet_id !== null
                || (string) $old->role !== $role || (string) $old->category_code !== $descriptor['category']
                || (string) $old->treasury_account_id !== $descriptor['bank'])) {
                throw ValidationException::withMessages(['mapping' => ['Konflik mapping lama; periksa Finance.']]);
            }
            $revision = $old ? (int) $old->revision : 0;
            if ($revision !== (int) $input['expected_revision']) {
                throw ValidationException::withMessages(['expected_revision' => ['Template berubah. Muat ulang sebelum menyimpan.']]);
            }
            if ($old && (string) $old->v11_coa_id === (string) $coa['company_coa_id'] && (bool) $old->is_active) {
                return ['status' => 'UNCHANGED', 'revision' => $revision, 'database_writes' => 0];
            }
            // Existing production posting snapshots must not silently change their effective policy B map.
            if (DB::table('finance_general_postings')->where('company_code', $company)
                ->where('source_key', 'like', 'PURV2:POLICY_B_V1:%')
                ->whereIn('status', ['DRAFT', 'POSTED'])->exists()) {
                throw ValidationException::withMessages(['mapping' => ['Ada draft/posting Policy B lama. Audit sebelum mengganti template.']]);
            }
            $next = $revision + 1;
            $changes = [
                'company_code' => $company, 'outlet_id' => null,
                'category_code' => $descriptor['category'], 'role' => $role,
                'treasury_account_id' => $descriptor['bank'], 'v11_coa_id' => $coa['company_coa_id'],
                'revision' => $next, 'is_active' => true,
                'updated_by_user_id' => (string) $actor->getKey(), 'updated_at' => now(),
            ];
            if ($old) DB::table(self::MAP)->where('id', $old->id)->update($changes);
            else DB::table(self::MAP)->insert(['id' => (string) Str::ulid(),
                'mapping_key' => $descriptor['key'], 'created_at' => now()] + $changes);
            DB::table(self::AUDIT)->insert([
                'id' => (string) Str::ulid(), 'mapping_key' => $descriptor['key'],
                'company_code' => $company, 'category_code' => $descriptor['category'],
                'role' => $role, 'treasury_account_id' => $descriptor['bank'],
                'previous_coa_id' => $old?->v11_coa_id,
                'new_coa_id' => $coa['company_coa_id'], 'revision' => $next,
                'actor_user_id' => (string) $actor->getKey(),
                'action' => $old ? 'UPDATED' : 'CREATED', 'created_at' => now(),
            ]);
            return ['status' => 'SAVED', 'revision' => $next, 'database_writes' => 2,
                'gp_drafts_created' => 0, 'gl_posted' => false];
        }, 3);
    }

    public function renameCoa(Request $request, string $companyInput, string $coaId, string $expected, string $name): array
    {
        $actor = $this->rights->actor($request, true);
        self::ready(true);
        $company = self::company($companyInput);
        $newName = trim($name);
        if (mb_strlen($newName) < 3 || mb_strlen($newName) > 180) {
            throw ValidationException::withMessages(['name' => ['Nama akun harus 3–180 karakter.']]);
        }
        return DB::transaction(function () use ($company, $coaId, $expected, $newName, $actor): array {
            $coa = DB::table('finance_v11_company_coas')->where('id', $coaId)
                ->where('company_code', $company)->where('is_active', true)->lockForUpdate()->first();
            if (!$coa) throw ValidationException::withMessages(['account' => ['CoA tidak tersedia dalam PT ini.']]);
            if ((string) $coa->name !== $expected) {
                throw ValidationException::withMessages(['name' => ['Nama akun berubah; muat ulang daftar dahulu.']]);
            }
            if ($newName === $expected) return ['status' => 'UNCHANGED', 'database_writes' => 0];
            DB::table('finance_v11_company_coas')->where('id', $coaId)
                ->where('company_code', $company)->update(['name' => $newName, 'updated_at' => now()]);
            DB::table(self::COA_AUDIT)->insert([
                'id' => (string) Str::ulid(), 'company_code' => $company,
                'company_coa_id' => $coaId, 'previous_name' => $expected,
                'new_name' => $newName, 'actor_user_id' => (string) $actor->getKey(),
                'created_at' => now(),
            ]);
            return ['status' => 'UPDATED', 'database_writes' => 2];
        }, 3);
    }
}
