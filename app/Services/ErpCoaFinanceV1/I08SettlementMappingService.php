<?php

namespace App\Services\ErpCoaFinanceV1;

use App\Services\ErpV11\I05OutletPaymentScope;
use App\Services\Finance\FinanceOpenXmlXlsxWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** I08 mapping maintenance ONLY, no bank settlement or GL journal writer. */
final class I08SettlementMappingService
{
    public const CONTRACT = 'ERP-COA-FINANCE-V1-I08';
    public const GATE = 'BLOCKED_PENDING_FINANCE_AND_LIVE_DB_SIGNOFF';
    private const FIELDS = [
        'receivable_coa_code' => 'PAYMENT_RECEIVABLE',
        'settlement_coa_code' => 'PAYMENT_SETTLEMENT',
        'bank_coa_code' => 'PAYMENT_BANK',
        'mdr_coa_code' => 'PAYMENT_MDR_EXPENSE',
        'admin_coa_code' => 'PAYMENT_ADMIN_FEE',
    ];

    public function __construct(private readonly I05OutletPaymentMappingService $i05) {}

    public function allowed(Request $request, string $company): array
    {
        $this->i05->assertReady($company);
        return $this->i05->allowedOutlets($request, $company);
    }

    public function catalog(string $company, array $allowed): array
    {
        $c = $this->i05->catalogs($company, $allowed);
        return ['contract' => self::CONTRACT, 'company_code' => $company,
            'production_readiness' => self::GATE, 'posting_armed' => false,
            'outlets' => $c['outlets'], 'aliases' => $c['aliases'],
            'payment_methods' => $c['payment_methods'], 'coas' => $c['coas'],
            'mappings' => $c['mappings'], 'columns' => I08SettlementMappingXlsxReader::HEADERS,
            'limit' => I08SettlementMappingXlsxReader::MAX_ROWS,
            'same_company_code_not_shared_with_apb' => true];
    }

    public function exportXlsx(string $company, array $allowed, ?string $outlet): string
    {
        if ($outlet && ! in_array($outlet, $allowed, true)) abort(403, 'Outlet tidak diizinkan.');
        $c = $this->catalog($company, $outlet ? [$outlet] : $allowed);
        $aliases = collect($c['aliases'])->where('is_active', true)->keyBy('outlet_id');
        $map = [];
        foreach ($c['mappings'] as $m) $map[$m->outlet_id][$m->payment_method_id][$m->mapping_role] = $m;
        $rows = [['cells' => array_map(fn ($h) => FinanceOpenXmlXlsxWriter::cell($h,
            FinanceOpenXmlXlsxWriter::STYLE_HEADER), I08SettlementMappingXlsxReader::HEADERS), 'height' => 30]];
        $count = 0;
        foreach ($c['payment_methods'] as $p) {
            if (strtoupper((string) $p->type) === 'CASH') continue;
            if (! isset($aliases[$p->outlet_id])) continue;
            if (++$count > I08SettlementMappingXlsxReader::MAX_ROWS) {
                throw ValidationException::withMessages(['export' => ['Lebih dari 500 kombinasi outlet/payment; ekspor per outlet agar tidak terpotong.']]);
            }
            $roles = $map[$p->outlet_id][$p->id] ?? [];
            $activeValues = collect($roles)->pluck('is_active')->map(fn ($v) => (bool) $v)->unique()->values();
            $active = count($roles) === 0 ? 'YES' : ($activeValues->count() === 1 ? ($activeValues[0] ? 'YES' : 'NO') : 'REVIEW');
            $item = [
                $company, (string) $p->outlet_id, (string) $aliases[$p->outlet_id]->company_outlet_code,
                (string) $p->id, (string) $p->name, (string) $p->type,
                ...array_map(fn ($role) => (string) ($roles[$role]->coa_code ?? ''), array_values(self::FIELDS)),
                $active, '', // blank note preserves existing per-role notes during upsert
            ];
            $rows[] = ['cells' => array_map(fn ($v) => FinanceOpenXmlXlsxWriter::cell($v,
                FinanceOpenXmlXlsxWriter::STYLE_TEXT, 's'), $item)];
        }
        $name = tempnam(sys_get_temp_dir(), 'i08_bank_mapping_');
        if ($name === false) throw ValidationException::withMessages(['export' => ['File temporary export tidak tersedia.']]);
        try {
            app(FinanceOpenXmlXlsxWriter::class)->write($name, 'Bank Settlement', $rows,
                [], [1=>16,2=>29,3=>15,4=>29,5=>27,6=>16,7=>22,8=>24,9=>20,10=>18,11=>20,12=>13,13=>38], 1);
        } catch (\Throwable $e) { @unlink($name); throw $e; }
        return $name;
    }

