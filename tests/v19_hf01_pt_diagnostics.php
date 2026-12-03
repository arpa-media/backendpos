<?php
/**
 * V19-HF01 read-only portal PT diagnosis. Never writes DB or grants permission.
 * php tests/v19_hf01_pt_diagnostics.php [user-id-or-nisj]
 */
$base = dirname(__DIR__);
if (!is_file($base.'/vendor/autoload.php')) {
    fwrite(STDERR, "Laravel vendor/autoload.php missing. Run from deployed backend with dependencies.\n"); exit(2);
}
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Models\User;

function out(string $key, mixed $value): void {
    if (is_array($value)) $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    printf("%-28s %s\n", $key.':', (string) $value);
}
try {
    echo "V19-HF01 legacy diagnostics (HF02: use v19_hf02_hr_pt_diagnostics.php)\n";
    foreach (['users', 'outlets', 'finance_outlet_company_mappings', 'finance_companies'] as $table) {
        out('table '.$table, Schema::hasTable($table) ? 'AVAILABLE' : 'MISSING');
    }
    if (!Schema::hasTable('finance_outlet_company_mappings') || !Schema::hasTable('outlets')) {
        out('diagnosis', 'CRITICAL: Finance outlet mapping and outlets tables required; no auto-permission fallback.');
        exit(1);
    }
    $today = now('Asia/Jakarta')->toDateString();
    $mapped = DB::table('finance_outlet_company_mappings')
        ->selectRaw('UPPER(company_code) as company_code, COUNT(*) as total')
        ->where('is_active', true)
        ->where(fn ($q) => $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', $today))
        ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
        ->groupBy('company_code')->get();
    out('active finance mappings', $mapped->pluck('total', 'company_code')->all());
    if (Schema::hasTable('finance_companies')) {
        out('active finance PT', DB::table('finance_companies')->where('is_active', true)->pluck('code')->all());
    } else {
        out('finance companies fallback', 'Known codes only: BKJB, MDMF, APB (outlet mapping still required)');
    }
    $identifier = trim((string) ($argv[1] ?? ''));
    if ($identifier === '') {
        echo "To inspect one account: php tests/v19_hf01_pt_diagnostics.php YOUR_USER_ID_OR_NISJ\n";
        exit(0);
    }
    $user = User::query()->where('id', $identifier)->orWhere('nisj', $identifier)->first();
    if (!$user) { out('account', 'NOT FOUND'); exit(1); }
    $context = app(\App\Services\Backoffice\V17NavigationContextResolver::class)->resolve($user);
    out('account active', (bool) $user->is_active ? 'yes' : 'no');
    out('admin (resolver)', ($context['is_admin'] ?? false) ? 'yes' : 'no');
    out('PT scope source', $context['company_scope']['source'] ?? 'none');
    out('outlet scope source', $context['company_scope']['outlet_scope_source'] ?? 'none');
    out('allowed PT codes', $context['company_scope']['company_codes'] ?? []);
    out('PT groups can_select', collect($context['company_groups'])->mapWithKeys(fn ($r) => [$r['code'] => $r['can_select']])->all());
    out('unresolved reason codes', array_values(array_unique(array_column($context['company_scope']['unresolved'] ?? [], 'reason'))));
    echo "No records were changed.\n";
} catch (Throwable $e) {
    out('diagnostic error', get_class($e).': '.$e->getMessage());
    echo "Look at backend/storage/logs/laravel.log for full error context.\n";
    exit(2);
}
