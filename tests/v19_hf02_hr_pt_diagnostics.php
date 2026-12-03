<?php
/**
 * V19-HF02 READ-ONLY diagnostic, reflects the actual HR Outlet Edit PT field.
 * Run: php tests/v19_hf02_hr_pt_diagnostics.php [user-id-or-username]
 * No UPDATE/INSERT; no permission changes.
 */
$base = dirname(__DIR__);
if (!is_file($base.'/vendor/autoload.php')) {
    fwrite(STDERR, "Laravel vendor/autoload.php unavailable. Run on the deployed backend.\n");
    exit(2);
}
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Models\User;
function display(string $key, mixed $value): void {
    if (is_array($value)) $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    printf("%-33s %s\n", $key.':', (string)$value);
}
try {
    echo "V19-HF02 /portal ↔ Human Resource Outlet PT diagnostics (READ ONLY)\n";
    foreach (['outlets', 'finance_outlet_company_mappings'] as $table) {
        display('Table '.$table, Schema::hasTable($table) ? 'OK' : 'MISSING');
    }
    if (!Schema::hasTable('outlets') || !Schema::hasTable('finance_outlet_company_mappings')) {
        display('Status', 'MISSING SOURCE TABLE: no PT is granted automatically');
        exit(1);
    }
    $query = DB::table('outlets as o')
        ->join('finance_outlet_company_mappings as m', 'm.outlet_id', '=', 'o.id')
        ->where('m.is_active', true);
    if (Schema::hasColumn('outlets','is_active')) $query->where('o.is_active', true);
    $byCompany = (clone $query)
        ->selectRaw('UPPER(TRIM(m.company_code)) as pt_code, COUNT(*) as total_outlets')
        ->groupByRaw('UPPER(TRIM(m.company_code))')->orderBy('pt_code')->get();
    display('PT active in HR Outlet Edit', $byCompany->pluck('total_outlets', 'pt_code')->all());
    display('Recognized PT codes', ['BKJB','MDMF','APB']);
    display('Selection rule', 'active outlet + active HR Outlet PT mapping; NOT Squad assignment, NOT user outlet scope');
    display('Authorization rule', 'outlet picker & APIs still enforce independent scope / Access Matrix');

    $identifier = trim((string)($argv[1] ?? ''));
    if ($identifier === '') {
        echo "Optional: php tests/v19_hf02_hr_pt_diagnostics.php USER_ID_OR_USERNAME\n";
        exit(0);
    }
    $userQuery = User::query()->where('id', $identifier);
    foreach (['username', 'nisj'] as $column) {
        if (Schema::hasColumn('users', $column)) $userQuery->orWhere($column, $identifier);
    }
    $user = $userQuery->first();
    if (!$user) { display('Account', 'NOT FOUND'); exit(1); }
    $isAdmin = $user->hasRole('admin');
    $ctx = app(\App\Services\Backoffice\V19FinancePortalScopeService::class)->forUser($user, $isAdmin);
    display('Portal PT cards', $ctx['company_codes']);
    display('Selectable TKJ', (bool)array_intersect($ctx['company_codes'], ['BKJB','MDMF']) ? 'yes' : 'no');
    display('Selectable Housemaid', in_array('APB', $ctx['company_codes'], true) ? 'yes' : 'no');
    display('Authorized filter PT', $ctx['authorized_company_codes']);
    display('User outlet scope source', $ctx['outlet_scope_source']);
    display('Reason codes', array_values(array_unique(array_column($ctx['unresolved'],'reason'))));
    echo "No database records or permissions were modified.\n";
} catch (Throwable $e) {
    display('Diagnostic failed', get_class($e).': '.$e->getMessage());
    exit(2);
}
