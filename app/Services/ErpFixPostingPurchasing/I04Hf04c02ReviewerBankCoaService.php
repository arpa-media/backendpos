<?php

declare(strict_types=1);

namespace App\Services\ErpFixPostingPurchasing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Physical bank selected on the source document has precedence over BANK_CASH templates. */
final class I04Hf04c02ReviewerBankCoaService
{
    private const TABLE = 'erp_fix_i04_hf04c02_bank_v11_links';

    private static function validateCompany(string $company): string
    {
        $company = strtoupper(trim($company));
        if (!in_array($company, ['BKJB', 'MDMF'], true)) throw new InvalidArgumentException('PT harus BKJB/MDMF.');
        return $company;
    }

    private static function validateBankCoa(object $coa): void
    {
        $text = strtoupper(implode(' ', [(string) $coa->name, (string) $coa->account_group,
            (string) $coa->sub_group, (string) $coa->detail_account]));
        if ((string) $coa->account_type !== 'ASSET'
            || strtoupper((string) $coa->normal_balance) !== 'DEBIT'
            || !((bool) $coa->is_active) || !((bool) $coa->is_postable) || (bool) $coa->is_header
            || preg_match('/\b(?:BANK|BCA|BRI|BNI|MANDIRI|CIMB|PERMATA|OCBC|DANAMON|PANIN|MAYBANK|BTPN|BPR|BPD)\b/u', $text) !== 1
            || preg_match('/\b(?:CLEARING|KLIRING|TRANSIT|UANG MUKA|PIUTANG)\b/u', $text) === 1) {
            throw new InvalidArgumentException('Pilih COA V11 rekening BANK aktif, postable, saldo normal DEBIT.');
        }
    }

    private static function identity(string $company, string $treasury): object
    {
        $row = DB::table('finance_treasury_accounts')->where('id', $treasury)
            ->where('company_code', $company)->where('account_type', 'BANK')->where('is_active', true)
            ->first(['id', 'company_code', 'bank_name', 'account_name', 'account_number', 'finance_coa_id', 'is_active', 'updated_at']);
        $digits = preg_replace('/\D/u', '', (string) ($row?->account_number ?? ''));
        if (!$row || trim((string) $row->bank_name) === '' || strlen($digits) < 6 || strlen($digits) > 30) {
            throw new InvalidArgumentException('Rekening sumber Finance Treasury belum memiliki identitas valid.');
        }
        $clones = DB::table('finance_treasury_accounts')->where('account_type', 'BANK')
            ->where('is_active', true)->where('id', '<>', $treasury)
            ->limit(501)->get(['bank_name', 'account_number']);
        if ($clones->count() > 500) throw new InvalidArgumentException('Perlu audit duplikasi Treasury.');
        foreach ($clones as $other) {
            if (preg_replace('/\D/u', '', (string) $other->account_number) === $digits
                && strtoupper(trim((string) $other->bank_name)) === strtoupper(trim((string) $row->bank_name))) {
                throw new InvalidArgumentException('Rekening bank identik muncul lebih dari sekali pada Treasury.');
            }
        }
        return $row;
    }

    private static function hashIdentity(object $bank): string
    {
        return hash('sha256', implode('|', [(string) $bank->company_code, (string) $bank->id,
            strtoupper(trim((string) $bank->bank_name)), trim((string) $bank->account_name),
            preg_replace('/\D/u', '', (string) $bank->account_number)]));
    }

    private static function companyCoa(string $company, string $coaCode): object
    {
        $coas = DB::table('finance_v11_company_coas')->where('company_code', $company)
            ->where('code', $coaCode)->limit(2)
            ->get(['id', 'code', 'name', 'account_type', 'normal_balance', 'is_active', 'is_postable',
                'is_header', 'account_group', 'sub_group', 'detail_account']);
        if ($coas->count() !== 1) throw new InvalidArgumentException('Kode COA V11 tidak unik atau tidak ditemukan pada PT.');
        $coa = $coas->first();
        self::validateBankCoa($coa);
        return $coa;
    }

