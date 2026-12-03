<?php

declare(strict_types=1);

require_once dirname(__DIR__).'/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php';
require_once dirname(__DIR__).'/app/Domain/PurchasingV2/FundRequestV2V7I04ExecutiveTaskContract.php';
require_once dirname(__DIR__).'/app/Domain/PurchasingV2/FundRequestV2V7I07FinanceEvidence.php';

use App\Domain\PurchasingV2\FundRequestV2V7I04ExecutiveTaskContract as TaskContract;
use App\Domain\PurchasingV2\FundRequestV2V7I07FinanceEvidence as Evidence;

$n=0;
function check(bool $value,string $label):void {global $n; ++$n; if(!$value) {fwrite(STDERR,"FAIL #$n: $label\n");exit(1);} }
function eventRow(int $sequence,string $action,string $from,string $to,array $metadata=[]):array
{
    return ['id'=>'e'.$sequence,'sequence_no'=>$sequence,'action_code'=>$action,'from_status'=>$from,
        'to_status'=>$to,'actor_user_id'=>$action==='EXECUTIVE_APPROVE'?'exec':($action==='REVIEWER_APPROVE'?'reviewer':($action==='GA_SUBMIT'?'ga':'system')),
        'metadata'=>$metadata];
}
/** @return array{0:array,1:array,2:array} */
function fixture(string $mode,string $category,string $stage,string $chamber='GENERAL_AFFAIR'):array
{
    $document=['mode'=>$mode,'status'=>$stage,'category_code'=>$category,'company_code'=>$chamber==='WAREHOUSE'?'APB':'BKJB',
        'source_chamber'=>$chamber,'approval_chamber'=>$chamber,'requester_user_id'=>'requester', 'lock_version'=>0];
    $ga=in_array($category,['ASSET','SERVICE'],true);
    $prefix=$mode==='REIMBURSE'?'REIMBURSE_':'';
    $assigned=TaskContract::assignment((object)$document);
    $tasks=[['id'=>'execTask','step_code'=>$prefix.'EXECUTIVE','round_no'=>1,
        'status'=>'APPROVED','decision'=>'APPROVE','decided_at'=>'2026-11-10T01:00:00Z',
        'decided_by_user_id'=>'exec','assigned_role'=>$assigned['assigned_role'],
        'assigned_access_level'=>$assigned['assigned_access_level'],'assigned_user_id'=>null,'metadata'=>$assigned['metadata']]];
    $events=[eventRow(0,'CREATE','NONE','DRAFT'), eventRow(1,'SUBMIT','DRAFT','SUBMITTED'),
        eventRow(2,'EXECUTIVE_APPROVE','SUBMITTED','EXECUTIVE_APPROVED',[$mode==='REIMBURSE'?'task_id':'approval_task_id'=>'execTask'])];
    $next=$ga?'GA_REVIEW':'FINANCE_REVIEW';
    $taskMeta=$mode==='REIMBURSE' ? ['mode'=>'REIMBURSE','company_code'=>$chamber==='WAREHOUSE'?'APB':'BKJB','chamber'=>$chamber]
        : ['origin_executive_event_id'=>'e2','company_code'=>$chamber==='WAREHOUSE'?'APB':'BKJB','source_chamber'=>$chamber];
    $tasks[]=['id'=>'first','step_code'=>$ga?($prefix.'GA'):($prefix.'FINANCE_REVIEW'),
        'round_no'=>1,'status'=>$stage==='GA_REVIEW'?'PENDING':($ga?'APPROVED':'PENDING'),
        'decision'=>$ga&&$stage!=='GA_REVIEW'?($mode==='REIMBURSE'?'APPROVE':'SUBMIT'):null,
        'decided_at'=>$ga&&$stage!=='GA_REVIEW'?'2026-11-10T02:00:00Z':null,
        'decided_by_user_id'=>$ga&&$stage!=='GA_REVIEW'?'ga':null,
        'assigned_role'=>$ga?'GENERAL_AFFAIR':'FINANCE','assigned_access_level'=>$ga?null:'REVIEWER',
        'assigned_user_id'=>null,'metadata'=>$taskMeta];
    $routeMeta=$mode==='PENGAJUAN'?['approval_task_id'=>'first']:[];
    $events[]=eventRow(3,$ga?'ROUTE_TO_GA':'ROUTE_TO_FINANCE','EXECUTIVE_APPROVED',$next,$routeMeta);
    $seq=3;
    if ($ga && $stage!=='GA_REVIEW') {
        $seq=4;
        $events[]=eventRow(4,'GA_SUBMIT','GA_REVIEW','FINANCE_REVIEW',[$mode==='REIMBURSE'?'task_id':'ga_task_id'=>'first']);
        $tasks[]=['id'=>'reviewTask','step_code'=>$prefix.'FINANCE_REVIEW','round_no'=>1,
            'status'=>'PENDING','decision'=>null,'decided_at'=>null,
            'assigned_role'=>'FINANCE','assigned_access_level'=>'REVIEWER','assigned_user_id'=>null,
            'metadata'=>$mode==='REIMBURSE'?['mode'=>'REIMBURSE','company_code'=>$chamber==='WAREHOUSE'?'APB':'BKJB','chamber'=>$chamber]:['ga_review_id'=>'ga1','company_code'=>$chamber==='WAREHOUSE'?'APB':'BKJB','source_chamber'=>$chamber]];
    }
    if ($stage==='FINANCE_APPROVAL') {
        $reviewIndex=count($tasks)-1;
        $tasks[$reviewIndex]['status']='APPROVED';$tasks[$reviewIndex]['decision']='APPROVE';
        $tasks[$reviewIndex]['decided_at']='2026-11-10T03:00:00Z';
        $tasks[$reviewIndex]['decided_by_user_id']='reviewer';
        $seq++;
        $events[]=eventRow($seq,'REVIEWER_APPROVE','FINANCE_REVIEW','FINANCE_APPROVAL',
            $mode==='REIMBURSE'?['task_id'=>$tasks[$reviewIndex]['id']]:['approval_task_id'=>$tasks[$reviewIndex]['id'],'review_id'=>'review1']);
        $tasks[]=['id'=>'approverTask','step_code'=>$prefix.'FINANCE_APPROVAL','round_no'=>1,
            'status'=>'PENDING','decision'=>null,'decided_at'=>null,
            'assigned_role'=>'FINANCE','assigned_access_level'=>'APPROVER','assigned_user_id'=>null,
            'metadata'=>$mode==='REIMBURSE'?['mode'=>'REIMBURSE','company_code'=>$chamber==='WAREHOUSE'?'APB':'BKJB','chamber'=>$chamber]:
                ['review_event_id'=>'e'.$seq,'review_id'=>'review1','company_code'=>$chamber==='WAREHOUSE'?'APB':'BKJB','source_chamber'=>$chamber]];
    }
    $document['lock_version']=$seq;
    return [$document,$tasks,$events];
}
$chambers=['OPERASIONAL','HUMAN_RESOURCE','FINANCE','GENERAL_AFFAIR','PURCHASING','BRAND','WAREHOUSE'];
foreach ($chambers as $chamber) {
    foreach (['PENGAJUAN','REIMBURSE'] as $mode) {
        foreach (['PURCHASE','ASSET','SERVICE'] as $category) {
            $stages=in_array($category,['ASSET','SERVICE'],true)
                ? ['GA_REVIEW','FINANCE_REVIEW','FINANCE_APPROVAL'] : ['FINANCE_REVIEW','FINANCE_APPROVAL'];
            foreach ($stages as $stage) {
                [$doc,$tasks,$events]=fixture($mode,$category,$stage,$chamber);
                check(Evidence::inspect($doc,$tasks,$events,$stage)['ready'],"valid: $mode/$category/$stage/$chamber");
                $wrong=$doc;$wrong['lock_version']++;
                check(!Evidence::inspect($wrong,$tasks,$events,$stage)['ready'],'forged version');
                $wrong=$doc;$wrong['status']='SUBMITTED';
                check(!Evidence::inspect($wrong,$tasks,$events,$stage)['ready'],'forged stage');
                $wrongTasks=$tasks;$wrongTasks[0]['status']='PENDING';
                check(!Evidence::inspect($doc,$wrongTasks,$events,$stage)['ready'],'no executive approval');
                $wrongTasks=$tasks;$wrongTasks[0]['decided_by_user_id']='requester';
                check(!Evidence::inspect($doc,$wrongTasks,$events,$stage)['ready'],'self approval');
                $wrongTasks=$tasks;$wrongTasks[0]['assigned_access_level']='WRONG';
                check(!Evidence::inspect($doc,$wrongTasks,$events,$stage)['ready'],'wrong executive level');
                $wrongTasks=$tasks;$wrongTasks[]=['id'=>'dup','step_code'=>$stage==='GA_REVIEW'?($mode==='REIMBURSE'?'REIMBURSE_GA':'GA')
                    : ($stage==='FINANCE_REVIEW'?($mode==='REIMBURSE'?'REIMBURSE_FINANCE_REVIEW':'FINANCE_REVIEW')
                    : ($mode==='REIMBURSE'?'REIMBURSE_FINANCE_APPROVAL':'FINANCE_APPROVAL')),
                    'status'=>'PENDING','assigned_role'=>'FINANCE','assigned_access_level'=>'REVIEWER'];
                check(!Evidence::inspect($doc,$wrongTasks,$events,$stage)['ready'],'duplicate pending task');
                $badEvents=$events; $badEvents[2]['metadata']=[];
                check(!Evidence::inspect($doc,$tasks,$badEvents,$stage)['ready'],'missing executive event-to-task');
                $badEvents=$events; $badEvents[3]['to_status']='FINANCE_APPROVAL';
                check(!Evidence::inspect($doc,$tasks,$badEvents,$stage)['ready'],'broken route');
                $badEvents=$events; $badEvents[2]['sequence_no']=1;
                check(!Evidence::inspect($doc,$tasks,$badEvents,$stage)['ready'],'duplicate audit sequence');
                if ($stage==='FINANCE_APPROVAL') {
                    $wrongTasks=$tasks;$last=count($wrongTasks)-1;$wrongTasks[$last]['metadata']['review_event_id']='bad';
                    if($mode==='PENGAJUAN') check(!Evidence::inspect($doc,$wrongTasks,$events,$stage)['ready'],'review link mismatch');
                    $wrongTasks=$tasks;$wrongTasks[$last]['assigned_user_id']='different';
                    check(!Evidence::inspect($doc,$wrongTasks,$events,$stage,'approver')['ready'],'restricted task assignee');
                }
            }
        }
    }
}
// Hard distinction: GA remains Executive/GA, never Executive/BRAND.
[$doc,$tasks,$events]=fixture('PENGAJUAN','ASSET','FINANCE_REVIEW');
check($tasks[0]['assigned_access_level']==='GA','GA level fixed by HF01');
$tasks[0]['assigned_access_level']='BRAND';
check(!Evidence::inspect($doc,$tasks,$events,'FINANCE_REVIEW')['ready'],'Brand cannot impersonate GA');
// Reimburse after approver returns it to Finance Review; Executive proof remains current.
[$doc,$tasks,$events]=fixture('REIMBURSE','PURCHASE','FINANCE_APPROVAL');
$tasks[count($tasks)-1]['status']='REJECTED';$tasks[count($tasks)-1]['decision']='REJECT';
$tasks[]=['id'=>'secondReviewer','step_code'=>'REIMBURSE_FINANCE_REVIEW','round_no'=>2,'status'=>'PENDING',
    'assigned_role'=>'FINANCE','assigned_access_level'=>'REVIEWER','assigned_user_id'=>null,
    'metadata'=>['mode'=>'REIMBURSE','company_code'=>'BKJB','chamber'=>'GENERAL_AFFAIR']];
$events[]=eventRow(5,'APPROVER_REJECT','FINANCE_APPROVAL','FINANCE_REVIEW',['task_id'=>'approverTask']);
$doc['status']='FINANCE_REVIEW';$doc['lock_version']=5;
check(Evidence::inspect($doc,$tasks,$events,'FINANCE_REVIEW')['ready'],'finance approver rejection/review loop');
// Active-cycle re-submit must not reuse a past Executive approval.
[$doc,$tasks,$events]=fixture('REIMBURSE','PURCHASE','FINANCE_REVIEW');
$events[]=eventRow(4,'REVISE_REQUEST','FINANCE_REVIEW','DRAFT');
$doc['status']='DRAFT';$doc['lock_version']=4;
check(!Evidence::inspect($doc,$tasks,$events,'FINANCE_REVIEW')['ready'],'revised older approvals excluded');

echo "ERP V7 I07 finance evidence PASS: $n checks\n";
