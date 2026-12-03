<?php

declare(strict_types=1);

/** Pure PHP smoke: does not bootstrap Laravel or connect to a database. */
$root = dirname(__DIR__, 2);
require_once $root . '/backend/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php';
require_once $root . '/backend/app/Domain/PurchasingV2/FundRequestV2V7I04ExecutiveTaskContract.php';

use App\Domain\PurchasingV2\FundRequestV2V7I04ExecutiveTaskContract as Task;
use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as Policy;

$pass = 0;
$verify = static function (bool $predicate, string $label) use (&$pass): void {
    if (!$predicate) throw new RuntimeException('FAIL: ' . $label);
    ++$pass;
};
$map = ['OPERASIONAL'=>'OPERASIONAL', 'HUMAN_RESOURCE'=>'HR', 'FINANCE'=>'FINANCE',
    'BRAND'=>'BRAND', 'GENERAL_AFFAIR'=>'GA', 'PURCHASING'=>'PURCHASING','WAREHOUSE'=>'WAREHOUSE'];
$document = static function (string $source, string $mode, string $status='SUBMITTED'): object {
    return (object) ['source_chamber'=>$source,'approval_chamber'=>$source,
        'mode'=>$mode,'status'=>$status,'company_code'=>$source==='WAREHOUSE'?'APB':'BKJB'];
};
$task = static function (object $doc, array $attributes, int $round=1): object {
    return (object) array_merge(['id'=>'01TESTVALIDTASK', 'round_no'=>$round,
        'step_code'=>$doc->mode==='REIMBURSE'?'REIMBURSE_EXECUTIVE':'EXECUTIVE',
        'status'=>'PENDING','assigned_user_id'=>null], $attributes);
};
foreach ($map as $chamber => $level) {
    foreach (['PENGAJUAN','REIMBURSE'] as $mode) {
        $doc = $document($chamber,$mode);
        $a = Task::assignment($doc);
        $verify($a['assigned_role']==='EXECUTIVE', "$chamber $mode role");
        $verify($a['assigned_access_level']===$level, "$chamber $mode level");
        $verify($a['metadata']['policy_version']===Task::POLICY_VERSION, "$chamber $mode version");
        $verify(Task::pendingTask($doc,[$task($doc,$a)])!==null, "$chamber $mode pending");
        $verify(Task::pendingTask($doc,[$task($doc,$a),$task($doc,$a,2)])===null, "$chamber $mode duplicate");
        $verify(Task::pendingTask($document($chamber,$mode,'FINANCE_REVIEW'),[$task($doc,$a)])===null, "$chamber $mode wrong status");
        $wrongRole=$a;$wrongRole['assigned_role']='FINANCE';
        $verify(Task::pendingTask($doc,[$task($doc,$wrongRole)])===null, "$chamber $mode wrong role");
        $badMeta=$a;$badMeta['metadata']['company_code']='MDMF';
        $verify(Task::pendingTask($doc,[$task($doc,$badMeta)])===null, "$chamber $mode company mismatch");
        $badLevel=$a;$badLevel['assigned_access_level']='DEFAULT';
        $verify(Task::pendingTask($doc,[$task($doc,$badLevel)])===null, "$chamber $mode bad level");
        $badPolicy=$a;unset($badPolicy['metadata']['policy_version']);
        $verify(Task::pendingTask($doc,[$task($doc,$badPolicy)])===null, "$chamber $mode policy proof missing");
        $verify(Task::pendingTask($doc,[$task($doc,$a,0)])===null, "$chamber $mode invalid round");
        $verify(Task::pendingTask($doc,[])===null, "$chamber $mode missing");
        $legacy=$mode==='PENGAJUAN'
            ? ['assigned_role'=>$chamber,'assigned_access_level'=>'EXECUTIVE',
                'metadata'=>['company_code'=>$doc->company_code,'source_chamber'=>$chamber]]
            : ['assigned_role'=>'EXECUTIVE','assigned_access_level'=>null,
                'metadata'=>['mode'=>'REIMBURSE','company_code'=>$doc->company_code,'chamber'=>$chamber]];
        $verify(Task::pendingTask($doc,[$task($doc,$legacy)])!==null, "$chamber $mode old task compatible");
        $legacy['metadata']['company_code']='UNKNOWN';
        $verify(Task::pendingTask($doc,[$task($doc,$legacy)])===null, "$chamber $mode old task tampered");
    }
}
$gaDoc=$document('GENERAL_AFFAIR','PENGAJUAN');
$gaTask=Task::assignment($gaDoc);
$gaTask['assigned_access_level']='BRAND';
$verify(Task::pendingTask($gaDoc,[$task($gaDoc,$gaTask)])===null, 'GA not BRAND');
$verify(Policy::isExecutiveLevelForChamber('GA','GENERAL_AFFAIR'), 'Executive GA approved');
$verify(!Policy::isExecutiveLevelForChamber('BRAND','GENERAL_AFFAIR'), 'Executive BRAND rejected for GA');
$bad=$document('WAREHOUSE','PENGAJUAN');$bad->company_code='BKJB';
try{ Task::assignment($bad);throw new RuntimeException('Warehouse PT scope failed open'); }
catch (DomainException){++$pass;}
$bad=$document('BRAND','REIMBURSE');$bad->approval_chamber='FINANCE';
try{ Task::assignment($bad);throw new RuntimeException('Approval chamber mismatch failed open'); }
catch (DomainException){++$pass;}
$verify(Task::pendingTask($gaDoc,[(object)['id'=>'x','step_code'=>'EXECUTIVE','status'=>'PENDING','round_no'=>1,'assigned_role'=>'EXECUTIVE','assigned_access_level'=>null]])===null, 'PENGAJUAN rejects reimbursement legacy');
echo "ERP V7 I04 Task Contract: {$pass} PASS\n";
