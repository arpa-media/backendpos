<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Models\User;
use App\Services\ErpPdFixV1\I25PoCommitmentReadService;
use App\Services\PurchasingV2\FundRequestV2I12BankGateService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * I11-HF04: narrowly scoped completion of an EXISTING release bank identity.
 * Does not change account id, legacy CoA, canonical map, PO, proof, GP or GL.
 * No raw account numbers in audit rows or API responses.
 */
final class I11Hf04TreasuryIdentityService
{
    private const AUDIT = 'erp_ra_hf04_treasury_identity_audits';
    private const MENU = 'finance-i10-bank-out';

    public function __construct(
        private readonly I25PoCommitmentReadService $scope,
        private readonly FundRequestV2I12BankGateService $bankGate,
    ) {}

    private static function effective(string $table, string $foreignKey, string $resource,
        string $role, ?string $level, array $columns): ?object
    {
        $rows = DB::table($table)->where('access_role_id', $role)->where($foreignKey, $resource)
            ->where(static function ($q) use ($level): void {
                $q->whereNull('access_level_id');
                if ($level !== null) $q->orWhere('access_level_id', $level);
            })->limit(4)->get(array_merge(['access_level_id'], $columns));
        if ($rows->count() >= 4) return null;
        if ($level !== null) {
            $exact = $rows->filter(static fn ($r): bool =>
                (string) ($r->access_level_id ?? '') === $level);
            if ($exact->count() > 1) return null;
            if ($exact->count() === 1) return $exact->first();
        }
        $base = $rows->filter(static fn ($r): bool => $r->access_level_id === null);
        return $base->count() === 1 ? $base->first() : null;
    }

    private static function authorize(Request $http, bool $editing): User
    {
        $actor = $http->user();
        $permission = 'finance.treasury.bank.out.'.($editing ? 'update' : 'view');
        if (!$actor instanceof User || !(bool) $actor->is_active
            || !$actor->hasPermissionTo($permission, 'web')) {
            throw new AuthorizationException('Izin Treasury Finance belum aktif pada Spatie web.');
        }
        foreach (['user_access_assignments', 'access_menus', 'access_portals',
            'access_role_menu_permissions', 'access_role_portal_permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new AuthorizationException('Access Matrix belum siap.');
        }
        $assignments = DB::table('user_access_assignments')->where('user_id', $actor->getKey())
            ->limit(2)->get(['access_role_id', 'access_level_id']);
        if ($assignments->count() !== 1) throw new AuthorizationException('Penugasan Access Matrix tidak tunggal.');
        $assigned = $assignments->first();
        $portal = DB::table('access_portals')->where('code', 'finance')
            ->where('is_active', true)->first(['id']);
        $menu = $portal ? DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', self::MENU)->where('is_active', true)
            ->where('permission_view', 'finance.treasury.bank.out.view')
            ->where('permission_update', 'finance.treasury.bank.out.update')
            ->first(['id']) : null;
        if (!$portal || !$menu) throw new AuthorizationException('Menu Treasury BANK tidak terdaftar.');
        $role = (string) $assigned->access_role_id;
        $level = $assigned->access_level_id === null ? null : (string) $assigned->access_level_id;
        $portalRight = self::effective('access_role_portal_permissions', 'portal_id',
            (string) $portal->id, $role, $level, ['can_view']);
        $menuRight = self::effective('access_role_menu_permissions', 'menu_id',
            (string) $menu->id, $role, $level, ['can_view', 'can_edit']);
        if (!$portalRight || !(bool) $portalRight->can_view || !$menuRight
            || !(bool) $menuRight->can_view || ($editing && !(bool) $menuRight->can_edit)) {
            throw new AuthorizationException('Izin Treasury BANK ditolak Access Matrix.');
        }
        return $actor;
    }

    private function scoped(Request $http, string $company, string $requestId): object
    {
        if (!in_array($company, ['BKJB', 'MDMF'], true)
            || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $requestId) !== 1) {
            throw new AuthorizationException('Scope PR tidak valid.');
        }
        $source = $this->scope->list($http, $company, 1, $requestId);
        if (count($source['items'] ?? []) !== 1
            || (string) $source['items'][0]['request_id'] !== $requestId) {
            throw new AuthorizationException('Dokumen tidak tersedia dalam scope Finance ini.');
        }
        $dis = DB::table('pur_v2_disbursements')->where('request_id', $requestId)
            ->where('company_code', $company)->limit(2)->get([
                'purchase_order_id', 'funding_treasury_account_id', 'status']);
        if ($dis->count() !== 1 || (string) $dis->first()->status !== 'RELEASED'
            || (string) $dis->first()->purchase_order_id !== (string) $source['items'][0]['purchase_order_id']) {
            throw new AuthorizationException('Transfer RELEASED tidak konsisten dengan PO yang dapat dibaca.');
        }
        $bankId = (string) ($dis->first()->funding_treasury_account_id ?? '');
        $bank = DB::table('finance_treasury_accounts')->where('id', $bankId)
            ->where('company_code', $company)->where('account_type', 'BANK')
            ->where('is_active', true)->first([
                'id', 'company_code', 'code', 'name', 'account_type', 'is_active',
                'bank_name', 'account_number', 'account_name', 'finance_coa_id', 'updated_at']);
        if (!$bank) throw new AuthorizationException('Treasury sumber tidak tersedia pada PT ini.');
        return $bank;
    }

