<?php
$root = realpath(__DIR__ . '/..');
$expect = function (bool $pass, string $message): void {
    if (!$pass) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
    echo "PASS: $message\n";
};
$resolver = file_get_contents($root . '/app/Services/Backoffice/V17NavigationContextResolver.php');
$service = file_get_contents($root . '/app/Services/Backoffice/V19FinancePortalScopeService.php');
$scope = file_get_contents($root . '/app/Http/Controllers/Api/V1/Backoffice/V17CompanyScopeController.php');
$expect(str_contains($resolver, 'financeScope->forUser($user, $isAdmin, $access)'), 'portal resolver uses new Finance scope service');
$expect(!str_contains($resolver, 'resolveAssignmentCompanies('), 'portal resolver no longer falls back to Squad assignment');
$expect(str_contains($service, 'finance_outlet_company_mappings as m'), 'Finance mapping table is authoritative');
$expect(str_contains($service, "->where('m.is_active', true)"), 'inactive mapping excluded');
$expect(str_contains($service, "->where('m.is_active', true)") && str_contains($service, "->where('o.is_active', true)"), 'HR Outlet editor active-row semantics enforced');
$expect(str_contains($service, "'authorized_report_outlets'") && str_contains($service, "'authorized_locked_outlet'"), 'outlet authorizations separated from PT ownership');
$expect(str_contains($scope, "->whereIn('o.id', \$allowedIds)"), 'scope detail is intersected with authorized outlets');
$expect(str_contains($scope, "['authorized_company_codes']"), 'scope details require independent outlet authorization');
echo "V19-I02 STATIC GATE: ALL PASS\n";