    private static function requireSchema(): void
    {
        foreach ([self::TABLE, 'finance_treasury_accounts', 'finance_v11_company_coas'] as $table) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException('Jalankan migration HF04C02 sebelum memetakan bank.');
        }
    }

    /** Guard against mismatched PT/COA, bank reassignment, and identity changes. */
    public function assertConfigured(string $company, string $treasury): array
    {
        $company = self::validateCompany($company);
        self::requireSchema();
        $bank = self::identity($company, $treasury);
        $links = DB::table(self::TABLE)->where('treasury_account_id', $treasury)->limit(2)->get();
        if ($links->count() !== 1 || (string) $links->first()->company_code !== $company) {
            throw new InvalidArgumentException('Bank pilihan Reviewer belum memiliki asosiasi COA V11 yang terverifikasi.');
        }
        $link = $links->first();
        if (!hash_equals((string) $link->identity_sha256, self::hashIdentity($bank))) {
            throw new InvalidArgumentException('Identitas rekening Treasury berubah; asosiasi V11 wajib diaudit.');
        }
        $matched = DB::table('finance_v11_company_coas')->where('id', $link->v11_coa_id)
            ->where('company_code', $company)->first(['id', 'code', 'name', 'account_type', 'normal_balance',
                'is_active', 'is_postable', 'is_header', 'account_group', 'sub_group', 'detail_account']);
        if (!$matched) throw new InvalidArgumentException('COA V11 rekening tidak ditemukan di PT.');
        self::validateBankCoa($matched);
        return ['v11_coa_id' => (string) $matched->id,
            'treasury_account_id' => $treasury, 'bank_coa_source' => 'REVIEWER_SELECTED_TREASURY_V11'];
    }

    public function preview(string $company, string $treasury, string $coaCode): array
    {
        $company = self::validateCompany($company);
        self::requireSchema();
        $bank = self::identity($company, $treasury);
        $coa = self::companyCoa($company, $coaCode);
        $existing = DB::table(self::TABLE)->where('treasury_account_id', $treasury)->first();
        $other = DB::table(self::TABLE)->where('company_code', $company)
            ->where('v11_coa_id', $coa->id)->where('treasury_account_id', '<>', $treasury)->first();
        $issues = [];
        if ($existing && ((string) $existing->v11_coa_id !== (string) $coa->id
            || (string) $existing->company_code !== $company
            || !hash_equals((string) $existing->identity_sha256, self::hashIdentity($bank)))) {
            $issues[] = 'EXISTING_BANK_ASSOCIATION_CHANGED_REVIEW_REQUIRED';
        }
        if ($other) $issues[] = 'V11_COA_ALREADY_USED_BY_OTHER_TREASURY';
        // Existing R02 bank-specific rows are still read by older workflows.
        // Never claim a bank COA already dedicated to a *different* Treasury ID.
        if (Schema::hasTable('finance_pd_v2_policy_b_maps')
            && DB::table('finance_pd_v2_policy_b_maps')->where('company_code', $company)
                ->whereIn('role', ['BANK_CASH', 'RB_BANK'])->where('v11_coa_id', $coa->id)
                ->where('is_active', true)->where('treasury_account_id', '<>', '')
                ->where('treasury_account_id', '<>', $treasury)->exists()) {
            $issues[] = 'V11_BANK_COA_REFERENCED_BY_ANOTHER_TREASURY_MAPPING';
        }
        $fingerprint = hash('sha256', json_encode([
            'HF04C02', $company, $treasury, self::hashIdentity($bank), (string) $bank->updated_at,
            (string) $coa->id, (string) $coa->code, (string) $existing?->v11_coa_id,
            (string) $existing?->identity_sha256, (string) $other?->id,
        ], JSON_THROW_ON_ERROR));
        $digits = preg_replace('/\D/u', '', (string) $bank->account_number);
        return ['contract' => 'ERP-FIX-POSTING-PURCHASING-I04-UAT-HF04C02',
            'mode' => 'READ_ONLY', 'status' => $issues ? 'BLOCKED' : ($existing ? 'ALREADY_CONFIGURED' : 'READY_TO_ASSIGN'),
            'database_writes' => 0, 'gl_posted' => false, 'gp_drafts_created' => 0,
            'company_code' => $company, 'treasury_account_id' => $treasury,
            'bank_name' => (string) $bank->bank_name, 'bank_number_masked' => '****'.substr($digits, -4),
            'v11_coa_id' => (string) $coa->id, 'v11_coa_code' => (string) $coa->code,
            'v11_coa_name' => (string) $coa->name, 'plan_id' => $fingerprint,
            'confirm_phrase' => 'ASSIGN V11 BANK '.$company.' '.$treasury.' '.$coaCode,
            'blockers' => $issues, 'warnings' => [
                'Finance Reviewer harus memverifikasi COA V11 yang benar untuk bank dan nomor rekening fisik; nama saja tidak cukup.',
                'Pilihan bank di bukti transfer/penerimaan mengoverride BANK_CASH template saja. Tidak mengubah biaya, utang, tax atau GP existing.',
            ]];
    }

    public function assign(string $company, string $treasury, string $coaCode, string $plan,
        string $actorNisj, string $confirm): array
    {
        return DB::transaction(function () use ($company, $treasury, $coaCode, $plan, $actorNisj, $confirm): array {
            // Serialize all bank association claims within the PT.
            DB::table('finance_v11_company_coas')->where('company_code', self::validateCompany($company))
                ->orderBy('id')->lockForUpdate()->first(['id']);
            DB::table('finance_treasury_accounts')->where('id', $treasury)->lockForUpdate()->first(['id']);
            $preview = $this->preview($company, $treasury, $coaCode);
            if (!hash_equals((string) $preview['plan_id'], $plan)
                || $confirm !== $preview['confirm_phrase'] || $preview['blockers']) {
                throw new InvalidArgumentException('Plan/konfirmasi berubah atau bank tidak aman; lakukan preview ulang.');
            }
            if ($preview['status'] === 'ALREADY_CONFIGURED') return $preview + ['updated_rows' => 0];
            $actor = DB::table('users')->where('nisj', $actorNisj)->first(['id']);
            if (!$actor) throw new InvalidArgumentException('NISJ Finance tidak ditemukan.');
            $user = \App\Models\User::query()->find($actor->id);
            if (!$user || !$user->can('finance.treasury_bank.update')) {
                throw new InvalidArgumentException('Aktor tidak memiliki permission Finance Treasury Bank update di Access Matrix.');
            }
            $bank = self::identity($company, $treasury);
            DB::table(self::TABLE)->insert([
                'id' => (string) Str::ulid(), 'company_code' => $company,
                'treasury_account_id' => $treasury, 'v11_coa_id' => $preview['v11_coa_id'],
                'actor_nisj' => $actorNisj, 'identity_sha256' => self::hashIdentity($bank),
                'plan_sha256' => $plan, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->assertConfigured($company, $treasury);
            return array_merge($preview, ['mode' => 'APPLY_BANK_ASSOCIATION_ONLY',
                'status' => 'ASSIGNED_V11_BANK_ONLY', 'database_writes' => 1, 'updated_rows' => 1]);
        }, 3);
    }
}
