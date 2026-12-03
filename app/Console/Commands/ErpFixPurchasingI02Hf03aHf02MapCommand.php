<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ErpRaV1\I12I13FinanceAuthority;
use App\Services\ErpRaV1\I12I13R02UniversalTemplateService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Per-request V11 mapping, delegated to the audited R02 writer; no GL bridges. */
final class ErpFixPurchasingI02Hf03aHf02MapCommand extends Command
{
    private const CONTRACT = 'ERP-FIX-POSTING-PURCHASING-I02-HF03A-HF02';
    private const TABLE = 'finance_pd_v2_policy_b_maps';

    protected $signature = 'erp:fix-purchasing-i02-hf03a-hf02-map
        {--company=BKJB : BKJB or MDMF}
        {--request= : Exact 26-character Pengajuan Dana ULID}
        {--cost-coa= : V11 account code for category-specific PO_COST_OR_ASSET}
        {--cost-nature= : OPERATING_EXPENSE, INVENTORY, or FIXED_ASSET}
        {--bank-coa= : V11 account code for the selected physical Treasury BANK}
        {--apply : Apply audited R02 mapping changes (default is READ_ONLY)}
        {--plan-id= : Exact 64-character SHA256 from the matching preview}
        {--actor-nisj= : Finance operator with Spatie and Access Matrix update permission}
        {--ack-cost-classification : Reviewed invoice/item substance versus V11 account}
        {--ack-bank-identity : Confirmed physical bank account against selected V11 bank}
        {--ack-production : Explicit approval for production mapping change}
        {--confirm= : Exact confirmation phrase returned by preview}
        {--json : Print JSON}';

    protected $description = 'HF02: preview/apply request-specific V11 PO cost and bank mapping via audited R02; no GP/GL writes.';

    public function handle(I12I13R02UniversalTemplateService $writer,
        I12I13FinanceAuthority $authority): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        $requestId = strtoupper(trim((string) $this->option('request')));
        $costCode = strtoupper(trim((string) $this->option('cost-coa')));
        $bankCode = strtoupper(trim((string) $this->option('bank-coa')));
        $costNature = strtoupper(trim((string) $this->option('cost-nature')));
        $apply = (bool) $this->option('apply');
        $result = ['contract' => self::CONTRACT,
            'mode' => $apply ? 'APPLY_MAPPING_ONLY' : 'READ_ONLY',
            'status' => 'SAFE_STOP', 'company_code' => $company, 'request_id' => $requestId,
            'database_writes' => 0, 'gp_drafts_created' => 0, 'gl_posted' => 0,
            'blockers' => [], 'warnings' => [], 'mappings' => []];

