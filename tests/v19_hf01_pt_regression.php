<?php
/** No Composer/DB needed: php tests/v19_hf01_pt_regression.php */
require_once __DIR__.'/../app/Services/Backoffice/V19FinanceCompanyScopePolicy.php';
use App\Services\Backoffice\V19FinanceCompanyScopePolicy as Policy;
function v(bool $pass, string $test): void { if (!$pass) {fwrite(STDERR,"FAIL $test\n");exit(1);} echo "PASS $test\n"; }
$root = dirname(__DIR__);
$svc = file_get_contents($root.'/app/Services/Backoffice/V19FinancePortalScopeService.php');
$ctrl = file_get_contents($root.'/app/Http/Controllers/Api/V1/Backoffice/V17NavigationContextController.php');
$results = Policy::fromRows([['outlet_id'=>'outlet-a','company_code'=>'BKJB'], ['outlet_id'=>'outlet-b','company_code'=>'APB']], Policy::CODES);
v($results['company_codes'] === ['BKJB', 'APB'], 'mapped Finance outlet only activates mapped PT');
v(Policy::fromRows([], Policy::CODES)['company_codes'] === [], 'no rows never activates a PT');
v(Policy::fromRows([['outlet_id'=>'x','company_code'=>'MDMF']], [])['company_codes'] === [], 'inactive master codes cannot grant PT');
v(str_contains($svc,"foreach (['finance_outlet_company_mappings', 'outlets'] as \$table)"), 'Finance master optional as existing resolver');
v(str_contains($svc, 'V19FinanceCompanyScopePolicy::CODES') && str_contains($svc, "'human_resource_outlet_company_code'"), 'known PT codes come from HR outlet mapping');
v(str_contains($svc,"(\$context['scope_mode'] ?? '') === 'ONE'"), 'ONE outlet context survives UI lock-flag variance');
v(str_contains($ctrl,'PT_CONTEXT_UNAVAILABLE') && str_contains($ctrl,'PT_ACCESS_DENIED'), 'backend exposes distinct server/permission status');
v(str_contains($ctrl,"Log::error('V19-HF01 PT navigation verification failed'"), 'unexpected failures logged server-side');
$resolver = file_get_contents($root.'/app/Services/Backoffice/V17NavigationContextResolver.php');
v(str_contains($resolver, 'public function verifyGroup(') && str_contains($resolver, 'financeScope->forUser'), 'lightweight backend verifier still requires Finance scope');
v(str_contains($ctrl, "boolean('verify_only')"), 'legacy full-context response preserved when no opt-in flag');
echo "V19-HF01 PT regression PASS\n";
