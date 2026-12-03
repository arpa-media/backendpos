<?php
/** V19-I12 static API contract checks, no DB and no Laravel vendor required. */
$base = dirname(__DIR__);
$controller = $base.'/app/Http/Controllers/Api/V1/GeneralAffair/GeneralAffairMasterCategoryController.php';
$costing = $base.'/app/Http/Controllers/Api/V1/GeneralAffair/GeneralAffairCostingController.php';
$routes = $base.'/routes/general_affair_modules/02_master.php';
foreach ([$controller, $costing] as $file) {
    $result = shell_exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($file).' 2>&1');
    if (! str_contains((string) $result, 'No syntax errors detected')) throw new RuntimeException("Syntax failed: {$file} {$result}");
}
$m = file_get_contents($controller);
$c = file_get_contents($costing);
$r = is_file($routes) ? file_get_contents($routes) : null;
foreach (["route('masterType') === 'costing'", "blank(\$request->input('code'))", "Str::ascii(\$name)", "\$request->merge(['code'", "ValidationException::withMessages", "\$trashed->restore()", "workflow_code"] as $marker) {
    if (! str_contains($m, $marker)) throw new RuntimeException("Missing Costing Master guard: {$marker}");
}
foreach (["CostingCategory::withTrashed()", "'filter_categories'", "\$preserveSnapshot", "if (! \$preserveSnapshot)", "'category_code_snapshot'", "'workflow_code_snapshot'", "ValidationException::withMessages", "'categories' => CostingCategory::query()->where('is_active', true)"] as $marker) {
    if (! str_contains($c, $marker)) throw new RuntimeException("Missing Costing data contract: {$marker}");
}
if ($r !== null) {
    foreach (['auth:sanctum', 'ga.master.costing', 'permission_or_snapshot', '->defaults', "'.create'"] as $marker) {
        if (! str_contains($r, $marker)) throw new RuntimeException("Master endpoint access is missing {$marker}");
    }
}
if (! str_contains($c, "CostingCategory::query()->where('is_active', true)->find(") ) throw new RuntimeException('New costing must not select inactive category');
echo "V19-I12 PASS: PHP syntax, master ACL, auto-code, archive safety, active/new and legacy draft contracts (static).\n";