        try {
            if (!in_array($company, ['BKJB', 'MDMF'], true)
                || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $requestId) !== 1) {
                throw new InvalidArgumentException('PT atau request ULID tidak valid.');
            }
            foreach (['finance_v11_company_coas', self::TABLE, 'finance_companies',
                'finance_general_postings', 'finance_treasury_accounts', 'pur_v2_requests',
                'pur_v2_disbursements', 'erp_ra_i12_i13_r03_scope_audits'] as $table) {
                if (!Schema::hasTable($table)) throw new RuntimeException('Tabel belum ada: '.$table);
            }
            if (!Schema::hasColumn(self::TABLE, 'payment_method_id')) {
                throw new RuntimeException('Migrasi scoped-template R03 belum terpasang.');
            }
            $confirmed = 'MAP V11 '.$company.' '.$requestId;
            $result['confirm_phrase'] = $confirmed;
            if ($apply) {
                $plan = (string) $this->option('plan-id');
                if (preg_match('/^[a-f0-9]{64}$/D', $plan) !== 1
                    || !$this->option('ack-cost-classification')
                    || !$this->option('ack-bank-identity')
                    || !$this->option('ack-production')
                    || (string) $this->option('confirm') !== $confirmed) {
                    throw new InvalidArgumentException('Butuh plan-id preview, dua acknowledgement Finance, ack-production, dan confirm tepat.');
                }
                $nisj = trim((string) $this->option('actor-nisj'));
                if ($nisj === '') throw new InvalidArgumentException('actor-nisj wajib berisi user Finance aktif.');
                $users = User::query()->where('nisj', $nisj)->limit(2)->get();
                if ($users->count() !== 1) throw new RuntimeException('NISJ aktor harus unik.');
                $request = Request::create('/finance/mapping-coa', 'PUT');
                $request->setUserResolver(static fn (): User => $users->first());
                $authority->actor($request, true); // Spatie + Access Matrix + active user.
                $result = DB::transaction(function () use ($company, $requestId, $costCode,
                    $costNature, $bankCode, $plan, $request, $writer, $result): array {
                    $pt = DB::table('finance_companies')->where('code', $company)
                        ->lockForUpdate()->first(['is_active']);
                    if (!$pt || !$pt->is_active) throw new RuntimeException('Perusahaan tidak aktif.');
                    $checked = $this->inspect($company, $requestId, $costCode, $costNature, $bankCode);
                    if ($checked['status'] !== 'READY_TO_APPLY'
                        || $checked['plan_id'] !== $plan) {
                        throw new RuntimeException('SAFE_STOP: plan sudah berubah atau mapping belum valid. Jalankan preview ulang.');
                    }
                    $saved = [];
                    foreach ($checked['mappings'] as $row) {
                        $write = $writer->save($request, [
                            'company_code' => $company, 'process_code' => 'PURCHASE_ORDER',
                            'category_code' => $row['category'], 'role' => $row['role'],
                            'treasury_account_id' => $row['treasury_account_id'] ?: null,
                            'company_coa_id' => $row['v11_coa_id'],
                            'outlet_id' => null, 'payment_method_id' => null,
                            'expected_revision' => $row['current_revision'],
                        ]);
                        $saved[] = ['role' => $row['role'], 'category' => $row['category'],
                            'status' => $write['status'], 'revision' => $write['revision']];
                    }
                    $updated = count(array_filter($saved, static fn ($s) => $s['status'] === 'SAVED'));
                    return $checked + ['applied' => $saved, 'updated_rows' => $updated];
                }, 3);
                $result['mode'] = 'APPLY_MAPPING_ONLY';
                $result['status'] = 'APPLIED_MAPPING_ONLY_REVIEW_I20B_I20C';
                $result['plan_id'] = $plan;
                $result['mappings'] = $result['mappings'] ?: [];
                $result['applied'] = $result['applied'] ?? [];
                $result['updated_rows'] = $result['updated_rows'] ?? 0;
                // Re-read the independently computed result, not an old outer snapshot.
                $result['database_writes'] = 2 * (int) $result['updated_rows'];
                $result['next_step'] = 'Run HF01 diagnostic; then explicitly draft I20B and I20C when READY.';
            } else {
                $result = $this->inspect($company, $requestId, $costCode, $costNature, $bankCode);
            }
        } catch (Throwable $error) {
            $result['status'] = 'SAFE_STOP';
            $result['blockers'][] = $error->getMessage();
        }
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $result['status'] === 'SAFE_STOP' ? self::FAILURE : self::SUCCESS;
    }

    private function inspect(string $company, string $requestId, string $costCode,
        string $costNature, string $bankCode): array
    {
        $result = ['contract' => self::CONTRACT, 'mode' => 'READ_ONLY',
            'company_code' => $company, 'request_id' => $requestId,
            'database_writes' => 0, 'gp_drafts_created' => 0, 'gl_posted' => 0,
            'mappings' => [], 'blockers' => [], 'warnings' => [],
            'confirm_phrase' => 'MAP V11 '.$company.' '.$requestId];
        $source = DB::table('pur_v2_requests')->where('id', $requestId)
            ->where('company_code', $company)->where('mode', 'PENGAJUAN')
            ->first(['id', 'request_number', 'status', 'category_code']);
        if (!$source) throw new RuntimeException('Request Pengajuan Dana PT tidak ditemukan.');
        if ((string) $source->category_code !== 'PURCHASE') {
            throw new RuntimeException('HF02 CLI hanya untuk request kategori PURCHASE, tidak untuk kategori lain.');
        }
        $result['request_number'] = (string) $source->request_number;
        $result['source_status'] = (string) $source->status;
        if (!in_array((string) $source->status, ['PO_ISSUED', 'FUNDS_RELEASED'], true)) {
            $result['blockers'][] = 'STATUS_LIFECYCLE_OUT_OF_I20B_I20C_SCOPE';
        }
        foreach (['erp_ra_i20b_po_accrual_links', 'erp_ra_i20c_transfer_gp_links'] as $linkTable) {
            if (Schema::hasTable($linkTable)
                && DB::table($linkTable)->where('company_code', $company)
                    ->where('request_id', $requestId)->exists()) {
                $result['blockers'][] = 'ALREADY_STAGED_GP_REQUIRES_SEPARATE_REVIEW:'.$linkTable;
            }
        }
        $transfers = DB::table('pur_v2_disbursements')
            ->where('company_code', $company)->where('request_id', $requestId)->limit(2)->get();
        if ($transfers->count() !== 1 || !$transfers->first()->funding_treasury_account_id) {
            throw new RuntimeException('Tepat satu transfer dengan rekening Treasury wajib ada.');
        }
        $transfer = $transfers->first();
        if ((string) $source->status === 'FUNDS_RELEASED' && (string) $transfer->status !== 'RELEASED') {
            $result['blockers'][] = 'RELEASED_SOURCE_WITHOUT_RELEASED_TRANSFER';
        }
        $bankId = (string) $transfer->funding_treasury_account_id;
        $result['transfer_id'] = (string) $transfer->id;
        $bank = DB::table('finance_treasury_accounts')->where('id', $bankId)
            ->where('company_code', $company)->where('account_type', 'BANK')
            ->where('is_active', true)->first(['id', 'bank_name', 'account_number']);
        if (!$bank || trim((string) $bank->bank_name) === ''
            || preg_match('/^[0-9]{6,30}$/D', preg_replace('/\D/u', '', (string) $bank->account_number)) !== 1) {
            throw new RuntimeException('Rekening fisik Treasury belum aktif atau nomor rekening tidak valid.');
        }
        $result['bank'] = ['treasury_account_id' => $bankId, 'bank_name' => $bank->bank_name,
            'bank_number_valid' => true];
        $bankOthers = DB::table('finance_treasury_accounts')->where('account_type', 'BANK')
            ->where('is_active', true)->where('id', '<>', $bankId)
            ->limit(501)->get(['bank_name', 'account_number']);
        if ($bankOthers->count() > 500) throw new RuntimeException('Terlalu banyak rekening untuk uji duplikasi.');
        $bankNumber = preg_replace('/\D/u', '', (string) $bank->account_number);
        foreach ($bankOthers as $other) {
            if (preg_replace('/\D/u', '', (string) $other->account_number) === $bankNumber
                && strtoupper(trim((string) $other->bank_name)) === strtoupper(trim((string) $bank->bank_name))) {
                $result['blockers'][] = 'DUPLICATE_TREASURY_BANK_IDENTITY';
                break;
            }
        }
        $targets = [
            ['role' => 'PO_COST_OR_ASSET', 'category' => 'PURCHASE', 'treasury_account_id' => '', 'code' => $costCode],
            ['role' => 'BANK_CASH', 'category' => 'ALL', 'treasury_account_id' => $bankId, 'code' => $bankCode],
        ];
        if (!in_array($costNature, ['OPERATING_EXPENSE', 'INVENTORY', 'FIXED_ASSET'], true)) {
            $result['blockers'][] = 'Pilih --cost-nature=OPERATING_EXPENSE|INVENTORY|FIXED_ASSET dari substansi transaksi.';
        }
        if ($costCode === '') $result['blockers'][] = 'Isi --cost-coa dengan kode V11 yang tepat.';
        if ($bankCode === '') $result['blockers'][] = 'Isi --bank-coa dengan kode V11 milik rekening bank fisik.';
        $existingCore = DB::table(self::TABLE.' as m')
            ->join('finance_v11_company_coas as v', 'v.id', '=', 'm.v11_coa_id')
            ->where('m.company_code', $company)->where('m.is_active', true)
            ->whereIn('m.category_code', ['', 'PURCHASE'])->where('m.treasury_account_id', '')
            ->whereIn('m.role', ['AP_PO', 'PO_PREPAYMENT'])
            ->orderByDesc('m.category_code')
            ->get(['m.role', 'm.v11_coa_id', 'm.revision', 'm.category_code',
                'v.account_type', 'v.normal_balance', 'v.name']);
        $result['core_mappings'] = $existingCore->map(static fn ($r): array => [
            'role' => $r->role, 'category' => $r->category_code,
            'v11_coa_id' => $r->v11_coa_id, 'revision' => $r->revision,
        ])->all();
        foreach (['AP_PO', 'PO_PREPAYMENT'] as $role) {
            $r = $existingCore->firstWhere('role', $role);
            if (!$r || ($role === 'AP_PO' && ($r->account_type !== 'LIABILITY'
                    || strtoupper((string) $r->normal_balance) !== 'CREDIT'))
                || ($role === 'PO_PREPAYMENT' && ($r->account_type !== 'ASSET'
                    || strtoupper((string) $r->normal_balance) !== 'DEBIT'
                    || preg_match('/uang\s+muka/i', $r->name) !== 1))) {
                $result['blockers'][] = 'Mapping inti '.$role.' belum sesuai; review manual di /finance/mapping-coa.';
            }
        }
        foreach ($targets as $target) {
            $coa = $target['code'] === '' ? null : DB::table('finance_v11_company_coas')
                ->where('company_code', $company)->where('code', $target['code'])
                ->first(['id', 'code', 'name', 'account_type', 'normal_balance',
                    'is_active', 'is_postable', 'is_header', 'workbook_sha256']);
            $category = $target['category'] === 'ALL' ? '' : $target['category'];
            $key = hash('sha256', implode('|', [$company, 'PT', $target['role'], $category, $target['treasury_account_id']]));
            $old = DB::table(self::TABLE)->where('mapping_key', $key)->first();
            $issues = [];
            if (!$coa || !$coa->is_active || !$coa->is_postable || $coa->is_header) {
                $issues[] = 'V11_COA_NOT_ACTIVE_POSTABLE';
            } else {
                $name = strtoupper((string) $coa->name);
                $isBank = preg_match('/\b(?:BANK|BCA|BRI|BNI|MANDIRI|CIMB|PERMATA|OCBC|DANAMON|PANIN|MAYBANK|KAS|CASH)\b/u', $name) === 1;
                if (strtoupper((string) $coa->normal_balance) !== 'DEBIT') $issues[] = 'V11_ACCOUNT_NORMAL_BALANCE_NOT_DEBIT';
                if ($target['role'] === 'BANK_CASH') {
                    if ($coa->account_type !== 'ASSET' || !$isBank) $issues[] = 'BANK_ROLE_NOT_BANK_ASSET';
                    preg_match('/\bBCA\s*(\d+)\b/i', (string) $bank->bank_name, $bankMatch);
                    preg_match('/\bBCA\s*(?:IDR\s*)?(\d+)\b/i', $name, $coaMatch);
                    if (isset($bankMatch[1]) && (!isset($coaMatch[1]) || $bankMatch[1] !== $coaMatch[1])) {
                        $issues[] = 'BCA_BANK_ALIAS_NUMBER_MISMATCH';
                    }
                    if (DB::table(self::TABLE)->where('company_code', $company)
                        ->whereIn('role', ['BANK_CASH','RB_BANK'])
                        ->where('v11_coa_id', $coa->id)->where('is_active', true)
                        ->where('treasury_account_id', '<>', '')
                        ->where('treasury_account_id', '<>', $bankId)->exists()) {
                        $issues[] = 'V11_BANK_ALREADY_USED_BY_OTHER_TREASURY';
                    }
                } else {
                    if ($isBank || preg_match('/UANG\s+MUKA|PIUTANG|CLEARING|KLIRING/u', $name) === 1) {
                        $issues[] = 'COST_ACCOUNT_IS_BANK_ADVANCE_OR_CLEARING';
                    }
                    if ($costNature === 'OPERATING_EXPENSE'
                        && !in_array($coa->account_type, ['EXPENSE', 'OTHER_EXPENSE'], true)) {
                        $issues[] = 'EXPENSE_CLASSIFICATION_MISMATCH';
                    }
                    if ($costNature === 'INVENTORY'
                        && ($coa->account_type !== 'ASSET'
                            || preg_match('/PERSEDIAAN|INVENTORY|STOK|STOCK/u', $name) !== 1)) {
                        $issues[] = 'INVENTORY_CLASSIFICATION_MISMATCH';
                    }
                    if ($costNature === 'FIXED_ASSET'
                        && ($coa->account_type !== 'ASSET'
                            || preg_match('/ASET\s+TETAP|AKTIVA\s+TETAP|PERALATAN|MESIN|KENDARAAN|BANGUNAN/u', $name) !== 1)) {
                        $issues[] = 'FIXED_ASSET_CLASSIFICATION_MISMATCH';
                    }
                }
            }
            if ($old && ((string) $old->company_code !== $company || (string) $old->role !== $target['role']
                || (string) $old->category_code !== $category
                || (string) $old->treasury_account_id !== $target['treasury_account_id']
                || (string) ($old->outlet_id ?? '') !== '' || (string) ($old->payment_method_id ?? '') !== '')) {
                $issues[] = 'MAPPING_KEY_SCOPE_COLLISION';
            }
            foreach ($issues as $issue) $result['blockers'][] = $target['role'].':'.$issue;
            $result['mappings'][] = [
                'role' => $target['role'], 'category' => $target['category'],
                'treasury_account_id' => $target['treasury_account_id'],
                'coa_code' => $target['code'], 'coa_name' => $coa?->name,
                'account_type' => $coa?->account_type, 'v11_coa_id' => $coa?->id,
                'workbook_sha256' => $coa?->workbook_sha256,
                'current_coa_id' => $old?->v11_coa_id,
                'current_revision' => $old ? (int) $old->revision : 0,
                'action' => $old && $old->is_active && $old->v11_coa_id === $coa?->id ? 'UNCHANGED' : 'CHANGE',
                'issues' => $issues,
            ];
        }
        $result['warnings'][] = 'Preview bukan bukti rekening BCA 1 cocok dengan buku besar. Operator wajib mengecek identitas fisik rekening.';
        $result['warnings'][] = 'Kategori PURCHASE tidak otomatis berarti beban; klasifikasi persediaan/aset perlu dokumen pendukung.';
        $result['warnings'][] = 'Tanpa bridge legacy, tanpa perubahan GP/GL, tanpa posting otomatis.';
        $result['status'] = $result['blockers'] === [] ? 'READY_TO_APPLY' : 'NEEDS_REVIEW';
        $result['plan_id'] = hash('sha256', json_encode([
            self::CONTRACT, $company, $requestId, $source->status, $source->category_code,
            $costNature, $transfer->id, $transfer->status, $transfer->amount,
            $bankId, $bank->bank_name, hash('sha256', (string) $bank->account_number),
            $result['core_mappings'],
            $result['mappings'], $result['blockers'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        return $result;
    }
}