    public function preview(string $company, array $rawRows, array $allowed, string $actor): array
    {
        if (count($rawRows) === 0 || count($rawRows) > I08SettlementMappingXlsxReader::MAX_ROWS) {
            throw ValidationException::withMessages(['rows' => ['Preview memerlukan 1–500 baris.']]);
        }
        $normalized = $this->normalize($company, $rawRows, $allowed);
        $invalid = collect($normalized)->where('status', 'ERROR')->count();
        $signed = array_map(fn ($r) => $r['signed_row'], $normalized);
        $issued = time();
        $token = $invalid ? null : $this->token($company, $actor, $issued, $signed);
        return ['contract' => self::CONTRACT, 'mode' => 'DRY_RUN', 'posting_armed' => false,
            'production_readiness' => self::GATE, 'company_code' => $company,
            'valid' => $invalid === 0, 'error_count' => $invalid, 'row_count' => count($normalized),
            'create_count' => collect($normalized)->where('status', 'CREATE')->count(),
            'update_count' => collect($normalized)->where('status', 'UPDATE')->count(),
            'unchanged_count' => collect($normalized)->where('status', 'UNCHANGED')->count(),
            'preview_rows' => $normalized, 'signed_rows' => $invalid ? [] : $signed,
            'issued_at' => $issued, 'confirmation_token' => $token,
            'db_writes' => 0, 'not_connected_to_legacy_settlement_posting' => true];
    }