    private static function fingerprint(object $bank): string
    {
        $key = (string) config('app.key');
        if (strlen($key) < 24) throw new RuntimeException('APP_KEY_NOT_CONFIGURED');
        $input = json_encode([(string) $bank->company_code, (string) $bank->id,
            (string) $bank->bank_name, (string) $bank->account_number,
            (string) $bank->account_name, (string) $bank->finance_coa_id], JSON_THROW_ON_ERROR);
        return hash_hmac('sha256', $input, $key);
    }

    private static function flags(object $bank): array
    {
        return [
            'bank_name_present' => trim((string) $bank->bank_name) !== '',
            'account_number_present' => trim((string) $bank->account_number) !== '',
            'account_name_present' => trim((string) $bank->account_name) !== '',
            'legacy_coa_link_present' => trim((string) $bank->finance_coa_id) !== '',
        ];
    }

    private function view(string $company, string $requestId, object $bank): array
    {
        $gate = $this->bankGate->inspect($company, (string) $bank->id);
        $number = (string) $bank->account_number;
        return [
            'contract' => 'ERP-RA-V1-I11-HF04', 'mode' => 'MAPPING_MASTER_PREVIEW',
            'company_code' => $company, 'request_id' => $requestId,
            'treasury_source_id' => (string) $bank->id,
            'treasury_code' => (string) $bank->code,
            'treasury_name' => (string) $bank->name,
            'bank_name' => (string) ($bank->bank_name ?? ''),
            'account_name' => (string) ($bank->account_name ?? ''),
            'number_masked' => $number === '' ? null : '••••'.substr($number, -4),
            'identity_flags' => self::flags($bank),
            'expected_fingerprint' => self::fingerprint($bank),
            'bank_gate' => $gate['ready'] ? 'READY' : 'BLOCKED',
            'bank_gate_reason' => $gate['reason'] ?? null,
            'mapping_not_posting_authority' => true, 'general_postings_created' => 0,
        ];
    }

    public function preview(Request $http, string $company, string $requestId): array
    {
        self::authorize($http, false);
        $bank = $this->scoped($http, $company, $requestId);
        return $this->view($company, $requestId, $bank);
    }

    public function update(Request $http, string $company, string $requestId, array $input): array
    {
        $actor = self::authorize($http, true);
        if (!Schema::hasTable(self::AUDIT)) {
            throw ValidationException::withMessages(['audit' => ['Jalankan migrasi audit HF04 dahulu.']]);
        }
        // Resolve document visibility before locking source identity. No cross-PT lookups.
        $source = $this->scoped($http, $company, $requestId);
        return DB::transaction(function () use ($source, $company, $requestId, $actor, $input): array {
            $bank = DB::table('finance_treasury_accounts')->where('id', $source->id)
                ->where('company_code', $company)->where('account_type', 'BANK')
                ->where('is_active', true)->lockForUpdate()->first();
            if (!$bank || !hash_equals(self::fingerprint($bank), (string) $input['expected_fingerprint'])) {
                throw ValidationException::withMessages(['expected_fingerprint' => [
                    'Master Treasury berubah. Refresh sebelum menyimpan.']]);
            }
            $before = self::fingerprint($bank);
            $beforeFlags = self::flags($bank);
            $bankName = trim((string) $input['bank_name']);
            $number = trim((string) $input['account_number']);
            $accountName = trim((string) ($input['account_name'] ?? $bank->account_name));
            if ($bankName === '' || preg_match('/^[0-9]{6,30}$/D', $number) !== 1) {
                throw ValidationException::withMessages(['account_number' => [
                    'Nama bank dan nomor rekening asli 6–30 digit wajib lengkap.']]);
            }
            // Audit references are plain text: reject accidental copying of the full account number.
            if (str_contains((string) $input['evidence_reference'], $number)
                || str_contains((string) $input['reason'], $number)) {
                throw ValidationException::withMessages(['evidence_reference' => [
                    'Referensi bukti dan alasan tidak boleh memuat nomor rekening lengkap.']]);
            }
            $changed = $bankName !== trim((string) $bank->bank_name)
                || $number !== trim((string) $bank->account_number)
                || $accountName !== trim((string) $bank->account_name);
            if (!$changed) return ['status' => 'UNCHANGED', 'database_writes' => 0,
                'treasury' => $this->view($company, $requestId, $bank)];
            DB::table('finance_treasury_accounts')->where('id', $source->id)
                ->where('company_code', $company)->update([
                    'bank_name' => $bankName, 'account_number' => $number,
                    'account_name' => $accountName === '' ? null : $accountName,
                    'updated_by_user_id' => (string) $actor->getKey(), 'updated_at' => now(),
                ]);
            $after = DB::table('finance_treasury_accounts')->where('id', $source->id)
                ->where('company_code', $company)->first();
            DB::table(self::AUDIT)->insert([
                'id' => (string) Str::ulid(), 'request_id' => $requestId,
                'company_code' => $company, 'treasury_account_id' => (string) $source->id,
                'actor_user_id' => (string) $actor->getKey(),
                'before_hmac' => $before, 'after_hmac' => self::fingerprint($after),
                'before_flags' => json_encode($beforeFlags, JSON_THROW_ON_ERROR),
                'after_flags' => json_encode(self::flags($after), JSON_THROW_ON_ERROR),
                'evidence_reference' => (string) $input['evidence_reference'],
                'reason' => (string) $input['reason'], 'created_at' => now(),
            ]);
            return ['status' => 'IDENTITY_UPDATED_AUDITED', 'database_writes' => 2,
                'treasury' => $this->view($company, $requestId, $after)];
        }, 3);
    }
}
