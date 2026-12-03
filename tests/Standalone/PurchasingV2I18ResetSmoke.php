<?php

declare(strict_types=1);

require_once __DIR__.'/../../app/Support/PurchasingV2/I18ResetRules.php';

use App\Support\PurchasingV2\I18ResetRules as Rules;

function same($actual, $expected, string $why): void { if ($actual !== $expected) throw new RuntimeException($why.': '.json_encode($actual)); }
function rejects(Closure $fn, string $why): void {
    try { $fn(); } catch (InvalidArgumentException $e) { return; }
    throw new RuntimeException($why);
}
same(Rules::scopes('all'), Rules::DOMAINS, 'all domains');
same(Rules::scopes('finance_posting,purchasing,finance_posting'), ['finance_posting','purchasing'], 'dedupe scopes');
rejects(fn() => Rules::scopes('finance,unknown'), 'unknown scopes blocked');
same(Rules::period(false, '2026-02', '', ''), ['mode'=>'month','from'=>'2026-02-01','to'=>'2026-02-28'], 'month');
same(Rules::period(false, '', '2026-10-02','2026-10-04'), ['mode'=>'range','from'=>'2026-10-02','to'=>'2026-10-04'], 'range');
rejects(fn() => Rules::period(true,'2026-10','',''), 'ambiguous full month blocked');
rejects(fn() => Rules::period(false,'2026-13','',''), 'bad month blocked');
rejects(fn() => Rules::period(false,'','2026-10-30','2026-10-01'), 'reverse range blocked');
same(Rules::destinationAllowed('local','pos_jaya_clone'),true,'clone allowed');
same(Rules::destinationAllowed('production','pos_jaya_clone'),false,'production blocked');
same(Rules::destinationAllowed('local','pos_jaya'),false,'unmarked DB blocked');
same(Rules::destinationAllowed('testing','pos_live_test'),false,'live db blocked');
$graph=Rules::childFirstOrder(['parent'=>true,'child'=>true], [['child'=>'child','parent'=>'parent','columns'=>['parent_id']]], []);
same($graph['order'],['child','parent'],'FK child-first');
same($graph['blockers'],[],'no blocker DAG');
$graph=Rules::childFirstOrder(['a'=>true,'b'=>true], [['child'=>'a','parent'=>'b','columns'=>['b_id']],['child'=>'b','parent'=>'a','columns'=>['a_id']]], []);
if (!$graph['blockers']) throw new RuntimeException('Cycle not blocked');
$graph=Rules::childFirstOrder(['wh_stock_units'=>true], [['child'=>'wh_stock_units','parent'=>'wh_stock_units','columns'=>['parent_stock_unit_id']]],['wh_stock_units'=>['parent_stock_unit_id'=>true]]);
same(count($graph['detaches']),1,'known detach');
if (!Rules::isRiskPrefix('fnb_os_purchase_orders') || Rules::isRiskPrefix('employees')) throw new RuntimeException('risk prefix');
$catalogPath = __DIR__.'/../../resources/purchasing-v2/i18_reset_catalog.json';
$catalog = json_decode((string)file_get_contents($catalogPath), true, 512, JSON_THROW_ON_ERROR);
$seen = [];
foreach (Rules::DOMAINS as $domain) {
    if (!is_array($catalog['domains'][$domain] ?? null) || count($catalog['domains'][$domain]) === 0) throw new RuntimeException('Domain missing: '.$domain);
    foreach ($catalog['domains'][$domain] as $name) {
        if (isset($seen[$name])) throw new RuntimeException('Duplicate reset table: '.$name);
        $seen[$name] = true;
    }
}
foreach (array_merge($catalog['protected_master_tables'], $catalog['outside_requested_scope']) as $name) {
    if (isset($seen[$name])) throw new RuntimeException('Master/out-of-scope selected for deletion: '.$name);
}
foreach (['stk_skus','stk_uoms','finance_chart_of_accounts','finance_treasury_accounts','fnb_os_suppliers','pur_price_lists'] as $name) {
    if (!in_array($name,$catalog['protected_master_tables'],true)) throw new RuntimeException('Protected master not protected: '.$name);
}
foreach (['pur_v2_requests','pur_v2_finance_settlements','pur_v2_reimbursements'] as $name) {
    if (!in_array($name,$catalog['domains']['purchasing'],true)) throw new RuntimeException('V2 transaction omitted: '.$name);
}
echo "I18 safety contracts & catalog PASS: ".count($seen)." unique transaction tables, ".count($catalog['protected_master_tables'])." protected masters\n";
