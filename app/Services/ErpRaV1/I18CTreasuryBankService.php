<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** BANK leaf V11 is the catalog. Physical Treasury rows remain legacy-GP adapters. */
final class I18CTreasuryBankService
{
    public function __construct(private readonly I18BFinanceBankMappingService $mapping) {}

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['bank_account' => [$message]]);
    }

    private function company(string $company): string
    {
        $company = strtoupper(trim($company));
        if (!in_array($company, ['BKJB', 'MDMF'], true)) $this->fail('PT harus BKJB atau MDMF.');
        return $company;
    }

    private function requiredTables(): void
    {
        foreach (['finance_v11_company_coas', 'finance_v11_i10_coa_gl_bridges',
            'finance_treasury_accounts', 'finance_chart_of_accounts'] as $name) {
            if (!Schema::hasTable($name)) $this->fail('Master Finance belum lengkap.');
        }
    }

    /** Show every BANK V11 leaf, including candidates without real banking identity. */
    public function catalog(string $company): array
    {
        $company = $this->company($company);
        $this->requiredTables();
        $source = $this->mapping->catalog($company);
        $treasury = DB::table('finance_treasury_accounts as t')
            ->join('finance_chart_of_accounts as l', 'l.id', '=', 't.finance_coa_id')
            ->where('t.company_code', $company)->where('t.account_type', 'BANK')
            ->limit(301)->get(['t.id', 't.code', 't.name', 't.account_name', 't.bank_name',
                't.account_number', 't.finance_coa_id', 't.is_active', 'l.code as legacy_code',
                'l.account_type as legacy_type', 'l.is_active as legacy_active',
                'l.is_postable as legacy_postable', 'l.is_header as legacy_header']);
        if ($treasury->count() > 300) $this->fail('Jumlah rekening melebihi batas audit.');
        $bridges = DB::table('finance_v11_i10_coa_gl_bridges')
            ->where('company_code', $company)->limit(2501)
            ->get(['v11_coa_id', 'legacy_coa_id', 'is_active']);
        if ($bridges->count() > 2500) $this->fail('Jumlah bridge melebihi batas audit.');
        $legacy = DB::table('finance_chart_of_accounts')->where('account_type', 'ASSET')
            ->where('is_active', true)->where('is_postable', true)->where('is_header', false)
            ->limit(2501)->get(['id', 'code']);
        if ($legacy->count() > 2500) $this->fail('Daftar GL legacy terlalu besar.');
        $usedNumbers = [];
        foreach ($treasury as $row) {
            if (!(bool) $row->is_active) continue;
            $number = preg_replace('/\D/u', '', (string) $row->account_number);
            if ($number !== '') $usedNumbers[$number] = ($usedNumbers[$number] ?? 0) + 1;
        }
        // ERP_RA_V1_I18C_HF01_BANK_DIRECT_ENTRY: existing physical Treasury rows are selectable inside Mapping CoA.
        // Never auto-pick an account whose legacy GL adapter is claimed or duplicated.
        $claimed = [];
        foreach ($bridges as $bridge) {
            if ((bool) $bridge->is_active) $claimed[(string) $bridge->legacy_coa_id] = true;
        }
        $sourceCounts = [];
        foreach ($treasury as $t) {
            if (!(bool) $t->is_active) continue;
            $key = (string) $t->finance_coa_id;
            $sourceCounts[$key] = ($sourceCounts[$key] ?? 0) + 1;
        }
        $sourceAccounts = [];
        foreach ($treasury as $t) {
            $key = (string) $t->finance_coa_id;
            if (!(bool) $t->is_active || !(bool) $t->legacy_active
                || !(bool) $t->legacy_postable || (bool) $t->legacy_header
                || (string) $t->legacy_type !== 'ASSET' || isset($claimed[$key])
                || ($sourceCounts[$key] ?? 0) !== 1) continue;
            $digits = preg_replace('/\D/u', '', (string) $t->account_number);
            $sourceAccounts[] = ['id' => (string) $t->id,
                'label' => trim((string) $t->code).' · '.trim((string) ($t->bank_name ?: $t->name))
                    .($digits === '' ? '' : ' · ••••'.substr($digits, -4))];
        }
        $items = [];
        foreach ($source['bank_coas'] as $coa) {
            $links = $bridges->filter(fn ($b) => (string) $b->v11_coa_id === $coa['id'])->values();
            $legacyId = $links->count() === 1 && (bool) $links->first()->is_active
                ? (string) $links->first()->legacy_coa_id : null;
            $matches = $legacyId !== null
                ? $treasury->filter(fn ($t) => (string) $t->finance_coa_id === $legacyId)->values()
                : $treasury->filter(fn ($t) => (string) $t->legacy_code === $coa['code'])->values();
            $sameCode = $legacy->filter(fn ($l) => (string) $l->code === $coa['code'])->values();
            $account = $matches->count() === 1 ? $matches->first() : null;
            $linkConflict = $links->count() > 1 || ($links->count() === 1 && !$legacyId);
            $accountNumber = preg_replace('/\D/u', '', (string) ($account?->account_number ?? ''));
            $duplicate = $accountNumber === '' ? 0 : ($usedNumbers[$accountNumber] ?? 0);
            $identityReady = $account && trim((string) $account->bank_name) !== ''
                && strlen($accountNumber) >= 6 && strlen($accountNumber) <= 30;
            $canConnect = !$linkConflict && $matches->count() <= 1
                && ($legacyId !== null || $sameCode->count() === 1)
                && (!$account || ((bool) $account->is_active && (bool) $account->legacy_active
                    && (bool) $account->legacy_postable && !(bool) $account->legacy_header
                    && (string) $account->legacy_type === 'ASSET'));
            $needsSelection = !$linkConflict && $legacyId === null
                && $matches->count() === 0 && $sameCode->count() !== 1
                && count($sourceAccounts) > 0;
            $status = $needsSelection ? 'SELECT_ACCOUNT'
                : (!$canConnect || ($legacyId !== null && !$account) || $duplicate > 1
                    ? 'CONFLICT' : ($legacyId && $identityReady ? 'READY' : 'INCOMPLETE'));
            $digits = preg_replace('/\D/u', '', (string) ($account?->account_number ?? ''));
            $items[] = ['coa_id' => $coa['id'], 'coa_code' => $coa['code'], 'coa_name' => $coa['name'],
                'treasury_id' => $account?->id, 'bank_name' => $account?->bank_name ?? '',
                'account_name' => $account?->account_name ?? '',
                'masked_number' => $digits === '' ? '' : '••••'.substr($digits, -4),
                'status' => $status, 'has_identity' => (bool) $identityReady,
                'has_bridge' => $legacyId !== null, 'can_save' => $canConnect || $needsSelection,
                'needs_source_selection' => $needsSelection];
        }
        return ['company_code' => $company, 'items' => $items,
            'source_accounts' => $sourceAccounts,
            'database_writes' => 0, 'posting_writer' => 'FINANCE_TREASURY_I10'];
    }

    /** Explicit operator save; no synthetic bank, no implicit legacy COA creation. */
    public function save(string $company, string $v11Id, array $input, string $actor): array
    {
        $company = $this->company($company);
        $selectedTreasury = trim((string) ($input['treasury_account_id'] ?? ''));
        if ($selectedTreasury !== '' && !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $selectedTreasury)) {
            $this->fail('Pilih rekening Treasury dari daftar.');
        }
        $bankName = trim((string) ($input['bank_name'] ?? ''));
        $accountName = trim((string) ($input['account_name'] ?? ''));
        $number = preg_replace('/\s/u', '', (string) ($input['account_number'] ?? ''));
        if ($bankName === '' || $accountName === '') $this->fail('Nama bank dan pemilik rekening wajib diisi.');
        if ($number !== '' && !preg_match('/^[0-9]{6,30}$/D', $number)) {
            $this->fail('Nomor rekening harus 6–30 digit sesuai bukti bank.');
        }
        return DB::transaction(function () use ($company, $v11Id, $selectedTreasury,
            $bankName, $accountName, $number, $actor): array {
            $this->requiredTables();
            $candidate = collect($this->mapping->catalog($company)['bank_coas'])
                ->first(fn ($row) => $row['id'] === $v11Id);
            if (!$candidate) $this->fail('Pilih CoA BANK detail aktif milik PT.');
            $locked = DB::table('finance_v11_company_coas')->where('id', $v11Id)
                ->where('company_code', $company)->where('is_active', true)
                ->where('is_header', false)->where('is_postable', true)
                ->lockForUpdate()->first(['id', 'code']);
            if (!$locked) $this->fail('CoA BANK sudah tidak aktif.');
            // Serialize identity claims across PT before the duplicate-bank scan.
            $mutex = DB::table('finance_chart_of_accounts')->orderBy('id')
                ->lockForUpdate()->first(['id']);
            if (!$mutex) $this->fail('Master GL kosong; pendaftaran rekening ditahan.');
            $links = DB::table('finance_v11_i10_coa_gl_bridges')
                ->where('company_code', $company)->where('v11_coa_id', $v11Id)
                ->lockForUpdate()->get(['legacy_coa_id', 'is_active']);
            if ($links->count() > 1 || ($links->count() === 1 && !(bool) $links->first()->is_active)) {
                $this->fail('Bridge CoA tidak unik atau nonaktif.');
            }
            $legacy = $links->count() === 1
                ? DB::table('finance_chart_of_accounts')->where('id', $links->first()->legacy_coa_id)
                    ->where('account_type', 'ASSET')->where('is_active', true)
                    ->where('is_header', false)->where('is_postable', true)->first(['id', 'code'])
                : null;
            if ($selectedTreasury !== '') {
                // Explicit operator choice: no automatic cross-code pairing.
                $chosen = DB::table('finance_treasury_accounts')
                    ->where('id', $selectedTreasury)->where('company_code', $company)
                    ->where('account_type', 'BANK')->where('is_active', true)
                    ->lockForUpdate()->first(['id', 'finance_coa_id']);
                if (!$chosen) $this->fail('Rekening Treasury tidak ditemukan pada PT ini.');
                if ($legacy && (string) $legacy->id !== (string) $chosen->finance_coa_id) {
                    $this->fail('Rekening sudah terhubung ke akun lain.');
                }
                $selectedLegacy = DB::table('finance_chart_of_accounts')
                    ->where('id', $chosen->finance_coa_id)->where('account_type', 'ASSET')
                    ->where('is_active', true)->where('is_header', false)
                    ->where('is_postable', true)->first(['id', 'code']);
                if (!$selectedLegacy) $this->fail('Rekening Treasury tidak memiliki akun GP aktif.');
                $otherBridge = DB::table('finance_v11_i10_coa_gl_bridges')
                    ->where('company_code', $company)->where('legacy_coa_id', $chosen->finance_coa_id)
                    ->lockForUpdate()->first(['v11_coa_id']);
                if ($otherBridge && (string) $otherBridge->v11_coa_id !== $v11Id) {
                    $this->fail('Rekening Treasury sudah dipakai oleh CoA perusahaan lain.');
                }
                $legacy = $selectedLegacy;
            }
            if (!$legacy) {
                $legacyCandidates = DB::table('finance_chart_of_accounts')
                    ->where('code', $locked->code)->where('account_type', 'ASSET')
                    ->where('is_active', true)->where('is_header', false)
                    ->where('is_postable', true)->limit(2)->get(['id', 'code']);
                if ($legacyCandidates->count() !== 1) $this->fail('Pilih rekening Treasury Existing agar akun bank ini dapat dihubungkan.');
                $legacy = $legacyCandidates->first();
            }
            $banks = DB::table('finance_treasury_accounts')->where('company_code', $company)
                ->where('account_type', 'BANK')->where('finance_coa_id', $legacy->id)
                ->lockForUpdate()->get();
            if ($banks->count() > 1) $this->fail('Duplikasi rekening Treasury pada CoA ini.');
            $existing = $banks->first();
            if ($selectedTreasury !== '' && (string) ($existing?->id ?? '') !== $selectedTreasury) {
                $this->fail('Rekening yang dipilih tidak unik pada CoA GP.');
            }
            if ($existing && !(bool) $existing->is_active) $this->fail('Rekening nonaktif memerlukan rekonsiliasi manual.');
            $effectiveNumber = $number !== '' ? $number : (string) ($existing?->account_number ?? '');
            if (!preg_match('/^[0-9]{6,30}$/D', preg_replace('/\D/u', '', $effectiveNumber))) {
                $this->fail('Nomor rekening asli wajib diisi sebelum aktivasi.');
            }
            // Number collision is checked across PT as well; bank identity is not inferred.
            $others = DB::table('finance_treasury_accounts')->where('account_type', 'BANK')
                ->where('is_active', true)->when($existing, fn ($q) => $q->where('id', '<>', $existing->id))
                ->limit(501)->get(['bank_name', 'account_number']);
            if ($others->count() > 500) $this->fail('Batas pemeriksaan duplikasi rekening terlampaui.');
            foreach ($others as $other) {
                if (preg_replace('/\D/u', '', (string) $other->account_number) === $effectiveNumber
                    && strtoupper(trim((string) $other->bank_name)) === strtoupper($bankName)) {
                    $this->fail('Nomor rekening dan bank sudah terdaftar; periksa duplikasi.');
                }
            }
            $identityChange = null;
            if ($existing) {
                $changed = (string) $existing->bank_name !== $bankName
                    || (string) $existing->account_name !== $accountName
                    || (string) $existing->account_number !== $effectiveNumber;
                $rewritesVerifiedIdentity = (trim((string) $existing->bank_name) !== ''
                        && (string) $existing->bank_name !== $bankName)
                    || (trim((string) $existing->account_name) !== ''
                        && (string) $existing->account_name !== $accountName)
                    || (trim((string) $existing->account_number) !== ''
                        && (string) $existing->account_number !== $effectiveNumber);
                if ($changed && $rewritesVerifiedIdentity && $this->hasPostedUse((string) $existing->id)) {
                    $this->fail('Rekening dengan transaksi historis terkunci; rekonsiliasi identitas di Finance.');
                }
                if ($changed) $identityChange = [
                    'before' => $this->identityFingerprint((string) $existing->bank_name,
                        (string) $existing->account_name, (string) $existing->account_number),
                    'after' => $this->identityFingerprint($bankName, $accountName, $effectiveNumber),
                ];
                if ($changed) DB::table('finance_treasury_accounts')->where('id', $existing->id)
                    ->update(['bank_name' => $bankName, 'account_name' => $accountName,
                        'account_number' => $effectiveNumber, 'updated_by_user_id' => $actor,
                        'updated_at' => now()]);
                $bankId = (string) $existing->id;
            } else {
                $bankId = (string) Str::ulid();
                $code = 'V11-BANK-'.substr($bankId, -12);
                DB::table('finance_treasury_accounts')->insert(['id' => $bankId, 'company_code' => $company,
                    'code' => $code, 'name' => (string) $candidate['coa_name'], 'account_type' => 'BANK',
                    'bank_name' => $bankName, 'account_name' => $accountName,
                    'account_number' => $effectiveNumber, 'finance_coa_id' => $legacy->id,
                    'is_active' => true, 'created_by_user_id' => $actor,
                    'updated_by_user_id' => $actor, 'created_at' => now(), 'updated_at' => now()]);
            }
            // The I18-B writer remains the sole V11 bridge writer and audit owner.
            $bridge = $this->mapping->save($company, $bankId, $v11Id, $actor);
            $this->assertReady($company, $bankId);
            if ($identityChange !== null) {
                $bridgeId = DB::table('finance_v11_i10_coa_gl_bridges')
                    ->where('company_code', $company)->where('v11_coa_id', $v11Id)
                    ->where('legacy_coa_id', $legacy->id)->value('id');
                if (!$bridgeId) $this->fail('Audit bridge rekening tidak ditemukan.');
                DB::table('finance_v11_i10_bridge_audits')->insert([
                    'id' => (string) Str::ulid(), 'bridge_id' => $bridgeId,
                    'action' => 'BANK_IDENTITY_UPDATED', 'before_value' => json_encode($identityChange['before']),
                    'after_value' => json_encode($identityChange['after']),
                    'actor_user_id' => $actor, 'created_at' => now(),
                ]);
            }
            return ['status' => 'READY', 'bridge' => $bridge['status'], 'treasury_id' => $bankId,
                'gp_drafts_created' => 0, 'gl_posted' => false];
        }, 3);
    }

    private function identityFingerprint(string $bank, string $name, string $number): array
    {
        return ['bank_present' => trim($bank) !== '', 'owner_present' => trim($name) !== '',
            'number_present' => trim($number) !== '',
            'sha256' => hash('sha256', implode('|', [$bank, $name, $number]))];
    }

    private function hasPostedUse(string $id): bool
    {
        if (Schema::hasTable('finance_treasury_transactions')
            && DB::table('finance_treasury_transactions')->where('status', 'APPROVED')
                ->where(fn ($q) => $q->where('from_treasury_account_id', $id)
                    ->orWhere('to_treasury_account_id', $id))->exists()) return true;
        return Schema::hasTable('pur_v2_disbursements')
            && DB::table('pur_v2_disbursements')->where('funding_treasury_account_id', $id)
                ->where('status', 'RELEASED')->exists();
    }

    /** Strong transfer gate shared by Book Transfer and Finance General Posting. */
    public function assertReady(string $company, string $id): array
    {
        $company = $this->company($company);
        $this->requiredTables();
        $matches = DB::table('finance_treasury_accounts as t')
            ->join('finance_chart_of_accounts as l', 'l.id', '=', 't.finance_coa_id')
            ->join('finance_v11_i10_coa_gl_bridges as b', function ($join) {
                $join->on('b.legacy_coa_id', '=', 't.finance_coa_id')
                    ->on('b.company_code', '=', 't.company_code');
            })->join('finance_v11_company_coas as c', function ($join) {
                $join->on('c.id', '=', 'b.v11_coa_id')->on('c.company_code', '=', 't.company_code');
            })->where('t.id', $id)->where('t.company_code', $company)
            ->where('t.account_type', 'BANK')->where('t.is_active', true)
            ->where('l.is_active', true)->where('l.is_postable', true)
            ->where('l.is_header', false)->where('l.account_type', 'ASSET')
            ->where('b.is_active', true)->where('c.is_active', true)
            ->where('c.is_postable', true)->where('c.is_header', false)
            ->where('c.account_type', 'ASSET')->limit(2)
            ->get(['t.finance_coa_id', 't.bank_name', 't.account_number', 'c.id as coa_id']);
        if ($matches->count() !== 1 || trim((string) $matches->first()->bank_name) === ''
            || !preg_match('/^[0-9]{6,30}$/D', preg_replace('/\D/u', '', (string) $matches->first()->account_number))) {
            $this->fail('Rekening BANK belum siap di Mapping CoA PT.');
        }
        $row = $matches->first();
        $duplicate = DB::table('finance_treasury_accounts')->where('company_code', $company)
            ->where('account_type', 'BANK')->where('is_active', true)
            ->where('finance_coa_id', $row->finance_coa_id)->limit(2)->count();
        if ($duplicate !== 1) $this->fail('Bridge rekening Treasury tidak 1:1.');
        $others = DB::table('finance_treasury_accounts')->where('account_type', 'BANK')
            ->where('is_active', true)->where('id', '<>', $id)
            ->limit(501)->get(['bank_name', 'account_number']);
        if ($others->count() > 500) $this->fail('Pemeriksaan duplikasi harus diperiksa manual.');
        $normalizedNumber = preg_replace('/\D/u', '', (string) $row->account_number);
        foreach ($others as $other) {
            if (preg_replace('/\D/u', '', (string) $other->account_number) === $normalizedNumber
                && strtoupper(trim((string) $other->bank_name)) === strtoupper(trim((string) $row->bank_name))) {
                $this->fail('Identitas bank ganda terdeteksi.');
            }
        }
        $catalog = $this->mapping->catalog($company);
        if (!collect($catalog['bank_coas'])->contains(fn ($c) => $c['id'] === (string) $row->coa_id)) {
            $this->fail('CoA PT bukan akun BANK detail.');
        }
        $account = collect($catalog['bank_accounts'])->first(fn ($b) => $b['id'] === $id);
        if (!$account || !$account['linked'] || $account['status'] === 'CONFLICT') {
            $this->fail('Mapping rekening lama tidak konsisten; rekonsiliasi sebelum transfer.');
        }
        return ['v11_coa_id' => (string) $row->coa_id,
            'legacy_coa_id' => (string) $row->finance_coa_id];
    }

    /**
     * HF03A-HF01: physical Treasury bank -> explicitly bank-scoped R02 V11 mapping.
     * No legacy account code, I10 bridge or global default is accepted for bank credit.
     */
    public function assertNativeV11Ready(string $company, string $id,
        string $process = 'PURCHASE_ORDER', string $category = 'ALL', string $role = 'BANK_CASH'): array
    {
        $company = $this->company($company);
        if (!in_array($process.'|'.$role, ['PURCHASE_ORDER|BANK_CASH','REIMBURSE|RB_BANK'], true)) {
            $this->fail('Proses dan peran BANK V11 tidak diperbolehkan.');
        }
        // Reviewer-selected physical Treasury bank wins over the generic R02
        // BANK_CASH/RB_BANK template. Its exact native PT COA is registered once
        // on bank master using an explicit identity-checked Finance CLI.
        // Keep the prior R02 resolver unchanged for banks not yet registered.
        if (Schema::hasTable('erp_fix_i04_hf04c02_bank_v11_links')
            && DB::table('erp_fix_i04_hf04c02_bank_v11_links')
                ->where('treasury_account_id', $id)->exists()) {
            return app(\App\Services\ErpFixPostingPurchasing\I04Hf04c02ReviewerBankCoaService::class)
                ->assertConfigured($company, $id);
        }
        foreach (['finance_treasury_accounts', 'finance_pd_v2_policy_b_maps',
            'finance_v11_company_coas'] as $table) {
            if (!Schema::hasTable($table)) $this->fail('Master BANK/V11 belum lengkap.');
        }
        $row = DB::table('finance_treasury_accounts')
            ->where('company_code', $company)->where('id', $id)
            ->where('is_active', true)->where('account_type', 'BANK')
            ->first(['id', 'bank_name', 'account_number']);
        if (!$row) $this->fail('Rekening sumber Treasury BANK tidak aktif/dalam PT.');
        $number = preg_replace('/\D/u', '', (string) $row->account_number);
        if (trim((string) $row->bank_name) === '' || !preg_match('/^[0-9]{6,30}$/D', $number)) {
            $this->fail('Identitas/nama rekening BANK Treasury belum valid.');
        }
        $others = DB::table('finance_treasury_accounts')->where('account_type', 'BANK')
            ->where('is_active', true)->where('id', '<>', $id)
            ->limit(501)->get(['bank_name', 'account_number']);
        if ($others->count() > 500) $this->fail('Audit rekening ganda melebihi batas aman.');
        foreach ($others as $other) {
            if (preg_replace('/\D/u', '', (string) $other->account_number) === $number
                && strtoupper(trim((string) $other->bank_name)) === strtoupper(trim((string) $row->bank_name))) {
                $this->fail('Identitas BANK Treasury duplikat.');
            }
        }
        $category = strtoupper(trim($category));
        $category = $category === 'ALL' ? '' : $category;
        $maps = DB::table('finance_pd_v2_policy_b_maps as m')
            ->join('finance_v11_company_coas as v', function ($j) {
                $j->on('v.id', '=', 'm.v11_coa_id')->on('v.company_code', '=', 'm.company_code');
            })
            ->where('m.company_code', $company)->where('m.role', $role)
            ->where('m.treasury_account_id', $id)->whereNull('m.outlet_id')
            ->where('m.is_active', true)->whereIn('m.category_code', array_unique([$category, '']))
            ->where('v.is_active', true)->where('v.is_postable', true)
            ->where('v.is_header', false)->where('v.account_type', 'ASSET')
            ->orderByRaw('CASE WHEN m.category_code = ? THEN 0 ELSE 1 END', [$category])
            ->limit(3)->get(['m.category_code', 'v.id as v11_coa_id', 'v.name',
                'v.account_group', 'v.sub_group', 'v.detail_account']);
        if ($maps->isEmpty()) {
            $this->fail('Mapping COA V11 '.$role.' khusus rekening BANK ini belum dibuat di /finance/mapping-coa.');
        }
        $mapped = $maps->first();
        if ($maps->filter(fn ($m) => (string) $m->category_code === (string) $mapped->category_code)->count() !== 1) {
            $this->fail('Mapping BANK V11 per rekening tidak unik.');
        }
        $text = strtoupper(implode(' ', [(string) $mapped->name, (string) $mapped->account_group,
            (string) $mapped->sub_group, (string) $mapped->detail_account]));
        if (!preg_match('/\b(?:BANK|BCA|BRI|BNI|MANDIRI|CIMB|PERMATA|OCBC|DANAMON|PANIN|MAYBANK|BTPN|BPR|BPD)\b/u', $text)
            || preg_match('/\b(?:CLEARING|KLIRING|TRANSIT)\b/u', $text)) {
            $this->fail('Akun V11 yang dipilih bukan BANK detail.');
        }
        if (DB::table('finance_pd_v2_policy_b_maps')
            ->where('company_code', $company)->whereIn('role', ['BANK_CASH','RB_BANK'])
            ->where('v11_coa_id', $mapped->v11_coa_id)
            ->where('is_active', true)->where('treasury_account_id', '<>', $id)
            ->where('treasury_account_id', '<>', '')->exists()) {
            $this->fail('Satu rekening COA V11 ditautkan ke dua rekening Treasury berbeda.');
        }
        return ['v11_coa_id' => (string) $mapped->v11_coa_id,
            'mapping_scope' => (string) $mapped->category_code === '' ? 'ALL' : (string) $mapped->category_code];
    }
}
