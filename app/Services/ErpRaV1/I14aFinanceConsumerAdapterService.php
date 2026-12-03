<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Services\ErpV11\{I05OutletPaymentScope, I09CompanyCoaMappingService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;

/**
 * I14-A: read-only crosswalk from universal CoA templates into existing ERP V11 consumers.
 * Never writes an ERP V11 module map, GP DRAFT, accounting journal, or source document.
 * Live consumer switching and debit/credit source lineage remain I14-B.
 */
final class I14aFinanceConsumerAdapterService
{
    private const MODULES = [
        'PAYROLL' => ['table' => 'finance_v11_i13_payroll_maps', 'scope' => 'PT_FALLBACK', 'roles' => [
            'PAY_SAL_EXPENSE' => 'SALARY_EXPENSE', 'PAY_SAL_PAYABLE' => 'SALARY_PAYABLE',
            'PAY_PPH21' => 'PPH21_PAYABLE', 'PAY_BPJS_EMP' => 'BPJS_EMPLOYEE_PAYABLE',
            'PAY_CASHBON_REC' => 'CASHBON_RECEIVABLE', 'PAY_DEDUCTION_CLEAR' => 'OTHER_DEDUCTION_CLEARING',
            'PAY_BANK' => 'BANK_PAYMENT',
        ]],
        'INCENTIVE_BONUS' => ['table' => 'finance_v11_i13_payroll_maps', 'scope' => 'PT_FALLBACK', 'roles' => [
            'IB_EXPENSE' => 'BONUS_EXPENSE',
            // Other bonus legs are HR payroll context dependent; cannot assume I13 salary payable.
        ]],
        'EXPENSE_REPORT' => ['table' => 'finance_v11_i18_maps', 'scope' => 'OUTLET', 'roles' => [
            'EXP_COST' => 'OTHER_EXPENSE', 'EXP_PETTY_CASH' => 'PETTY_CASH', 'EXP_BANK' => 'BANK',
        ]],
        'COGS' => ['table' => 'finance_v11_i17_maps', 'scope' => 'OUTLET', 'roles' => [
            'HPP_INVENTORY' => 'INVENTORY', 'HPP_COST' => 'COGS_EXPENSE',
            'HPP_VARIANCE_LOSS' => 'VARIANCE_LOSS', 'HPP_VARIANCE_GAIN' => 'VARIANCE_GAIN',
            'HPP_SPOIL' => 'SPOIL_EXPENSE',
            // Revenue reclass in I17 is separated by category and I09, not a single HPP_REVENUE.
        ]],
        'OUTLET_SHOPPING' => ['table' => 'finance_v11_i16_maps', 'scope' => 'OUTLET', 'roles' => [
            'OS_COST' => 'INVENTORY', 'OS_AP' => 'SUPPLIER_AP',
            'OS_TAX' => 'INPUT_TAX', 'OS_BANK' => 'BANK',
            // Discount is not the same economic event as I16 PRICE_VARIANCE.
        ]],
        'STOCK_REQUEST' => ['table' => 'finance_v11_i15_account_maps', 'scope' => 'PT_FALLBACK', 'roles' => [
            'SR_INVENTORY' => 'INVENTORY',
            // APB transit/sales/COGS and buyer inventory are different PT ledgers.
        ]],
    ];
    private const I09 = [
        'BANK_SETTLEMENT' => [
            'SET_CLEARING' => 'PAYMENT_RECEIVABLE', 'SET_BANK' => 'PAYMENT_BANK',
            'SET_FEE' => 'PAYMENT_MDR_EXPENSE', 'SET_ADMIN' => 'PAYMENT_ADMIN_FEE',
        ],
        'RECONCILIATION' => [
            'REC_CLEARING' => 'PAYMENT_RECEIVABLE', 'REC_BANK' => 'PAYMENT_BANK',
            'REC_FEE' => 'PAYMENT_ADMIN_FEE',
        ],
    ];

    public function __construct(private readonly I12I13R02UniversalTemplateService $templates) {}

    private static function account(string $company, ?string $id): ?object
    {
        if (!$id) return null;
        return DB::table('finance_v11_company_coas')->where('company_code', $company)
            ->where('id', $id)->where('is_active', true)->where('is_header', false)
            ->where('is_postable', true)->first(['id', 'code', 'name', 'account_type']);
    }

    private static function bridge(string $company, string $id, string $code): array
    {
        $rows = DB::table('finance_v11_i10_coa_gl_bridges as bridge')
            ->join('finance_chart_of_accounts as ledger', 'ledger.id', '=', 'bridge.legacy_coa_id')
            ->where('bridge.company_code', $company)->where('bridge.v11_coa_id', $id)
            ->where('bridge.is_active', true)->where('ledger.is_active', true)
            ->where('ledger.is_postable', true)->limit(2)
            ->get(['bridge.legacy_coa_id', 'ledger.code']);
        if ($rows->count() !== 1 || (string) $rows[0]->code !== $code) {
            return ['status' => 'BRIDGE_NOT_READY', 'legacy_coa_id' => null];
        }
        return ['status' => 'BRIDGE_MATCHED', 'legacy_coa_id' => (string) $rows[0]->legacy_coa_id];
    }

    private static function moduleMapping(string $process, string $company, string $outlet,
        string $treasury, string $role): array
    {
        $module = self::MODULES[$process];
        if (!isset($module['roles'][$role])) return ['status' => 'NO_EQUIVALENT_CONSUMER_ROLE'];
        if (!Schema::hasTable($module['table'])) return ['status' => 'CONSUMER_TABLE_MISSING'];
        if ($module['scope'] === 'OUTLET' && $outlet === '') {
            return ['status' => 'OUTLET_SELECTION_REQUIRED'];
        }
        $alias = $module['roles'][$role];
        if ($process === 'OUTLET_SHOPPING' && $alias === 'BANK' && $treasury === '') {
            return ['status' => 'BANK_SELECTION_REQUIRED', 'consumer_role' => $alias];
        }
        $query = DB::table($module['table'])->where('company_code', $company)
            ->where('role', $alias)->where('is_active', true);
        if ($process === 'OUTLET_SHOPPING' && $alias === 'BANK') {
            $query->where('treasury_key', $treasury);
        }
        if ($outlet !== '') {
            $exact = (clone $query)->where('outlet_id', $outlet)->limit(2)->get(['v11_coa_id']);
            if ($exact->count() > 1) return ['status' => 'CONSUMER_MAPPING_AMBIGUOUS', 'consumer_role' => $alias];
            if ($exact->count() === 1) return ['status' => 'FOUND', 'consumer_role' => $alias,
                'consumer_coa_id' => (string) $exact[0]->v11_coa_id, 'scope' => 'OUTLET'];
        }
        if ($module['scope'] === 'PT_FALLBACK') {
            $pt = (clone $query)->whereNull('outlet_id')->limit(2)->get(['v11_coa_id']);
            if ($pt->count() > 1) return ['status' => 'CONSUMER_MAPPING_AMBIGUOUS', 'consumer_role' => $alias];
            if ($pt->count() === 1) return ['status' => 'FOUND', 'consumer_role' => $alias,
                'consumer_coa_id' => (string) $pt[0]->v11_coa_id, 'scope' => 'PT'];
        }
        return ['status' => 'CONSUMER_MAPPING_MISSING', 'consumer_role' => $alias];
    }

    private static function i09Mapping(string $process, string $company, string $outlet,
        string $payment, string $role): array
    {
        $alias = self::I09[$process][$role] ?? null;
        if ($alias === null) return ['status' => 'NO_EQUIVALENT_CONSUMER_ROLE'];
        if ($outlet === '' || $payment === '') return ['status' => 'PAYMENT_SCOPE_REQUIRED', 'consumer_role' => $alias];
        foreach (['finance_v11_coa_mappings', 'outlet_payment_method'] as $table) {
            if (!Schema::hasTable($table)) return ['status' => 'CONSUMER_TABLE_MISSING'];
        }
        if (!I05OutletPaymentScope::existsForOutlet($outlet, $payment)) {
            return ['status' => 'PAYMENT_NOT_ACTIVE_AT_OUTLET', 'consumer_role' => $alias];
        }
        $key = I09CompanyCoaMappingService::mappingKey($company, $outlet, $payment, $alias);
        $rows = DB::table('finance_v11_coa_mappings')->where('mapping_key', $key)
            ->where('company_code', $company)->where('outlet_id', $outlet)
            ->where('payment_method_id', $payment)->where('mapping_type', $alias)
            ->where('is_active', true)->limit(2)->get(['coa_id']);
        if ($rows->count() !== 1) return ['status' => 'CONSUMER_MAPPING_MISSING', 'consumer_role' => $alias];
        return ['status' => 'FOUND', 'consumer_role' => $alias,
            'consumer_coa_id' => (string) $rows[0]->coa_id, 'scope' => 'OUTLET_PAYMENT'];
    }

    private static function treasuryParity(string $company, string $bank, string $legacyId): array
    {
        if ($bank === '') return ['status' => 'BANK_SELECTION_REQUIRED'];
        $row = DB::table('finance_treasury_accounts')->where('company_code', $company)
            ->where('id', $bank)->where('account_type', 'BANK')->where('is_active', true)
            ->first(['finance_coa_id', 'bank_name', 'account_number']);
        if (!$row || trim((string) $row->bank_name) === '' || trim((string) $row->account_number) === '') {
            return ['status' => 'TREASURY_IDENTITY_INCOMPLETE'];
        }
        return ['status' => (string) $row->finance_coa_id === $legacyId ? 'PARITY' : 'TREASURY_BANK_DRIFT'];
    }

    public function inspect(Request $request, array $input): array
    {
        foreach (['finance_v11_i10_coa_gl_bridges', 'finance_chart_of_accounts',
            'finance_v11_company_coas'] as $table) {
            if (!Schema::hasTable($table)) {
                throw ValidationException::withMessages(['setup' => ['Finance CoA belum lengkap: '.$table]]);
            }
        }
        $company = $input['company_code'];
        $process = $input['process_code'];
        $outlet = $input['outlet_id'] ?? '';
        $payment = $input['payment_method_id'] ?? '';
        $bank = $input['treasury_account_id'] ?? '';
        // resolveDefaults() performs existing Finance Matrix∩Spatie + PT/outlet/payment validation.
        $resolved = $this->templates->resolveDefaults($request, $company, $process,
            $input['category_code'] ?? 'ALL', $bank, $outlet, $payment);
        $rows = [];
        $counts = ['total' => 0, 'mapped' => 0, 'bridge_ready' => 0, 'parity' => 0, 'drift' => 0, 'unmapped' => 0, 'needs_cutover' => 0];
        foreach ($resolved['resolved_roles'] as $role => $definition) {
            $counts['total']++;
            $id = $definition['company_coa_id'] ?? null;
            $coa = self::account($company, $id);
            $status = 'UNMAPPED';
            $bridge = ['status' => 'NOT_EVALUATED', 'legacy_coa_id' => null];
            $consumer = ['status' => 'NOT_EVALUATED'];
            if ($coa !== null) {
                $counts['mapped']++;
                $bridge = self::bridge($company, (string) $coa->id, (string) $coa->code);
                if ($bridge['status'] === 'BRIDGE_MATCHED') {
                    $counts['bridge_ready']++;
                    if (isset(self::MODULES[$process])) {
                        $consumer = self::moduleMapping($process, $company, $outlet, $bank, $role);
                    } elseif (isset(self::I09[$process])) {
                        $consumer = self::i09Mapping($process, $company, $outlet, $payment, $role);
                    } elseif ($process === 'TREASURY' && $role === 'TR_BANK') {
                        $consumer = self::treasuryParity($company, $bank, $bridge['legacy_coa_id']);
                    } else {
                        $consumer = ['status' => 'NO_EQUIVALENT_CONSUMER_ROLE'];
                    }
                    $match = $consumer['status'] === 'FOUND'
                        ? ((string) $consumer['consumer_coa_id'] === (string) $coa->id ? 'PARITY' : 'CONSUMER_MAPPING_DRIFT')
                        : $consumer['status'];
                    $status = $match;
                    if ($status === 'PARITY') $counts['parity']++;
                    elseif (str_contains($status, 'DRIFT')) $counts['drift']++;
                    else $counts['needs_cutover']++;
                } else {
                    $status = 'BRIDGE_NOT_READY';
                    $counts['needs_cutover']++;
                }
            } else $counts['unmapped']++;
            $rows[] = [
                'role' => $role, 'company_coa_id' => $coa?->id, 'coa_code' => $coa?->code,
                'coa_name' => $coa?->name, 'account_type' => $coa?->account_type,
                'template_source' => $definition['source'],
                'gl_bridge' => $bridge['status'], 'legacy_coa_id' => $bridge['legacy_coa_id'],
                'consumer_role' => $consumer['consumer_role'] ?? null,
                'consumer_status' => $consumer['status'], 'status' => $status,
            ];
        }
        $globalHolds = [];
        if ($process === 'STOCK_REQUEST') {
            $globalHolds[] = 'Transaksi Stock Request melibatkan APB dan PT pembeli; mapping lintas PT belum boleh di-alias otomatis.';
        }
        if ($process === 'BANK_SETTLEMENT') {
            $globalHolds[] = 'Parity MDR/admin terhadap finance_settlement_mappings dan tanggal settlement harus diverifikasi dari transaksi.';
        }
        if ($process === 'INCENTIVE_BONUS' || $process === 'EXPENSE_REPORT') {
            $globalHolds[] = 'Potongan, utang, dan pajak membutuhkan sumber aktual sebelum draft jurnal.';
        }
        $fingerprint = hash('sha256', json_encode([$company, $process, $input, $rows], JSON_THROW_ON_ERROR));
        return [
            'contract' => 'ERP-RA-V1-I14-A', 'mode' => 'READ_ONLY',
            'company_code' => $company, 'process_code' => $process,
            'category_code' => $input['category_code'] ?? 'ALL', 'outlet_id' => $outlet,
            'payment_method_id' => $payment, 'treasury_account_id' => $bank,
            'scope' => $resolved['source'], 'roles' => $rows, 'counts' => $counts,
            'fingerprint' => $fingerprint, 'holds' => $globalHolds,
            'consumer_cutover' => 'HOLD_I14B', 'posting_writer_enabled' => false,
            'gp_drafts_created' => 0, 'gl_posted' => false, 'database_writes' => 0,
            'next_step' => 'Perbaiki CoA/template dan module mapping yang drift; I14-B verifikasi transaksi, periode, dan GL parity sebelum cutover.',
        ];
    }

    public function assertCutoverNotEnabled(): never
    {
        throw ValidationException::withMessages(['posting' => [
            'I14-A hanya adapter read-only. Cutover dan POST consumer wajib melalui I14-B setelah sign-off.',
        ]]);
    }
}