    /**
     * Entire batch is committed atomically to I05 shadow maps and I05 audit only.
     * No data from an unsigned/tampered preview may be applied.
     */
    public function commit(string $company, array $signedRows, int $issued, string $token,
        array $allowed, string $actor): array
    {
        if (!$signedRows || count($signedRows) > I08SettlementMappingXlsxReader::MAX_ROWS
            || $issued > time() + 30 || $issued < time() - 600
            || ! hash_equals($this->token($company, $actor, $issued, $signedRows), $token)) {
            throw ValidationException::withMessages(['preview' => ['PREVIEW_TOKEN_INVALID_OR_EXPIRED: ulangi preview dan konfirmasi dalam 10 menit.']]);
        }
        return DB::transaction(function () use ($company, $signedRows, $allowed, $actor): array {
            // Lock all existing mappings for involved outlets; I05 natural-key UNIQUE
            // stops phantom duplicate inserts. All rows are preflighted BEFORE writes.
            $outletIds = array_values(array_unique(array_column($signedRows, 'outlet_id')));
            if (count(array_diff($outletIds, $allowed)) > 0) abort(403, 'Scope outlet berubah sejak preview.');
            $current = DB::table(I05OutletPaymentMappingService::MAP_TABLE)
                ->where('company_code', $company)->whereIn('outlet_id', $outletIds)
                ->lockForUpdate()->get();
            $validated = $this->normalize($company, $signedRows, $allowed, $current);
            if (collect($validated)->contains(fn ($r) => $r['status'] === 'ERROR')) {
                throw ValidationException::withMessages(['rows' => ['Data outlet/payment/CoA berubah atau ada baris invalid. Preview ulang.']]);
            }
            $stale = false; $already = true;
            foreach ($validated as $index => $row) {
                if (($signedRows[$index]['_base_revision'] ?? '') !== $row['signed_row']['_base_revision']) {
                    $stale = true;
                }
                if ($row['status'] !== 'UNCHANGED') $already = false;
                foreach (I08SettlementMappingXlsxReader::HEADERS as $field) {
                    if ((string) ($signedRows[$index][$field] ?? '') !== (string) ($row['signed_row'][$field] ?? '')) {
                        throw ValidationException::withMessages(['preview' => ['PREVIEW_PAYLOAD_CHANGED: baris berbeda dari yang divalidasi.']]);
                    }
                }
            }
            if ($stale) {
                if ($already) return ['contract' => self::CONTRACT, 'status' => 'ALREADY_APPLIED',
                    'created' => 0, 'updated' => 0, 'unchanged' => count($signedRows), 'journal_writes' => 0];
                throw ValidationException::withMessages(['preview' => ['STALE_MAPPING_REVISION: mapping berubah sejak preview, ulangi.']]);
            }
            $created = 0; $updated = 0; $unchanged = 0;
            foreach ($validated as $row) {
                $data = $row['signed_row'];
                foreach (self::FIELDS as $field => $role) {
                    $coa = $row['coas'][$field];
                    $key = I05OutletPaymentMappingService::mappingKey($company, $data['outlet_id'], $data['payment_method_id'], $role);
                    $old = $current->first(fn ($m) => (string) $m->mapping_key === $key);
                    $active = $data['is_active'] === 'YES';
                    $notes = $data['notes'] !== '' ? $data['notes'] : (string) ($old->notes ?? '');
                    if ($old && (string) $old->canonical_coa_id === (string) $coa->id
                        && (bool) $old->is_active === $active && (string) ($old->notes ?? '') === $notes) {
                        $unchanged++;
                        continue;
                    }
                    $id = $old?->id ?? (string) Str::ulid();
                    $record = ['company_code' => $company, 'outlet_id' => $data['outlet_id'],
                        'payment_method_id' => $data['payment_method_id'], 'mapping_role' => $role,
                        'canonical_coa_id' => (string) $coa->id, 'is_active' => $active,
                        'notes' => $notes ?: null, 'updated_by_user_id' => $actor, 'updated_at' => now()];
                    if ($old) {
                        DB::table(I05OutletPaymentMappingService::MAP_TABLE)->where('id', $id)->update($record);
                        $updated++;
                    } else {
                        DB::table(I05OutletPaymentMappingService::MAP_TABLE)->insert([
                            ...$record, 'id' => $id, 'mapping_key' => $key, 'created_at' => now()]);
                        $created++;
                    }
                    DB::table(I05OutletPaymentMappingService::AUDIT_TABLE)->insert([
                        'id' => (string) Str::ulid(), 'entity' => 'PAYMENT', 'entity_id' => $id,
                        'action' => $old ? 'UPDATED' : 'CREATED',
                        'before_value' => $old ? json_encode((array) $old, JSON_UNESCAPED_UNICODE) : null,
                        'after_value' => json_encode($record, JSON_UNESCAPED_UNICODE),
                        'actor_user_id' => $actor, 'created_at' => now(),
                    ]);
                }
            }
            return ['contract' => self::CONTRACT, 'status' => 'MAPPING_UPSERT_APPLIED',
                'created' => $created, 'updated' => $updated, 'unchanged' => $unchanged,
                'journal_writes' => 0, 'legacy_settlement_mapping_writes' => 0, 'spatie_writes' => 0,
                'posting_armed' => false, 'production_readiness' => self::GATE];
        }, 3);
    }

