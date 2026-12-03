<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** One physical Treasury BANK master. Ledger V11 mapping remains I18-B's single writer. */
final class I18CHf02TreasuryBankMasterService
{
    private const AUDIT = 'erp_ra_i18c_hf02_treasury_bank_audits';

    public function __construct(
        private readonly I18BFinanceBankMappingService $bridge,
        private readonly I18CTreasuryBankService $ready,
    ) {}

    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => [$message]]);
    }

    private function company(string $code): string
    {
        $code = strtoupper(trim($code));
        if (!in_array($code, ['BKJB', 'MDMF'], true)) $this->fail('company_code', 'Pilih PT BKJB atau MDMF.');
        return $code;
    }

    private function prerequisites(): void
    {
        foreach ([self::AUDIT, 'finance_treasury_accounts', 'finance_chart_of_accounts',
            'finance_v11_company_coas', 'finance_v11_i10_coa_gl_bridges'] as $table) {
            if (!Schema::hasTable($table)) $this->fail('setup', 'Master Treasury belum lengkap. Jalankan migrasi HF02.');
        }
    }

    public function catalog(string $companyInput): array
    {
        $this->prerequisites();
        $company = $this->company($companyInput);
        $source = $this->bridge->catalog($company);
        $links = DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code', $company)
            ->limit(2501)->get(['v11_coa_id', 'legacy_coa_id', 'is_active']);
        if ($links->count() > 2500) $this->fail('company_code', 'Terlalu banyak bridge; audit mapping.');
        $legacy = DB::table('finance_chart_of_accounts')->where('account_type', 'ASSET')
            ->where('is_active', true)->where('is_postable', true)->where('is_header', false)
            ->orderBy('code')->limit(2501)->get(['id', 'code', 'name']);
        if ($legacy->count() > 2500) $this->fail('company_code', 'Daftar CoA GL terlalu besar.');
        $bankAccounts = DB::table('finance_treasury_accounts as t')
            ->leftJoin('finance_chart_of_accounts as l', 'l.id', '=', 't.finance_coa_id')
            ->where('t.company_code', $company)->where('t.account_type', 'BANK')
            ->orderByDesc('t.is_active')->orderBy('t.code')->limit(301)->get([
                't.id', 't.code', 't.name', 't.bank_name', 't.account_name', 't.account_number',
                't.finance_coa_id', 't.is_active', 'l.code as gp_code', 'l.name as gp_name',
            ]);
        if ($bankAccounts->count() > 300) $this->fail('company_code', 'Jumlah rekening >300; audit manual.');
        $counts = [];
        foreach ($bankAccounts as $account) {
            if ((bool) $account->is_active) {
                $legacyId = (string) $account->finance_coa_id;
                $counts[$legacyId] = ($counts[$legacyId] ?? 0) + 1;
            }
        }
        $usedLegacy = array_fill_keys($links->filter(fn ($r) => (bool) $r->is_active)
            ->map(fn ($r) => (string) $r->legacy_coa_id)->all(), true);
        $coas = [];
        foreach ($source['bank_coas'] as $coa) {
            $linked = $links->filter(fn ($r) => (string) $r->v11_coa_id === $coa['id'] && (bool) $r->is_active);
            $sameCode = $legacy->filter(fn ($r) => (string) $r->code === $coa['code']);
            $candidateLegacy = $linked->count() === 1 ? (string) $linked->first()->legacy_coa_id
                : ($sameCode->count() === 1 ? (string) $sameCode->first()->id : '');
            $occupied = $candidateLegacy !== '' && ($counts[$candidateLegacy] ?? 0) > 0;
            $needsGp = $linked->count() !== 1 && ($candidateLegacy === ''
                || isset($usedLegacy[$candidateLegacy]) || $occupied);
            $coas[] = $coa + ['needs_gp_account' => $needsGp,
                'already_has_bank' => $linked->count() === 1 && $occupied];
        }
        $gpAccounts = [];
        foreach ($legacy as $coa) {
            if (isset($usedLegacy[(string) $coa->id]) || ($counts[(string) $coa->id] ?? 0) > 0) continue;
            if (!preg_match('/\b(?:BANK|BCA|BRI|BNI|MANDIRI|CIMB|BPR|BPD|PERMATA|OCBC|DANAMON)\b/u',
                strtoupper((string) $coa->name))) continue;
            $gpAccounts[] = ['id' => (string) $coa->id, 'code' => (string) $coa->code,
                'name' => (string) $coa->name];
        }
        $items = [];
        foreach ($bankAccounts as $row) {
            $linked = $links->filter(fn ($b) => (string) $b->legacy_coa_id === (string) $row->finance_coa_id
                && (bool) $b->is_active)->values();
            $number = preg_replace('/\D/u', '', (string) $row->account_number);
            $used = $this->used((string) $row->id);
            $items[] = [
                'id' => (string) $row->id, 'code' => (string) $row->code, 'name' => (string) $row->name,
                'bank_name' => (string) $row->bank_name, 'account_name' => (string) $row->account_name,
                'account_mask' => $number === '' ? '' : '••••'.substr($number, -4),
                'has_account_number' => $number !== '', 'is_active' => (bool) $row->is_active,
                'coa_id' => $linked->count() === 1 ? (string) $linked->first()->v11_coa_id : '',
                'gp_code' => (string) $row->gp_code, 'gp_name' => (string) $row->gp_name,
                'has_history' => $used, 'can_deactivate' => !$used && (bool) $row->is_active,
                'mapping_conflict' => $linked->count() > 1 || ($counts[(string) $row->finance_coa_id] ?? 0) > 1,
            ];
        }
        return ['company_code' => $company, 'items' => $items, 'coas' => $coas,
            'gp_accounts' => $gpAccounts, 'database_writes' => 0];
    }

    private function identity(string $bank, string $owner, string $number): array
    {
        return ['bank_present' => $bank !== '', 'owner_present' => $owner !== '',
            'number_present' => $number !== '',
            'sha256' => hash('sha256', implode('|', [$bank, $owner, $number]))];
    }

    private function audit(string $bankId, string $company, string $type, string $actor,
        ?array $before, ?array $after): void
    {
        DB::table(self::AUDIT)->insert(['id' => (string) Str::ulid(),
            'treasury_account_id' => $bankId, 'company_code' => $company,
            'action' => $type, 'actor_user_id' => $actor,
            'before_value' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_value' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
            'created_at' => now()]);
    }

    private function used(string $bankId): bool
    {
        $checks = [
            ['finance_treasury_transactions', ['from_treasury_account_id', 'to_treasury_account_id']],
            ['pur_v2_disbursements', ['funding_treasury_account_id']],
            ['pur_v2_finance_reviews', ['funding_treasury_account_id']],
            ['pur_v2_shortfalls', ['funding_treasury_account_id']],
            ['erp_ra_v1_i06_treasury_bank_mappings', ['treasury_account_id']],
        ];
        foreach ($checks as [$table, $columns]) {
            if (!Schema::hasTable($table)) continue;
            $available = array_values(array_filter($columns, fn ($col) => Schema::hasColumn($table, $col)));
            if (!$available) continue;
            $q = DB::table($table)->where(function ($query) use ($available, $bankId): void {
                foreach ($available as $i => $column) {
                    if ($i === 0) $query->where($column, $bankId);
                    else $query->orWhere($column, $bankId);
                }
            });
            if ($q->exists()) return true;
        }
        return false;
    }

    private function ensureUniqueBank(string $bank, string $number, ?string $ignore = null): void
    {
        $rows = DB::table('finance_treasury_accounts')->where('account_type', 'BANK')
            ->where('is_active', true)->limit(501)->get(['id', 'bank_name', 'account_number']);
        if ($rows->count() > 500) $this->fail('account_number', 'Jumlah bank terlalu besar; audit nomor rekening.');
        $numeric = preg_replace('/\D/u', '', $number);
        foreach ($rows as $row) {
            if ($ignore !== null && (string) $row->id === $ignore) continue;
            if (strtoupper(trim((string) $row->bank_name)) === strtoupper(trim($bank))
                && preg_replace('/\D/u', '', (string) $row->account_number) === $numeric) {
                $this->fail('account_number', 'Bank dan nomor rekening sudah dipakai pada master lain.');
            }
        }
    }

    private function bankInput(array $data, ?object $old = null): array
    {
        $bank = trim((string) ($data['bank_name'] ?? ''));
        $owner = trim((string) ($data['account_name'] ?? ''));
        $number = trim((string) ($data['account_number'] ?? ''));
        if ($number === '' && $old !== null) $number = (string) $old->account_number;
        $numeric = preg_replace('/\D/u', '', $number);
        if ($bank === '' || $owner === '' || !preg_match('/^[0-9\s-]{6,36}$/D', $number)
            || !preg_match('/^[0-9]{6,30}$/D', $numeric)) {
            $this->fail('bank_name', 'Nama bank, pemilik dan nomor rekening asli (6–30 digit) wajib lengkap.');
        }
        return [$bank, $owner, $number];
    }

    private function legacyFor(string $company, string $v11Id, ?string $override): object
    {
        $source = collect($this->bridge->catalog($company)['bank_coas'])
            ->first(fn ($row) => $row['id'] === $v11Id);
        if (!$source) $this->fail('company_coa_id', 'Pilih CoA BANK aktif milik PT.');
        $linked = DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code', $company)
            ->where('v11_coa_id', $v11Id)->lockForUpdate()->get(['legacy_coa_id', 'is_active']);
        if ($linked->count() > 1 || ($linked->count() === 1 && !(bool) $linked->first()->is_active)) {
            $this->fail('company_coa_id', 'Mapping CoA tidak unik/aktif.');
        }
        $id = $linked->count() === 1 ? (string) $linked->first()->legacy_coa_id : '';
        if ($id === '' && $override !== null && $override !== '') $id = $override;
        if ($id === '') {
            $matching = DB::table('finance_chart_of_accounts')->where('code', $source['code'])
                ->where('account_type', 'ASSET')->where('is_active', true)
                ->where('is_header', false)->where('is_postable', true)->limit(2)->get(['id']);
            if ($matching->count() !== 1) {
                $this->fail('general_posting_account_id', 'Pilih Akun Jurnal penghubung untuk CoA ini.');
            }
            $id = (string) $matching->first()->id;
        }
        $legacy = DB::table('finance_chart_of_accounts')->where('id', $id)
            ->where('account_type', 'ASSET')->where('is_active', true)
            ->where('is_header', false)->where('is_postable', true)->first(['id', 'code', 'name']);
        if (!$legacy) $this->fail('general_posting_account_id', 'Akun Jurnal penghubung tidak valid.');
        if ($linked->count() === 0 && $override !== null && $override !== ''
            && !preg_match('/\b(?:BANK|BCA|BRI|BNI|MANDIRI|CIMB|BPR|BPD|PERMATA|OCBC|DANAMON)\b/u',
                strtoupper((string) $legacy->name))) {
            $this->fail('general_posting_account_id', 'Pilih akun BANK untuk jurnal penghubung.');
        }
        if ($linked->count() === 1 && (string) $linked->first()->legacy_coa_id !== $id) {
            $this->fail('general_posting_account_id', 'Mapping sudah terkunci; tidak bisa diganti.');
        }
        $claims = DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code', $company)
            ->where('legacy_coa_id', $id)->where('is_active', true)->get(['v11_coa_id']);
        if ($claims->count() > 1 || ($claims->count() === 1 && (string) $claims->first()->v11_coa_id !== $v11Id)) {
            $this->fail('general_posting_account_id', 'Akun Jurnal sudah dipakai pada CoA BANK lain.');
        }
        return $legacy;
    }

    public function create(array $data, string $actor): array
    {
        $this->prerequisites();
        $company = $this->company((string) $data['company_code']);
        [$bank, $owner, $number] = $this->bankInput($data);
        return DB::transaction(function () use ($company, $data, $bank, $owner, $number, $actor): array {
            $v11 = (string) $data['company_coa_id'];
            $lock = DB::table('finance_v11_company_coas')->where('company_code', $company)
                ->where('id', $v11)->lockForUpdate()->first(['id']);
            if (!$lock) $this->fail('company_coa_id', 'CoA bukan milik PT ini.');
            // Global serialization of bank identities across PT, then revalidate uniqueness.
            DB::table('finance_chart_of_accounts')->orderBy('id')->lockForUpdate()->first(['id']);
            $legacy = $this->legacyFor($company, $v11,
                (string) ($data['general_posting_account_id'] ?? ''));
            if (DB::table('finance_treasury_accounts')->where('company_code', $company)
                ->where('account_type', 'BANK')
                ->where('finance_coa_id', $legacy->id)->exists()) {
                $this->fail('company_coa_id', 'Akun BANK sudah punya rekening Treasury; pilih Edit/Aktifkan.');
            }
            $this->ensureUniqueBank($bank, $number);
            $id = (string) Str::ulid();
            DB::table('finance_treasury_accounts')->insert([
                'id' => $id, 'company_code' => $company, 'code' => 'V11-BANK-'.substr($id, -12),
                'name' => trim((string) ($data['name'] ?? '')) ?: $bank.' · '.$owner,
                'account_type' => 'BANK', 'bank_name' => $bank, 'account_name' => $owner,
                'account_number' => $number, 'finance_coa_id' => $legacy->id,
                'is_active' => true, 'created_by_user_id' => $actor,
                'updated_by_user_id' => $actor, 'created_at' => now(), 'updated_at' => now(),
            ]);
            // No second crosswalk writer. Failures roll back both bank and bridge atomically.
            $this->bridge->save($company, $id, $v11, $actor);
            $this->ready->assertReady($company, $id);
            $this->audit($id, $company, 'CREATED', $actor, null,
                $this->identity($bank, $owner, $number) + ['v11_coa_id' => $v11]);
            return ['status' => 'CREATED', 'id' => $id, 'gl_posted' => false];
        }, 3);
    }

    public function update(string $companyInput, string $id, array $data, string $actor): array
    {
        $this->prerequisites();
        $company = $this->company($companyInput);
        return DB::transaction(function () use ($company, $id, $data, $actor): array {
            $row = DB::table('finance_treasury_accounts')->where('id', $id)
                ->where('company_code', $company)->where('account_type', 'BANK')
                ->lockForUpdate()->first();
            if (!$row) $this->fail('id', 'Rekening Treasury PT tidak ditemukan.');
            [$bank, $owner, $number] = $this->bankInput($data, $row);
            if (!(bool) $row->is_active) $this->fail('id', 'Aktifkan rekening terlebih dahulu.');
            $changed = (string) $row->bank_name !== $bank
                || (string) $row->account_name !== $owner
                || (string) $row->account_number !== $number;
            if ($changed && $this->used($id)) {
                foreach (['bank_name' => $bank, 'account_name' => $owner, 'account_number' => $number] as $field => $new) {
                    if (trim((string) $row->{$field}) !== '' && (string) $row->{$field} !== $new) {
                        $this->fail('id', 'Identitas rekening historis terkunci; nilai yang sudah terisi tidak boleh diganti.');
                    }
                }
            }
            $this->ensureUniqueBank($bank, $number, $id);
            $before = $this->identity((string) $row->bank_name,
                (string) $row->account_name, (string) $row->account_number);
            if ($changed) DB::table('finance_treasury_accounts')->where('id', $id)->update([
                'bank_name' => $bank, 'account_name' => $owner, 'account_number' => $number,
                'updated_by_user_id' => $actor, 'updated_at' => now(),
            ]);
            $v11 = trim((string) ($data['company_coa_id'] ?? ''));
            if ($v11 !== '') $this->bridge->save($company, $id, $v11, $actor);
            if ($changed || $v11 !== '') $this->audit($id, $company, 'UPDATED', $actor, $before,
                $this->identity($bank, $owner, $number) + ['mapping_requested' => $v11 !== '']);
            return ['status' => 'UPDATED', 'id' => $id, 'gl_posted' => false];
        }, 3);
    }

    public function deactivate(string $companyInput, string $id, string $actor): array
    {
        $this->prerequisites();
        $company = $this->company($companyInput);
        return DB::transaction(function () use ($company, $id, $actor): array {
            $row = DB::table('finance_treasury_accounts')->where('company_code', $company)
                ->where('id', $id)->where('account_type', 'BANK')->lockForUpdate()->first();
            if (!$row) $this->fail('id', 'Rekening Treasury PT tidak ditemukan.');
            if (!(bool) $row->is_active) return ['status' => 'UNCHANGED'];
            if ($this->used($id)) $this->fail('id', 'Rekening sudah direferensikan dokumen; tidak boleh dihapus.');
            DB::table('finance_treasury_accounts')->where('id', $id)->update([
                'is_active' => false, 'updated_by_user_id' => $actor, 'updated_at' => now(),
            ]);
            $this->audit($id, $company, 'DEACTIVATED', $actor,
                ['active' => true], ['active' => false]);
            return ['status' => 'DEACTIVATED', 'hard_deleted' => false];
        }, 3);
    }

    public function reactivate(string $companyInput, string $id, string $actor): array
    {
        $this->prerequisites();
        $company = $this->company($companyInput);
        return DB::transaction(function () use ($company, $id, $actor): array {
            $row = DB::table('finance_treasury_accounts')->where('company_code', $company)
                ->where('id', $id)->where('account_type', 'BANK')->lockForUpdate()->first();
            if (!$row) $this->fail('id', 'Rekening Treasury PT tidak ditemukan.');
            if ((bool) $row->is_active) return ['status' => 'UNCHANGED'];
            $this->ensureUniqueBank((string) $row->bank_name, (string) $row->account_number, $id);
            DB::table('finance_treasury_accounts')->where('id', $id)->update([
                'is_active' => true, 'updated_by_user_id' => $actor, 'updated_at' => now(),
            ]);
            $this->audit($id, $company, 'REACTIVATED', $actor,
                ['active' => false], ['active' => true]);
            return ['status' => 'REACTIVATED', 'gl_posted' => false];
        }, 3);
    }
}
