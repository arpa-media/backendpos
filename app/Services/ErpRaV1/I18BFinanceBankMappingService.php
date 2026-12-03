<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Services\Finance\CompanyCoaAccountResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * I18-B: CoA V11 Treasury BANK bridge on the unified Finance Mapping CoA page.
 * The only writer is the existing I10 bridge (+ I10 audit); no journal or GP writes.
 * Legacy I06 proposals are not rewritten. Conflicting or used bridges fail closed.
 */
final class I18BFinanceBankMappingService
{
    private const BRIDGE = 'finance_v11_i10_coa_gl_bridges';
    private const AUDIT = 'finance_v11_i10_bridge_audits';
    private const LEGACY = 'erp_ra_v1_i06_treasury_bank_mappings';

    public function __construct(private readonly CompanyCoaAccountResolver $resolver) {}

    private function ready(): void
    {
        foreach (['finance_treasury_accounts', 'finance_chart_of_accounts',
            'finance_v11_company_coas', self::BRIDGE, self::AUDIT, self::LEGACY] as $table) {
            if (!Schema::hasTable($table)) $this->fail('setup', 'Master Finance/I06/I10 belum lengkap.');
        }
    }

    private function company(string $value): string
    {
        $code = strtoupper(trim($value));
        if (!in_array($code, ['BKJB', 'MDMF'], true)) {
            $this->fail('company_code', 'Pilih perusahaan BKJB atau MDMF.');
        }
        return $code;
    }

    /** @return array<int, object> */
    private function coaBankCandidates(string $company): array
    {
        // Inspect ancestors so BANK children remain selectable if only the parent says BANK.
        $rows = DB::table('finance_v11_company_coas')->where('company_code', $company)
            ->orderBy('code')->limit(2501)->get(['id', 'company_code', 'code', 'name',
                'account_type', 'account_group', 'sub_group', 'detail_account',
                'parent_account_id', 'is_active', 'is_header', 'is_postable']);
        if ($rows->count() > 2500) $this->fail('company_code', 'Daftar CoA terlalu banyak; periksa master.');
        $indexed = $rows->keyBy('id')->all();
        $result = [];
        foreach ($rows as $row) {
            if (!(bool) $row->is_active || !(bool) $row->is_postable || (bool) $row->is_header
                || strtoupper((string) $row->account_type) !== 'ASSET') continue;
            if ($this->bankBranch($row, $indexed)) $result[] = $row;
        }
        return $result;
    }

    private function bankBranch(object $row, array $indexed): bool
    {
        $name = strtoupper(trim((string) $row->name));
        if (preg_match('/\b(?:CLEARING|KLIRING|AYAT\s+SILANG|REKENING\s+ANTARA|TRANSIT)\b/u', $name)) return false;
        $visited = [];
        for ($depth = 0, $current = $row; $depth < 16 && $current !== null; $depth++) {
            $id = (string) $current->id;
            if (isset($visited[$id])) return false;
            $visited[$id] = true;
            $candidate = strtoupper(trim((string) $current->name));
            if (!preg_match('/\bKAS\b\s*(?:DAN|&|\/)\s*\bBANK\b/u', $candidate)
                && preg_match('/\b(?:BANK|BCA|BRI|BNI|MANDIRI|CIMB|PERMATA|OCBC|DANAMON|PANIN|MAYBANK|BTPN|BPR|BPD)\b/u', $candidate)) return true;
            foreach (['account_group', 'sub_group', 'detail_account'] as $field) {
                if (strtoupper(trim((string) ($current->{$field} ?? ''))) === 'BANK') return true;
            }
            $parent = (string) ($current->parent_account_id ?? '');
            $current = $parent !== '' ? ($indexed[$parent] ?? null) : null;
        }
        return false;
    }

