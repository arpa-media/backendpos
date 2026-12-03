<?php
/** Portable PHP test, no composer/vendor or DB needed. Run: php backend/tests/v19_i02_finance_mapping_policy.php */
require_once __DIR__ . '/../app/Services/Backoffice/V19FinanceCompanyScopePolicy.php';
use App\Services\Backoffice\V19FinanceCompanyScopePolicy as Policy;

function check(bool $ok, string $case): void {
    if (!$ok) { fwrite(STDERR, "FAIL: {$case}\n"); exit(1); }
    echo "PASS: {$case}\n";
}
$rows = [
    ['outlet_id' => 'outlet-1', 'company_code' => 'BKJB'],
    ['outlet_id' => 'outlet-2', 'company_code' => 'MDMF'],
    ['outlet_id' => 'outlet-3', 'company_code' => 'APB'],
];
$r = Policy::fromRows($rows, ['BKJB', 'MDMF', 'APB']);
check($r['company_codes'] === ['BKJB', 'MDMF', 'APB'], 'companies follow Finance mappings, not Squad assignment text');
check($r['outlet_ids_by_company']['MDMF'] === ['outlet-2'], 'outlet maps to exactly the Finance PT');
check(Policy::fromRows([['outlet_id' => 'outlet-1', 'company_code' => 'BKJB']], ['MDMF'])['company_codes'] === [], 'inactive Finance company is denied');
check(Policy::fromRows([['outlet_id' => 'outlet-1', 'company_code' => 'UNKNOWN']], ['BKJB'])['company_codes'] === [], 'unknown PT never granted');
check(Policy::fromRows([], ['BKJB', 'MDMF', 'APB'])['company_codes'] === [], 'no accessible outlets means no selectable PT');
$r = Policy::fromRows([
    ['outlet_id' => 'outlet-1', 'company_code' => 'BKJB'],
    ['outlet_id' => 'outlet-1', 'company_code' => 'MDMF'],
    ['outlet_id' => 'outlet-2', 'company_code' => 'APB'],
], ['BKJB', 'MDMF', 'APB']);
check($r['company_codes'] === ['APB'] && $r['outlet_ids_by_company']['BKJB'] === [], 'conflicting mappings fail closed per outlet');
check(count($r['unresolved']) === 1 && $r['unresolved'][0]['reason'] === 'finance_mapping_ambiguous_or_company_inactive', 'mapping conflicts produce diagnostics');
$r = Policy::fromRows([
    ['outlet_id' => 'outlet-1', 'company_code' => 'BKJB'],
    ['outlet_id' => 'outlet-1', 'company_code' => 'BKJB'],
], ['BKJB']);
check($r['outlet_ids_by_company']['BKJB'] === ['outlet-1'], 'repeated identical mapping does not duplicate outlet');
check(Policy::fromRows([['outlet_id' => 'outlet-3', 'company_code' => 'APB']], ['APB'])['company_codes'] === ['APB'], 'APB remains legal PT code (display renaming is I03)');
echo "V19-I02 FINANCE POLICY: ALL PASS\n";
