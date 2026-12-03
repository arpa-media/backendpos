<?php

declare(strict_types=1);
require dirname(__DIR__).'/app/Support/Auth/ErpV7I10ReportOnlyPolicy.php';
use App\Support\Auth\ErpV7I10ReportOnlyPolicy as P;
$checks=0;
$expect = static function ($actual, $expected, string $message) use (&$checks): void {
    $checks++;
    if ($actual !== $expected) { fwrite(STDERR,"FAIL {$message}: ".var_export($actual,true)." != ".var_export($expected,true)."\n");exit(1); }
};
$expect(P::classify(['stakeholder'], null), 'stakeholder', 'stakeholder spatie');
$expect(P::classify([], 'STAKEHOLDER'), 'stakeholder', 'stakeholder matrix');
$expect(P::classify(['observer'], null), 'observer', 'observer spatie');
$expect(P::classify([], 'OBSERVER'), 'observer', 'observer matrix');
$expect(P::classify(['admin'], 'STAKEHOLDER'), 'stakeholder', 'matrix + admin still restricted');
$expect(P::classify(['stakeholder', 'observer'], null), 'conflict', 'conflict');
$expect(P::classify(['manager'], 'EXECUTIVE'), null, 'other account unaffected');
$expect(P::classify([], null), null, 'unassigned unaffected');
$allowed = ['dashboard','dashboard/summary-download','ledger','recent-sales','item-sold','item-by-product','item-by-variant','tax','sales/01JABC123'];
foreach (['stakeholder'=>'omzet-report','observer'=>'sales-report'] as $profile=>$portal) {
    foreach ($allowed as $suffix) {
        $expect(P::allows($profile,'GET',"api/v1/report-portals/{$portal}/{$suffix}"), true, "allowed {$profile}/{$suffix}");
        $expect(P::allows($profile,'POST',"api/v1/report-portals/{$portal}/{$suffix}"), false, "no writes {$profile}/{$suffix}");
    }
    $other = $profile === 'stakeholder' ? 'sales-report' : 'omzet-report';
    foreach (["api/v1/report-portals/{$other}/dashboard", 'api/v1/owner-overview', 'api/v1/dashboard/summary', 'api/v1/auth/pos-provision-payload', 'api/v1/backoffice/pt', 'api/v1/purchasing-v2/requests', 'api/v1/users', 'api/v1/report-portals/'.$portal.'/sales/ABC/edit', 'api/v1/report-portals/'.$portal.'/../ledger'] as $path) {
        $expect(P::allows($profile,'GET',$path), false, "block {$profile}/{$path}");
    }
    $expect(P::allows($profile,'GET','api/v1/auth/me'), true, 'me');
    $expect(P::allows($profile,'POST','api/v1/auth/logout'), true, 'logout');
    $expect(P::allows($profile,'PUT','api/v1/auth/change-password'), false, 'no other auth route');
}
$expect(P::allows('conflict','GET','api/v1/report-portals/omzet-report/dashboard'), false, 'conflict blocked');
$expect(P::allows('conflict','GET','api/v1/auth/me'), true, 'conflict me');
$expect(P::allows('conflict','POST','api/v1/auth/logout'), true, 'conflict logout');
echo "ERP V7 I10 POLICY PASS {$checks} assertions\n";
