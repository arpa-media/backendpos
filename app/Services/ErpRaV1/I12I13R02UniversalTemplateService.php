<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Services\Finance\CompanyCoaAccountResolver;
use App\Services\ErpV11\I05OutletPaymentScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * One company-scoped template store, including Policy B roles already used by HF04.
 * No PR/PO/GP/GL writes. Future posting adapters consume resolveDefaults().
 */
final class I12I13R02UniversalTemplateService
{
    private const MAP = 'finance_pd_v2_policy_b_maps';
    private const AUDIT = 'erp_ra_i12_i13_r03_scope_audits';
    private const PR_CATEGORIES = ['PURCHASE', 'ASSET', 'SERVICE', 'TRANSPORT_ACCOMMODATION', 'RESEARCH_TRAINING'];
    private const BANK_ROLES = ['BANK_CASH', 'RB_BANK', 'TR_BANK', 'SET_BANK', 'REC_BANK', 'OS_BANK', 'PAY_BANK', 'IB_BANK', 'EXP_BANK'];
    private const OUTLET_PROCESSES = ['TREASURY', 'BANK_SETTLEMENT', 'RECONCILIATION',
        'OUTLET_SHOPPING', 'STOCK_REQUEST', 'PAYROLL', 'INCENTIVE_BONUS', 'EXPENSE_REPORT', 'COGS'];
    private const PAYMENT_PROCESSES = ['BANK_SETTLEMENT', 'RECONCILIATION'];
    private const PROCESSES = [
        'PURCHASE_ORDER' => [
            'label' => 'Purchase Order / Pengajuan Dana',
            'categories' => self::PR_CATEGORIES,
            'roles' => [
                'AP_PO' => ['label' => 'Utang Pembelian', 'types' => ['LIABILITY']],
                // ERP_RA_V1_I20C: bank paid before recognized AP.
                'PO_PREPAYMENT' => ['label' => 'Uang Muka Pembelian', 'types' => ['ASSET']],
                'PO_COST_OR_ASSET' => ['label' => 'Biaya / Aset Pembelian', 'types' => ['ASSET', 'EXPENSE', 'OTHER_EXPENSE', 'COGS']],
                'BANK_CASH' => ['label' => 'Bank Pembayaran', 'types' => ['ASSET']],
                'PUR_TAX_INPUT' => ['label' => 'Pajak Masukan', 'types' => ['ASSET', 'TAX']],
                'PUR_TAX_WITHHELD' => ['label' => 'Pajak Dipotong', 'types' => ['LIABILITY', 'TAX']],
                'PUR_DISCOUNT' => ['label' => 'Diskon / Potongan', 'types' => ['EXPENSE', 'OTHER_EXPENSE', 'REVENUE', 'OTHER_INCOME', 'ASSET']],
            ],
        ],
        'REIMBURSE' => [
            'label' => 'Reimburse',
            'categories' => self::PR_CATEGORIES,
            'roles' => [
                'RB_AP' => ['label' => 'Utang Reimburse', 'types' => ['LIABILITY']],
                'RB_EXPENSE' => ['label' => 'Biaya / Aset Reimburse', 'types' => ['ASSET', 'EXPENSE', 'OTHER_EXPENSE', 'COGS']],
                'RB_BANK' => ['label' => 'Bank Pembayaran', 'types' => ['ASSET']],
                'RB_TAX' => ['label' => 'Pajak Reimburse', 'types' => ['ASSET', 'LIABILITY', 'TAX']],
                'RB_DISCOUNT' => ['label' => 'Potongan / Diskon', 'types' => ['EXPENSE', 'OTHER_EXPENSE', 'REVENUE']],
            ],
        ],
        'TREASURY' => [
            'label' => 'Treasury / Pembayaran',
            'categories' => ['BANK_OUT', 'BANK_IN', 'CASH_OUT', 'CASH_IN', 'TRANSFER', 'ADVANCE', 'REIMBURSE'],
            'roles' => [
                'TR_BANK' => ['label' => 'Bank', 'types' => ['ASSET']],
                'TR_CASH' => ['label' => 'Kas', 'types' => ['ASSET']],
                'TR_CLEARING' => ['label' => 'Akun Penampung', 'types' => ['ASSET', 'LIABILITY']],
                'TR_FEE' => ['label' => 'Biaya Administrasi', 'types' => ['EXPENSE', 'OTHER_EXPENSE']],
                'TR_TAX' => ['label' => 'Pajak / Potongan', 'types' => ['ASSET', 'LIABILITY', 'TAX']],
            ],
        ],
        'BANK_SETTLEMENT' => [
            'label' => 'Bank Settlement',
            'categories' => ['EDC', 'QRIS', 'BANK_TRANSFER', 'E_WALLET', 'MDR', 'CHARGEBACK', 'REFUND'],
            'roles' => [
                'SET_CLEARING' => ['label' => 'Settlement Clearing', 'types' => ['ASSET', 'LIABILITY']],
                'SET_BANK' => ['label' => 'Bank Penerima', 'types' => ['ASSET']],
                'SET_FEE' => ['label' => 'Biaya MDR', 'types' => ['EXPENSE', 'OTHER_EXPENSE']],
                'SET_ADMIN' => ['label' => 'Biaya Administrasi', 'types' => ['EXPENSE', 'OTHER_EXPENSE']],
                'SET_TAX' => ['label' => 'Pajak Settlement', 'types' => ['ASSET', 'LIABILITY', 'TAX']],
                'SET_DISCOUNT' => ['label' => 'Diskon / Potongan', 'types' => ['EXPENSE', 'OTHER_EXPENSE', 'REVENUE']],
            ],
        ],
        'RECONCILIATION' => [
            'label' => 'Reconciliation',
            'categories' => ['BANK', 'CASH', 'SETTLEMENT', 'PAYMENT_GATEWAY'],
            'roles' => [
                'REC_BANK' => ['label' => 'Bank', 'types' => ['ASSET']],
                'REC_CLEARING' => ['label' => 'Akun Penampung', 'types' => ['ASSET', 'LIABILITY']],
                'REC_VARIANCE' => ['label' => 'Selisih Rekonsiliasi', 'types' => ['EXPENSE', 'OTHER_EXPENSE', 'REVENUE', 'OTHER_INCOME']],
                'REC_FEE' => ['label' => 'Biaya Bank', 'types' => ['EXPENSE', 'OTHER_EXPENSE']],
            ],
        ],
        'OUTLET_SHOPPING' => [
            'label' => 'Outlet Shopping',
            'categories' => ['GOODS', 'SERVICE', 'ASSET', 'OPERATING_EXPENSE'],
            'roles' => [
                'OS_COST' => ['label' => 'Biaya / Aset', 'types' => ['ASSET', 'EXPENSE', 'OTHER_EXPENSE', 'COGS']],
                'OS_BANK' => ['label' => 'Bank Pembayaran', 'types' => ['ASSET']],
                'OS_AP' => ['label' => 'Utang Pembelian', 'types' => ['LIABILITY']],
                'OS_TAX' => ['label' => 'Pajak Masukan', 'types' => ['ASSET', 'TAX']],
                'OS_DISCOUNT' => ['label' => 'Diskon / Potongan', 'types' => ['EXPENSE', 'OTHER_EXPENSE', 'REVENUE']],
            ],
        ],
        'STOCK_REQUEST' => [
            'label' => 'Stock Request',
            'categories' => ['MATERIAL', 'FINISHED_GOODS', 'CONSUMABLE', 'OTHER'],
            'roles' => [
                'SR_INVENTORY' => ['label' => 'Persediaan', 'types' => ['ASSET']],
                'SR_COST' => ['label' => 'Beban / HPP', 'types' => ['EXPENSE', 'OTHER_EXPENSE', 'COGS']],
                'SR_VARIANCE' => ['label' => 'Selisih Persediaan', 'types' => ['EXPENSE', 'OTHER_EXPENSE', 'COGS', 'ASSET']],
            ],
        ],
        'PAYROLL' => [
            'label' => 'Payroll',
            'categories' => ['REGULAR', 'ADJUSTMENT', 'THR', 'BACKPAY'],
            'roles' => [
                'PAY_SAL_EXPENSE' => ['label' => 'Beban Gaji', 'types' => ['EXPENSE']],
                'PAY_SAL_PAYABLE' => ['label' => 'Utang Gaji', 'types' => ['LIABILITY']],
                'PAY_PPH21' => ['label' => 'Utang PPh21', 'types' => ['LIABILITY']],
                'PAY_BPJS_EMP' => ['label' => 'Utang BPJS', 'types' => ['LIABILITY']],
                'PAY_CASHBON_REC' => ['label' => 'Piutang Cashbon', 'types' => ['ASSET']],
                'PAY_DEDUCTION_CLEAR' => ['label' => 'Penampung Potongan', 'types' => ['ASSET', 'LIABILITY']],
                'PAY_BANK' => ['label' => 'Bank Pembayaran', 'types' => ['ASSET']],
            ],
        ],
        'INCENTIVE_BONUS' => [
            'label' => 'Incentive / Bonus',
            'categories' => ['INCENTIVE', 'BONUS', 'KPI', 'THR', 'OVERTIME'],
            'roles' => [
                'IB_EXPENSE' => ['label' => 'Beban Insentif / Bonus', 'types' => ['EXPENSE']],
                'IB_PAYABLE' => ['label' => 'Utang Insentif / Bonus', 'types' => ['LIABILITY']],
                'IB_TAX' => ['label' => 'PPh21 / Pajak', 'types' => ['LIABILITY']],
                'IB_BANK' => ['label' => 'Bank Pembayaran', 'types' => ['ASSET']],
                'IB_DEDUCTION' => ['label' => 'Potongan', 'types' => ['ASSET', 'LIABILITY']],
            ],
        ],
        'EXPENSE_REPORT' => [
            'label' => 'Expense Report',
            'categories' => ['OPERATIONAL', 'TRAVEL', 'ENTERTAINMENT', 'UTILITIES', 'PETTY_CASH', 'GENERAL'],
            'roles' => [
                'EXP_COST' => ['label' => 'Beban Operasional', 'types' => ['EXPENSE', 'OTHER_EXPENSE', 'COGS']],
                'EXP_PETTY_CASH' => ['label' => 'Kas Kecil', 'types' => ['ASSET']],
                'EXP_BANK' => ['label' => 'Bank Pembayaran', 'types' => ['ASSET']],
                'EXP_PAYABLE' => ['label' => 'Utang Biaya', 'types' => ['LIABILITY']],
                'EXP_TAX' => ['label' => 'Pajak Masukan / Potongan', 'types' => ['ASSET', 'LIABILITY']],
            ],
        ],
        'COGS' => [
            'label' => 'COGS / HPP',
            'categories' => ['COGS', 'VARIANCE', 'SPOIL', 'RECLASS', 'BAR', 'KITCHEN', 'SNACK', 'OTHER'],
            'roles' => [
                'HPP_INVENTORY' => ['label' => 'Persediaan', 'types' => ['ASSET']],
                'HPP_COST' => ['label' => 'Harga Pokok Penjualan', 'types' => ['COGS', 'EXPENSE']],
                'HPP_VARIANCE_LOSS' => ['label' => 'Selisih / Susut', 'types' => ['COGS', 'EXPENSE', 'OTHER_EXPENSE']],
                'HPP_VARIANCE_GAIN' => ['label' => 'Koreksi Selisih', 'types' => ['OTHER_INCOME', 'REVENUE', 'EXPENSE']],
                'HPP_SPOIL' => ['label' => 'Spoilage', 'types' => ['COGS', 'EXPENSE', 'OTHER_EXPENSE']],
                'HPP_REVENUE' => ['label' => 'Pendapatan Reklasifikasi', 'types' => ['REVENUE', 'OTHER_INCOME']],
            ],
        ],
    ];