    private function normalize(string $company, array $input, array $allowed, ?\Illuminate\Support\Collection $locked = null): array
    {
        $outlets = array_values(array_unique(array_map(fn ($r) => (string) ($r['outlet_id'] ?? ''), $input)));
        if (array_diff($outlets, $allowed)) abort(403, 'Outlet di luar akses Finance/Bank Anda.');
        $methods = array_values(array_unique(array_map(fn ($r) => (string) ($r['payment_method_id'] ?? ''), $input)));
        $aliases = DB::table(I05OutletPaymentMappingService::ALIAS_TABLE)
            ->where('company_code', $company)->whereIn('outlet_id', $outlets)
            ->where('is_active', true)->get(['outlet_id', 'company_outlet_code'])->keyBy('outlet_id');
        $activeMethods = I05OutletPaymentScope::forOutlets($outlets)
            ->whereIn('pm.id', $methods)->get(['opm.outlet_id', 'pm.id', 'pm.name', 'pm.type']);
        $byPayment = [];
        foreach ($activeMethods as $m) $byPayment[$m->outlet_id][$m->id] = $m;
        $codes = [];
        foreach ($input as $r) foreach (array_keys(self::FIELDS) as $key) {
            $v = trim((string) ($r[$key] ?? ''));
            if ($v !== '') $codes[] = $v;
        }
        $coas = DB::table(I03CanonicalCoaService::MASTER)->where('company_code', $company)
            ->where('workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256)
            ->where('is_postable', true)->where('is_header', false)->where('is_active', true)
            ->whereIn('code', array_unique($codes))->get(['id', 'code', 'name'])->keyBy('code');
        $oldRows = $locked ?? DB::table(I05OutletPaymentMappingService::MAP_TABLE)
            ->where('company_code', $company)->whereIn('outlet_id', $outlets)
            ->whereIn('payment_method_id', $methods)->get();
        $old = [];
        foreach ($oldRows as $r) $old[$r->outlet_id][$r->payment_method_id][$r->mapping_role] = $r;
        $seen = []; $result = [];
        foreach ($input as $i => $raw) {
            $row = []; $errors = [];
            foreach (I08SettlementMappingXlsxReader::HEADERS as $key) {
                $row[$key] = trim((string) ($raw[$key] ?? ''));
            }
            $row['company_code'] = strtoupper($row['company_code']);
            $row['outlet_alias'] = strtoupper($row['outlet_alias']);
            $row['is_active'] = strtoupper($row['is_active']);
            if ($row['company_code'] !== $company) $errors[] = 'PT_MISMATCH';
            if (! in_array($row['outlet_id'], $allowed, true)) $errors[] = 'OUTLET_NOT_ALLOWED';
            $alias = $aliases->get($row['outlet_id']);
            if (!$alias || (string) $alias->company_outlet_code !== $row['outlet_alias']) $errors[] = 'OUTLET_ALIAS_CHANGED_OR_MISSING';
            $m = $byPayment[$row['outlet_id']][$row['payment_method_id']] ?? null;
            if (!$m) $errors[] = 'PAYMENT_METHOD_NOT_ACTIVE_FOR_OUTLET';
            if ($m && ($row['payment_method_name'] !== (string) $m->name
                || strtoupper($row['payment_type']) !== strtoupper((string) $m->type))) {
                $errors[] = 'PAYMENT_NAME_OR_TYPE_CHANGED';
            }
            if (strtoupper((string) ($m?->type ?? '')) === 'CASH') $errors[] = 'CASH_NOT_A_BANK_SETTLEMENT_METHOD';
            if (! in_array($row['is_active'], ['YES', 'NO'], true)) $errors[] = 'IS_ACTIVE_MUST_BE_YES_OR_NO';
            if (mb_strlen($row['notes']) > 500) $errors[] = 'NOTES_TOO_LONG';
            $key = $row['outlet_id'].'|'.$row['payment_method_id'];
            if (isset($seen[$key])) $errors[] = 'DUPLICATE_NATURAL_KEY_IN_FILE';
            $seen[$key] = true;
            $found = [];
            foreach (self::FIELDS as $field => $role) {
                $coa = $coas->get($row[$field]);
                if ($row[$field] === '' || !$coa) {
                    $errors[] = 'CANONICAL_COA_MISSING_OR_NOT_POSTABLE:'.$field;
                    continue;
                }
                $found[$field] = $coa;
                if ($m && $alias) {
                    try {
                        $this->i05->validateAccountRole($role, (string) $coa->code, (string) $coa->name,
                            (string) $alias->company_outlet_code, $m);
                    } catch (ValidationException $e) {
                        $errors[] = 'INVALID_ROLE_OR_PAYMENT_OUTLET:'.$field;
                    }
                }
            }
            if (count($found) === count(self::FIELDS) && $m) {
                $this->crossRoleChecks($found, $m, $errors);
            }
            $current = $old[$row['outlet_id']][$row['payment_method_id']] ?? [];
            $row['_base_revision'] = self::revision($current);
            $changes = []; $create = false;
            foreach (self::FIELDS as $field => $role) {
                $previous = $current[$role] ?? null;
                $proposed = $found[$field] ?? null;
                if (!$previous) $create = true;
                $active = $row['is_active'] === 'YES';
                if (!$previous || !$proposed || (string) $previous->canonical_coa_id !== (string) $proposed->id
                    || (bool) $previous->is_active !== $active
                    || ($row['notes'] !== '' && (string) $previous->notes !== $row['notes'])) {
                    $changes[] = $role;
                }
            }
            $result[] = ['row_no' => (int) ($raw['_excel_row'] ?? $i + 2),
                'company_code' => $company, 'outlet_alias' => $row['outlet_alias'],
                'payment_method_name' => $row['payment_method_name'],
                'payment_type' => $row['payment_type'],
                'status' => $errors ? 'ERROR' : (!$changes ? 'UNCHANGED' : ($create ? 'CREATE' : 'UPDATE')),
                'errors' => array_values(array_unique($errors)), 'changed_roles' => $changes,
                'signed_row' => $row, 'coas' => $found];
        }
        return $result;
    }

    private function crossRoleChecks(array $accounts, object $method, array &$errors): void
    {
        $bank = strtoupper((string) $accounts['bank_coa_code']->name);
        $admin = (string) $accounts['admin_coa_code']->code;
        $bankType = str_contains($bank, 'BCA') ? '9010201' : (str_contains($bank, 'BRI') ? '9010202'
            : (str_contains($bank, 'MANDIRI') ? '9010203' : ''));
        if ($bankType === '' || $admin !== $bankType) $errors[] = 'BANK_AND_ADMIN_FEE_MISMATCH';
        $type = strtoupper((string) $method->type); $name = strtolower((string) $method->name);
        $mdr = (string) $accounts['mdr_coa_code']->code;
        if (($type === 'QRIS' || str_contains($name, 'qris')) && $mdr !== '6030301') {
            $errors[] = 'QRIS_MDR_MUST_BE_6030301';
        } elseif ((in_array($type, ['CARD', 'EDC'], true) || str_contains($name, 'edc')) && $mdr !== '6030302') {
            $errors[] = 'EDC_MDR_MUST_BE_6030302';
        } elseif (! in_array($type, ['CARD','EDC','QRIS'], true) && !str_contains($name,'edc')
            && !str_contains($name,'qris') && !in_array($mdr, ['6030303','6030304','6030305','6030306','6030307'], true)) {
            $errors[] = 'PLATFORM_MDR_ACCOUNT_REVIEW_REQUIRED';
        }
    }

    private static function revision(array $rows): string
    {
        $state = [];
        foreach (self::FIELDS as $role) {
            $r = $rows[$role] ?? null;
            $state[] = $r ? [(string) $r->id, (string) $r->canonical_coa_id,
                (bool) $r->is_active, (string) ($r->notes ?? ''), (string) $r->updated_at] : null;
        }
        return hash('sha256', json_encode($state, JSON_UNESCAPED_UNICODE));
    }

    private function token(string $company, string $actor, int $issued, array $rows): string
    {
        $secret = (string) config('app.key');
        if ($secret === '' || $secret === 'base64:') {
            throw ValidationException::withMessages(['security' => ['APP_KEY Laravel belum tersedia, import tidak boleh dilakukan.']]);
        }
        $json = json_encode(['v'=>1,'company'=>$company,'actor'=>$actor,'time'=>$issued,'rows'=>$rows],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return hash_hmac('sha256', $json, $secret);
    }
}