    public function catalog(string $companyInput): array
    {
        $this->ready();
        $company = $this->company($companyInput);
        $candidates = $this->coaBankCandidates($company);
        $coaIds = array_fill_keys(array_map(static fn ($c) => (string) $c->id, $candidates), true);
        $rows = DB::table('finance_treasury_accounts as t')
            ->leftJoin('finance_chart_of_accounts as l', 'l.id', '=', 't.finance_coa_id')
            ->where('t.company_code', $company)->where('t.account_type', 'BANK')
            ->orderBy('t.code')->limit(201)->get(['t.id', 't.code', 't.name', 't.bank_name',
                't.account_number', 't.finance_coa_id', 't.is_active',
                'l.is_active as legacy_active', 'l.is_postable as legacy_postable',
                'l.is_header as legacy_header', 'l.account_type as legacy_type']);
        if ($rows->count() > 200) $this->fail('treasury_account_id', 'Jumlah rekening melebihi batas.');
        $bridges = DB::table(self::BRIDGE)->where('company_code', $company)
            ->limit(2501)->get(['v11_coa_id', 'legacy_coa_id', 'is_active']);
        if ($bridges->count() > 2500) $this->fail('company_code', 'Jumlah bridge terlalu banyak.');
        $old = DB::table(self::LEGACY)->where('company_code', $company)
            ->limit(201)->get(['treasury_account_id', 'coa_source', 'status', 'canonical_coa_id']);
        if ($old->count() > 200) $this->fail('company_code', 'Mapping I06 perlu review.');
        $byBank = $old->keyBy('treasury_account_id');
        $counts = [];
        foreach ($rows as $row) {
            $id = (string) ($row->finance_coa_id ?? '');
            if ((bool) $row->is_active) $counts[$id] = ($counts[$id] ?? 0) + 1;
        }
        $bankRows = [];
        foreach ($rows as $row) {
            $linked = $bridges->filter(static fn ($bridge): bool =>
                (string) $bridge->legacy_coa_id === (string) $row->finance_coa_id)->values();
            $mapping = $byBank->get($row->id);
            $conflict = $linked->count() > 1
                || ($linked->count() === 1 && (!(bool) $linked->first()->is_active
                    || !isset($coaIds[(string) $linked->first()->v11_coa_id])))
                || ($mapping && (string) $mapping->status === 'PROPOSED')
                || ($mapping && (string) $mapping->status === 'APPROVED'
                    && (string) $mapping->coa_source !== 'finance_v11_company_coas');
            $identity = trim((string) $row->bank_name) !== ''
                && trim((string) $row->account_number) !== '';
            $eligible = !$conflict && (bool) $row->is_active && $identity
                && (bool) $row->legacy_active && (bool) $row->legacy_postable
                && !(bool) $row->legacy_header && (string) $row->legacy_type === 'ASSET'
                && ($counts[(string) $row->finance_coa_id] ?? 0) === 1;
            $digits = preg_replace('/\D/u', '', (string) $row->account_number) ?? '';
            $bankRows[] = ['id' => (string) $row->id, 'code' => (string) $row->code,
                'name' => (string) $row->name, 'bank_name' => (string) $row->bank_name,
                'masked' => $digits === '' ? '' : '••••'.substr($digits, -4),
                'coa_id' => $linked->count() === 1 ? (string) $linked->first()->v11_coa_id : '',
                'eligible' => $eligible, 'linked' => $linked->count() === 1 && !$conflict,
                'status' => $conflict ? 'CONFLICT' : ($eligible ? 'READY' : 'INCOMPLETE')];
        }
        return ['company_code' => $company,
            'bank_coas' => array_map(static fn ($row): array =>
                ['id' => (string) $row->id, 'code' => (string) $row->code,
                    'name' => (string) $row->name], $candidates),
            'bank_accounts' => $bankRows, 'database_writes' => 0,
            'legacy_cutover_pending' => true];
    }

