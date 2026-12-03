<?php

declare(strict_types=1);

$base = dirname(__DIR__);
require_once $base . '/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php';
require_once $base . '/app/Domain/PurchasingV2/FundRequestV2V7I04ExecutiveTaskContract.php';
require_once $base . '/app/Domain/PurchasingV2/FundRequestV2V7I06QueueContract.php';
use App\Domain\PurchasingV2\FundRequestV2V7I04ExecutiveTaskContract as Tasks;
use App\Domain\PurchasingV2\FundRequestV2V7I06QueueContract as Queue;

$n = 0;
$ok = static function (bool $value, string $reason) use (&$n): void { $n++; if (!$value) throw new RuntimeException('FAIL #'.$n.': '.$reason); };
$ok(Queue::mode(null)==='PENGAJUAN', 'default backward compatible');
foreach (['PENGAJUAN','REIMBURSE','ALL'] as $m) $ok(Queue::mode(strtolower($m))===$m, 'mode '.$m);
foreach (['LEGACY','PURCHASING_OLD','ALL-OLD'] as $invalid) {
    try { Queue::mode($invalid); $ok(false,'invalid admitted'); } catch (DomainException) { $ok(true,'invalid rejected'); }
}
$ok(Queue::steps('ALL') === ['EXECUTIVE','REIMBURSE_EXECUTIVE'], 'two PRv2 steps');
$ok(Queue::modes('ALL') === ['PENGAJUAN','REIMBURSE'], 'two PRv2 modes');
$maps=['OPERASIONAL','HUMAN_RESOURCE','FINANCE','GENERAL_AFFAIR','BRAND','PURCHASING','WAREHOUSE'];
foreach ($maps as $chamber) {
    foreach (['PENGAJUAN','REIMBURSE'] as $mode) {
        $doc=(object)['id'=>'01K00000000000000000000001','requester_user_id'=>'requester','status'=>'SUBMITTED',
            'mode'=>$mode,'source_chamber'=>$chamber,'approval_chamber'=>$chamber,
            'company_code'=>$chamber==='WAREHOUSE'?'APB':'BKJB'];
        $assignment=Tasks::assignment($doc);
        $ok($assignment['assigned_role']==='EXECUTIVE','new task role '.$chamber);
        $ok($assignment['assigned_access_level']===($chamber==='GENERAL_AFFAIR'?'GA':$assignment['metadata']['approval_level']), 'GA and others');
        $task=(object)['id'=>'01K00000000000000000000002','step_code'=>$mode==='REIMBURSE'?'REIMBURSE_EXECUTIVE':'EXECUTIVE',
            'status'=>'PENDING','round_no'=>1,'assigned_role'=>$assignment['assigned_role'],
            'assigned_access_level'=>$assignment['assigned_access_level'],'metadata'=>$assignment['metadata'],'assigned_user_id'=>null];
        $ok(Queue::pendingForActor($doc,[$task],'executive')===$task,'task valid '.$chamber.' '.$mode);
        $ok(Queue::pendingForActor($doc,[$task],'requester')===null,'requester excluded');
        $ok(Queue::pendingForActor($doc,[$task,$task],'executive')===null,'duplicate excluded');
        $task->assigned_user_id='specific';
        $ok(Queue::pendingForActor($doc,[$task],'other')===null,'other assignee denied');
        $ok(Queue::pendingForActor($doc,[$task],'specific')===$task,'specific assignee allowed');
        $task->assigned_user_id=null; $doc->status='FINANCE_REVIEW';
        $ok(Queue::pendingForActor($doc,[$task],'executive')===null,'finance status excluded');
        $doc->status='SUBMITTED';$task->assigned_access_level='BAD';
        $ok(Queue::pendingForActor($doc,[$task],'executive')===null,'wrong level denied');
        $ok(str_contains(Queue::decisionPath($doc),$mode==='REIMBURSE'?'i16/reimburse':'i06/executive'), 'mode decision route');
    }
}
echo 'ERP V7 I06 queue contract PASS: '.$n." checks\n";