    public function __construct(
        private readonly I12I13FinanceAuthority $rights,
        private readonly CompanyCoaAccountResolver $coaResolver,
    ) {}

    private static function ready(bool $write): void
    {
        foreach ([self::MAP, 'finance_v11_company_coas', 'finance_treasury_accounts',
            'finance_companies', 'finance_general_postings', 'finance_outlet_company_mappings',
            'outlets', 'payment_methods', 'outlet_payment_method'] as $table) {
            if (!Schema::hasTable($table)) {
                throw ValidationException::withMessages(['setup' => ['Master Finance belum tersedia: '.$table]]);
            }
        }
        if ($write && (!Schema::hasTable(self::AUDIT) || !Schema::hasColumn(self::MAP, 'payment_method_id'))) {
            throw ValidationException::withMessages(['setup' => ['Jalankan migrasi mapping scope I12–I13-R03 dahulu.']]);
        }
    }

    private static function company(string $input): string
    {
        $company = strtoupper(trim($input));
        if (!in_array($company, ['BKJB', 'MDMF'], true)
            || !DB::table('finance_companies')->where('code', $company)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['company_code' => ['Perusahaan Finance tidak tersedia.']]);
        }
        return $company;
    }

    private static function process(string $input): string
    {
        $code = strtoupper(trim($input));
        if (!array_key_exists($code, self::PROCESSES)) {
            throw ValidationException::withMessages(['process_code' => ['Proses belum tersedia.']]);
        }
        return $code;
    }

    private static function category(string $process, string $input): string
    {
        $code = strtoupper(trim($input));
        if ($code === '') $code = 'ALL';
        if ($code !== 'ALL' && !in_array($code, self::PROCESSES[$process]['categories'], true)) {
            throw ValidationException::withMessages(['category_code' => ['Kategori tidak tersedia untuk proses ini.']]);
        }
        return $code;
    }

    private static function role(string $process, string $input): string
    {
        $role = strtoupper(trim($input));
        if (!array_key_exists($role, self::PROCESSES[$process]['roles'])) {
            throw ValidationException::withMessages(['role' => ['Peran akun tidak termasuk proses terpilih.']]);
        }
        return $role;
    }

    private static function bank(string $company, string $bank): void
    {
        if ($bank === '') return;
        if (!DB::table('finance_treasury_accounts')->where('id', $bank)
            ->where('company_code', $company)->where('account_type', 'BANK')->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['treasury_account_id' => ['Rekening aktif tidak tersedia pada PT ini.']]);
        }
    }

    /** V11 asset typing alone cannot distinguish cash/bank from inventory or advances. */
    private static function isCashOrBankAsset(array $coa): bool
    {
        if (($coa['account_type'] ?? '') !== 'ASSET') return false;
        $name = strtoupper((string) ($coa['account_name'] ?? ''));
        return preg_match('/\b(?:BANK|BCA|BRI|BNI|MANDIRI|CIMB|PERMATA|OCBC|DANAMON|PANIN|MAYBANK|KAS|CASH|GOPAY|OVO|SHOPEEPAY)\b/u', $name) === 1;
    }

    private static function validatePurchaseSemantics(string $process, string $role, string $company,
        string $bank, array $coa): void
    {
        if (!in_array($process, ['PURCHASE_ORDER', 'REIMBURSE'], true)) return;
        if (in_array($role, ['PO_COST_OR_ASSET', 'RB_EXPENSE', 'PO_PREPAYMENT'], true)) {
            if (self::isCashOrBankAsset($coa)) {
                throw ValidationException::withMessages(['company_coa_id' =>
                    ['Akun Bank/Kas tidak boleh dipakai sebagai biaya, aset pembelian, atau uang muka.']]);
            }
            if ($role === 'PO_PREPAYMENT'
                && preg_match('/UANG\s+MUKA|ADVANCE|PREPAYMENT/iu', (string) $coa['account_name']) !== 1) {
                throw ValidationException::withMessages(['company_coa_id' =>
                    ['PO_PREPAYMENT wajib akun Uang Muka Pembelian, bukan aset lain.']]);
            }
            if (in_array($role, ['PO_COST_OR_ASSET', 'RB_EXPENSE'], true)
                && ($coa['account_type'] ?? '') === 'ASSET'
                && preg_match('/UANG\s+MUKA|PIUTANG|RECEIVABLE|CLEARING|KLIRING/iu',
                    (string) $coa['account_name']) === 1) {
                throw ValidationException::withMessages(['company_coa_id' =>
                    ['Uang muka, piutang, dan clearing bukan akun biaya/aset yang dibeli.']]);
            }
            if (strtoupper((string) $coa['normal_balance']) !== 'DEBIT') {
                throw ValidationException::withMessages(['company_coa_id' =>
                    ['Akun biaya/aset/uang muka wajib memiliki saldo normal debit.']]);
            }
        }
        if (in_array($role, ['BANK_CASH', 'RB_BANK'], true) && $bank !== '') {
            if (!self::isCashOrBankAsset($coa)) {
                throw ValidationException::withMessages(['company_coa_id' =>
                    ['Mapping pembayaran per rekening harus menggunakan CoA bank V11.']]);
            }
            // Avoid the known BKJB BCA 1 -> BCA IDR 2 mix-up without guessing account numbers.
            $treasuryName = (string) DB::table('finance_treasury_accounts')
                ->where('company_code', $company)->where('id', $bank)->value('bank_name');
            preg_match('/\bBCA\s*(\d+)\b/iu', $treasuryName, $bankMatch);
            preg_match('/\bBCA\s*(?:IDR\s*)?(\d+)\b/iu', (string) $coa['account_name'], $coaMatch);
            if (isset($bankMatch[1]) && isset($coaMatch[1]) && $bankMatch[1] !== $coaMatch[1]) {
                throw ValidationException::withMessages(['company_coa_id' =>
                    ['Nomor alias rekening BCA di Treasury dan nama CoA V11 berbeda.']]);
            }
            if (DB::table(self::MAP)->where('company_code', $company)
                ->whereIn('role', ['BANK_CASH', 'RB_BANK'])
                ->where('v11_coa_id', $coa['company_coa_id'])
                ->where('is_active', true)->where('treasury_account_id', '<>', '')
                ->where('treasury_account_id', '<>', $bank)->exists()) {
                throw ValidationException::withMessages(['company_coa_id' =>
                    ['CoA V11 ini sudah dipakai rekening Treasury lain.']]);
            }
        }
    }

    /** Outlet is optional. Payment methods belong to exactly one outlet. */
    private static function scope(string $company, string $process, string $outlet, string $payment): void
    {
        if ($outlet !== '' && !in_array($process, self::OUTLET_PROCESSES, true)) {
            throw ValidationException::withMessages(['outlet_id' => ['Proses ini menggunakan template PT.']]);
        }
        if ($outlet !== '' && !DB::table('finance_outlet_company_mappings')->where('company_code', $company)
            ->where('outlet_id', $outlet)->where('is_active', true)
            ->where(static function ($q): void { $q->whereNull('effective_from')->orWhere('effective_from', '<=', now()->toDateString()); })
            ->where(static function ($q): void { $q->whereNull('effective_to')->orWhere('effective_to', '>=', now()->toDateString()); })
            ->exists()) {
            throw ValidationException::withMessages(['outlet_id' => ['Outlet tidak aktif atau tidak terdaftar pada PT ini.']]);
        }
        if ($payment !== '' && ($outlet === '' || !in_array($process, self::PAYMENT_PROCESSES, true)
            || !I05OutletPaymentScope::existsForOutlet($outlet, $payment))) {
            throw ValidationException::withMessages(['payment_method_id' => ['Payment Method harus aktif dan milik outlet yang dipilih.']]);
        }
    }

    /** Preserve exact R01/R02 PT key for all existing mappings. */
    private static function key(string $company, string $role, string $category, string $bank,
        string $outlet = '', string $payment = ''): string
    {
        $parts = [$company, $outlet !== '' ? $outlet : 'PT', $role, $category, $bank];
        if ($payment !== '') $parts[] = $payment;
        return hash('sha256', implode('|', $parts));
    }

    private static function coordinates(string $category, string $bank, string $outlet, string $payment): array
    {
        $category = $category === 'ALL' ? '' : $category;
        $scopes = [];
        if ($outlet !== '') {
            if ($payment !== '') $scopes[] = [$outlet, $payment];
            $scopes[] = [$outlet, ''];
        }
        $scopes[] = ['', ''];
        $seen = []; $result = [];
        foreach ($scopes as [$o, $p]) {
            foreach ([[$category, $bank], [$category, ''], ['', $bank], ['', '']] as [$c, $b]) {
                $k = implode('|', [$o, $p, $c, $b]);
                if (!isset($seen[$k])) { $seen[$k] = true; $result[] = [$c, $b, $o, $p]; }
            }
        }
        return $result;
    }

    /** Scoped default precedence: outlet+method, outlet, PT; then category/bank. */
    private static function resolved(string $company, string $role, string $category, string $bank,
        string $outlet = '', string $payment = ''): array
    {
        $selectedCategory = $category === 'ALL' ? '' : $category;
        $exactKey = self::key($company, $role, $selectedCategory, $bank, $outlet, $payment);
        $candidates = self::coordinates($category, $bank, $outlet, $payment);
        $keys = array_map(static fn (array $p): string => self::key($company, $role, $p[0], $p[1], $p[2], $p[3]), $candidates);
        $rows = DB::table(self::MAP)->where('company_code', $company)
            ->where('role', $role)->whereIn('mapping_key', $keys)->limit(17)->get();
        $byKey = $rows->keyBy('mapping_key');
        $exact = $byKey->get($exactKey);
        $effective = null; $source = 'UNMAPPED';
        foreach ($candidates as [$c, $b, $o, $p]) {
            $key = self::key($company, $role, $c, $b, $o, $p);
            $row = $byKey->get($key);
            if (!$row || !$row->is_active || (string) ($row->outlet_id ?? '') !== $o
                || (string) ($row->payment_method_id ?? '') !== $p
                || (string) $row->category_code !== $c || (string) $row->treasury_account_id !== $b) continue;
            $effective = $row;
            $source = $key === $exactKey ? 'EXACT' : 'INHERITED_DEFAULT';
            break;
        }
        if ($effective && !DB::table('finance_v11_company_coas')
            ->where('id', $effective->v11_coa_id)->where('company_code', $company)
            ->where('is_active', true)->where('is_postable', true)->where('is_header', false)->exists()) {
            $effective = null;
            $source = 'STALE_COA';
        }
        return [
            'role' => $role,
            'coa_id' => $exact && $exact->is_active ? (string) $exact->v11_coa_id : null,
            'revision' => $exact ? (int) $exact->revision : 0,
            'active' => $exact ? (bool) $exact->is_active : false,
            'effective_coa_id' => $effective ? (string) $effective->v11_coa_id : null,
            'source' => $source,
        ];
    }

    private static function roleMeta(string $process): array
    {
        $result = [];
        foreach (self::PROCESSES[$process]['roles'] as $code => $definition) {
            $result[] = ['code' => $code, 'label' => $definition['label'],
                'types' => $definition['types'], 'bank_scope' => in_array($code, self::BANK_ROLES, true)];
        }
        return $result;
    }

    public function catalog(Request $request, string $companyInput, string $processInput,
        string $categoryInput = 'ALL', string $bank = '', string $outlet = '', string $payment = ''): array
    {
        $this->rights->actor($request, false);
        self::ready(false);
        $company = self::company($companyInput);
        $process = self::process($processInput);
        $category = self::category($process, $categoryInput);
        if ($bank !== '') self::bank($company, $bank);
        self::scope($company, $process, $outlet, $payment);
        $accounts = DB::table('finance_v11_company_coas')->where('company_code', $company)
            ->where('is_active', true)->where('is_postable', true)->where('is_header', false)
            ->orderBy('code')->limit(1501)->get(['id', 'code', 'name', 'account_type']);
        if ($accounts->count() > 1500) {
            throw ValidationException::withMessages(['company_code' => ['Daftar akun melebihi batas yang dapat ditampilkan.']]);
        }
        // All PT Treasury BANK rows are visible. Inactive sources are marked, never selectable.
        // Never return raw account numbers in mapping endpoints.
        $banks = DB::table('finance_treasury_accounts')->where('company_code', $company)
            ->where('account_type', 'BANK')->orderBy('code')->limit(201)
            ->get(['id', 'code', 'name', 'bank_name', 'account_number', 'is_active']);
        if ($banks->count() > 200) {
            throw ValidationException::withMessages(['treasury_account_id' => ['Master rekening melebihi batas aman.']]);
        }
        $bankRows = $banks->map(static fn ($r): array => [
            'id' => $r->id, 'code' => $r->code, 'name' => $r->name,
            'bank_name' => $r->bank_name, 'active' => (bool) $r->is_active,
            'identity_complete' => trim((string) $r->bank_name) !== '' && trim((string) $r->account_number) !== '',
        ])->all();
        $outlets = [];
        if (in_array($process, self::OUTLET_PROCESSES, true)) {
            $outlets = DB::table('finance_outlet_company_mappings as m')
                ->join('outlets as o', 'o.id', '=', 'm.outlet_id')
                ->where('m.company_code', $company)->where('m.is_active', true)
                ->where(static function ($q): void { $q->whereNull('m.effective_from')->orWhere('m.effective_from', '<=', now()->toDateString()); })
                ->where(static function ($q): void { $q->whereNull('m.effective_to')->orWhere('m.effective_to', '>=', now()->toDateString()); })
                ->orderBy('o.name')->limit(251)->get(['o.id', 'o.name'])->all();
            if (count($outlets) > 250) {
                throw ValidationException::withMessages(['outlet_id' => ['Daftar outlet terlalu banyak.']]);
            }
        }
        $methods = [];
        if ($outlet !== '' && in_array($process, self::PAYMENT_PROCESSES, true)) {
            $methods = DB::table('outlet_payment_method as opm')
                ->join('payment_methods as pm', 'pm.id', '=', 'opm.payment_method_id')
                ->where('opm.outlet_id', $outlet)->where('opm.is_active', true)
                ->where('pm.is_active', true)->whereNull('pm.deleted_at')
                ->orderBy('pm.name')->limit(151)->get(['pm.id', 'pm.name', 'pm.type'])->all();
            if (count($methods) > 150) {
                throw ValidationException::withMessages(['payment_method_id' => ['Daftar payment method terlalu banyak.']]);
            }
        }
        $categories = array_values(array_unique(array_merge(['ALL'], self::PROCESSES[$process]['categories'])));
        $records = [];
        foreach (array_keys(self::PROCESSES[$process]['roles']) as $role) {
            $records[$role] = self::resolved($company, $role, $category,
                in_array($role, self::BANK_ROLES, true) ? $bank : '', $outlet, $payment);
        }
        return [
            'contract' => 'ERP-RA-V1-I12-I13-R03', 'company_code' => $company,
            'process_code' => $process, 'category_code' => $category,
            'outlet_id' => $outlet, 'payment_method_id' => $payment,
            'processes' => array_map(static fn (string $code, array $p): array =>
                ['code' => $code, 'label' => $p['label'], 'adapter_active' => false],
                array_keys(self::PROCESSES), array_values(self::PROCESSES)),
            'categories' => $categories, 'roles' => $records, 'role_options' => self::roleMeta($process),
            'banks' => $bankRows, 'accounts' => $accounts, 'outlets' => $outlets,
            'payment_methods' => $methods,
            'scope_options' => ['outlet_enabled' => in_array($process, self::OUTLET_PROCESSES, true),
                'payment_method_enabled' => in_array($process, self::PAYMENT_PROCESSES, true)],
            'scope' => $payment !== '' ? 'OUTLET_PAYMENT_TEMPLATE'
                : ($outlet !== '' ? 'OUTLET_TEMPLATE' : 'PT_TEMPLATE'),
            'request_id_required' => false,
            'drafts_created' => 0, 'gl_posted' => false,
            'writer_status' => 'HF05_I14_NOT_ACTIVATED',
        ];
    }

    public function save(Request $request, array $input): array
    {
        $actor = $this->rights->actor($request, true);
        self::ready(true);
        $company = self::company((string) $input['company_code']);
        $process = self::process((string) $input['process_code']);
        $category = self::category($process, (string) ($input['category_code'] ?? 'ALL'));
        $role = self::role($process, (string) $input['role']);
        $bank = trim((string) ($input['treasury_account_id'] ?? ''));
        $outlet = trim((string) ($input['outlet_id'] ?? ''));
        $payment = trim((string) ($input['payment_method_id'] ?? ''));
        if ($bank !== '' && !in_array($role, self::BANK_ROLES, true)) {
            throw ValidationException::withMessages(['treasury_account_id' => ['Rekening hanya untuk peran Bank.']]);
        }
        self::bank($company, $bank);
        self::scope($company, $process, $outlet, $payment);
        $coa = $this->coaResolver->activePostableAccount($company, (string) $input['company_coa_id']);
        if (!in_array($coa['account_type'], self::PROCESSES[$process]['roles'][$role]['types'], true)) {
            throw ValidationException::withMessages(['company_coa_id' => ['Jenis akun tidak cocok dengan peran yang dipilih.']]);
        }
        self::validatePurchaseSemantics($process, $role, $company, $bank, $coa);
        $storedCategory = $category === 'ALL' ? '' : $category;
        $key = self::key($company, $role, $storedCategory, $bank, $outlet, $payment);
        return DB::transaction(function () use ($actor, $company, $process, $role, $storedCategory,
            $bank, $outlet, $payment, $key, $coa, $input): array {
            $pt = DB::table('finance_companies')->where('code', $company)->lockForUpdate()->first(['is_active']);
            if (!$pt || !$pt->is_active) {
                throw ValidationException::withMessages(['company_code' => ['Perusahaan tidak aktif.']]);
            }
            if (in_array($role, ['BANK_CASH', 'RB_BANK'], true) && $bank !== ''
                && DB::table(self::MAP)->where('company_code', $company)
                    ->whereIn('role', ['BANK_CASH', 'RB_BANK'])
                    ->where('v11_coa_id', $coa['company_coa_id'])->where('is_active', true)
                    ->where('treasury_account_id', '<>', '')->where('treasury_account_id', '<>', $bank)
                    ->exists()) {
                throw ValidationException::withMessages(['company_coa_id' =>
                    ['CoA Bank V11 sudah terikat ke rekening Treasury lain.']]);
            }
            $old = DB::table(self::MAP)->where('mapping_key', $key)->lockForUpdate()->first();
            if ($old && ((string) $old->company_code !== $company || (string) ($old->outlet_id ?? '') !== $outlet
                || (string) $old->role !== $role || (string) $old->category_code !== $storedCategory
                || (string) $old->treasury_account_id !== $bank
                || (string) ($old->payment_method_id ?? '') !== $payment)) {
                throw ValidationException::withMessages(['mapping' => ['Kunci mapping tidak konsisten dengan scope.']]);
            }
            $revision = $old ? (int) $old->revision : 0;
            if ($revision !== (int) $input['expected_revision']) {
                throw ValidationException::withMessages(['expected_revision' => ['Template telah berubah. Muat ulang dahulu.']]);
            }
            if ($old && $old->is_active && (string) $old->v11_coa_id === (string) $coa['company_coa_id']) {
                return ['status' => 'UNCHANGED', 'revision' => $revision, 'database_writes' => 0];
            }
            if ($process === 'PURCHASE_ORDER' && DB::table('finance_general_postings')
                ->where('company_code', $company)->where('source_key', 'like', 'PURV2:POLICY_B_V1:%')
                ->whereIn('status', ['DRAFT', 'POSTED'])->exists()) {
                throw ValidationException::withMessages(['mapping' => ['Ada posting Policy B sebelumnya. Audit sebelum mengubah template Purchase.']]);
            }
            $next = $revision + 1;
            $changes = [
                'company_code' => $company, 'outlet_id' => $outlet !== '' ? $outlet : null,
                'category_code' => $storedCategory, 'role' => $role,
                'payment_method_id' => $payment !== '' ? $payment : null,
                'treasury_account_id' => $bank, 'v11_coa_id' => $coa['company_coa_id'],
                'revision' => $next, 'is_active' => true,
                'updated_by_user_id' => (string) $actor->getKey(), 'updated_at' => now(),
            ];
            if ($old) DB::table(self::MAP)->where('id', $old->id)->update($changes);
            else DB::table(self::MAP)->insert(['id' => (string) Str::ulid(),
                'mapping_key' => $key, 'created_at' => now()] + $changes);
            DB::table(self::AUDIT)->insert([
                'id' => (string) Str::ulid(), 'mapping_key' => $key,
                'company_code' => $company, 'process_code' => $process,
                'category_code' => $storedCategory, 'role' => $role,
                'outlet_id' => $outlet !== '' ? $outlet : null,
                'payment_method_id' => $payment !== '' ? $payment : null,
                'treasury_account_id' => $bank, 'previous_coa_id' => $old?->v11_coa_id,
                'new_coa_id' => $coa['company_coa_id'], 'revision' => $next,
                'actor_user_id' => (string) $actor->getKey(), 'action' => $old ? 'UPDATED' : 'CREATED',
                'created_at' => now(),
            ]);
            return ['status' => 'SAVED', 'revision' => $next, 'database_writes' => 2,
                'gp_drafts_created' => 0, 'gl_posted' => false];
        }, 3);
    }

    /** Internal-only CoA lookup; the I14-B active scope guard MUST run first. */
    public function effectiveForConsumer(string $company, string $process, string $role,
        string $outlet = '', string $category = 'ALL'): ?string
    {
        self::ready(false);
        $company = self::company($company);
        $process = self::process($process);
        $category = self::category($process, $category);
        $role = self::role($process, $role);
        self::scope($company, $process, $outlet, '');
        $row = self::resolved($company, $role, $category, '', $outlet, '');
        return $row['effective_coa_id'];
    }

    /** ERP_RA_V1_I20B: internal posting consumer, no public endpoint or impersonation.
     * Source authorization is guaranteed by PO issuance event or CLI operator.
     * Uses the same category fallback and postable company CoA as the Mapping CoA UI.
     */
    public function resolveForPostingSystem(string $companyInput, string $processInput,
        string $categoryInput, string $bank = '', string $outlet = '', string $payment = ''): array
    {
        self::ready(false);
        $company = self::company($companyInput);
        $process = self::process($processInput);
        $category = self::category($process, $categoryInput);
        self::bank($company, $bank);
        self::scope($company, $process, $outlet, $payment);
        $resolved = [];
        foreach (array_keys(self::PROCESSES[$process]['roles']) as $role) {
            $row = self::resolved($company, $role, $category,
                in_array($role, self::BANK_ROLES, true) ? $bank : '', $outlet, $payment);
            $resolved[$role] = ['company_coa_id' => $row['effective_coa_id'],
                'source' => $row['source'], 'role' => $role];
        }
        return ['company_code' => $company, 'process_code' => $process,
            'category_code' => $category, 'resolved_roles' => $resolved];
    }
    public function resolveDefaults(Request $request, string $companyInput,
        string $processInput, string $categoryInput, string $bank = '', string $outlet = '', string $payment = ''): array
    {
        $this->rights->actor($request, false);
        self::ready(false);
        $company = self::company($companyInput);
        $process = self::process($processInput);
        $category = self::category($process, $categoryInput);
        self::bank($company, $bank);
        self::scope($company, $process, $outlet, $payment);
        $resolved = [];
        foreach (array_keys(self::PROCESSES[$process]['roles']) as $role) {
            $row = self::resolved($company, $role, $category,
                in_array($role, self::BANK_ROLES, true) ? $bank : '', $outlet, $payment);
            $resolved[$role] = ['company_coa_id' => $row['effective_coa_id'],
                'source' => $row['source'], 'role' => $role];
        }
        return ['contract' => 'ERP-RA-V1-I12-I13-R03', 'company_code' => $company,
            'process_code' => $process, 'category_code' => $category,
            'outlet_id' => $outlet, 'payment_method_id' => $payment,
            'resolved_roles' => $resolved,
            'source' => $payment !== '' ? 'OUTLET_PAYMENT_TEMPLATE'
                : ($outlet !== '' ? 'OUTLET_TEMPLATE' : 'PT_TEMPLATE'),
            'request_id_required' => false, 'posting_writer_enabled' => false,
            'gp_drafts_created' => 0, 'gl_posted' => false];
    }
}