    public function save(string $companyInput, string $bankId, string $coaId, string $actorId): array
    {
        $this->ready();
        $company = $this->company($companyInput);
        $chosen = $this->resolver->activePostableAccount($company, $coaId);
        if ($chosen['account_type'] !== 'ASSET') $this->fail('company_coa_id', 'Rekening bank wajib akun ASSET.');
        $validCoa = array_filter($this->coaBankCandidates($company),
            static fn ($row): bool => (string) $row->id === $coaId);
        if (count($validCoa) !== 1) $this->fail('company_coa_id', 'Pilih akun BANK detail dari CoA Perusahaan.');

        return DB::transaction(function () use ($company, $bankId, $coaId, $actorId): array {
            // Serialize competing attempts to claim this V11 CoA and re-check state.
            $coa = DB::table('finance_v11_company_coas')->where('company_code', $company)
                ->where('id', $coaId)->where('is_active', true)
                ->where('is_postable', true)->where('is_header', false)
                ->where('account_type', 'ASSET')->lockForUpdate()->first(['id']);
            if (!$coa) $this->fail('company_coa_id', 'CoA BANK tidak tersedia lagi.');
            $bank = DB::table('finance_treasury_accounts as t')
                ->join('finance_chart_of_accounts as l', 'l.id', '=', 't.finance_coa_id')
                ->where('t.id', $bankId)->where('t.company_code', $company)
                ->where('t.account_type', 'BANK')->where('t.is_active', true)
                ->where('l.is_active', true)->where('l.is_postable', true)
                ->where('l.is_header', false)->where('l.account_type', 'ASSET')
                ->lockForUpdate()->first(['t.id', 't.finance_coa_id', 't.bank_name', 't.account_number']);
            if (!$bank || trim((string) $bank->bank_name) === ''
                || trim((string) $bank->account_number) === '') {
                $this->fail('treasury_account_id', 'Lengkapi identitas rekening BANK aktif di master Treasury.');
            }
            $bankCount = DB::table('finance_treasury_accounts')->where('company_code', $company)
                ->where('account_type', 'BANK')->where('is_active', true)
                ->where('finance_coa_id', $bank->finance_coa_id)->count();
            if ($bankCount !== 1) $this->fail('treasury_account_id', 'Rekening BANK untuk akun legacy tidak boleh ganda.');

            $i06 = DB::table(self::LEGACY)->where('company_code', $company)
                ->where('treasury_account_id', $bankId)->lockForUpdate()->first();
            // Never interleave this direct writer with a live I06 maker/checker proposal.
            if ($i06 && ((string) $i06->status === 'PROPOSED'
                || ((string) $i06->status === 'APPROVED'
                    && ((string) $i06->coa_source !== 'finance_v11_company_coas'
                        || (string) $i06->canonical_coa_id !== $coaId)))) {
                $this->fail('treasury_account_id', 'Mapping I06 lama berbeda; perlu rekonsiliasi I18-C.');
            }

            $links = DB::table(self::BRIDGE)->where('company_code', $company)
                ->where(static fn ($q) => $q->where('legacy_coa_id', $bank->finance_coa_id)
                    ->orWhere('v11_coa_id', $coaId))
                ->lockForUpdate()->get(['id', 'v11_coa_id', 'legacy_coa_id', 'is_active']);
            if ($links->count() > 1) $this->fail('company_coa_id', 'Crosswalk ganda terdeteksi; audit CoA.');
            $existing = $links->first();
            if ($existing) {
                if (!(bool) $existing->is_active || (string) $existing->v11_coa_id !== $coaId
                    || (string) $existing->legacy_coa_id !== (string) $bank->finance_coa_id) {
                    $this->fail('company_coa_id', 'CoA telah tertaut ke rekening lain. Rekonsiliasi dahulu.');
                }
                return ['status' => 'UNCHANGED', 'database_writes' => 0,
                    'legacy_cutover_pending' => true];
            }
            $id = (string) Str::ulid();
            $values = ['id' => $id, 'company_code' => $company,
                'v11_coa_id' => $coaId, 'legacy_coa_id' => (string) $bank->finance_coa_id,
                'is_active' => true, 'approval_reason' => 'I18-B Mapping CoA Finance (direct save)',
                'approved_by_user_id' => $actorId, 'created_at' => now(), 'updated_at' => now()];
            DB::table(self::BRIDGE)->insert($values);
            DB::table(self::AUDIT)->insert([
                'id' => (string) Str::ulid(), 'bridge_id' => $id,
                'action' => 'DIRECT_MAPPED', 'before_value' => null,
                'after_value' => json_encode(['company_code' => $company,
                    'v11_coa_id' => $coaId, 'legacy_coa_id' => (string) $bank->finance_coa_id], JSON_UNESCAPED_UNICODE),
                'actor_user_id' => $actorId, 'created_at' => now(),
            ]);
            return ['status' => 'SAVED', 'database_writes' => 2,
                'gp_drafts_created' => 0, 'gl_posted' => false,
                'legacy_cutover_pending' => true];
        }, 3);
    }

    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => [$message]]);
    }
}
