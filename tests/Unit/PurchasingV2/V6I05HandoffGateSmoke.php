<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../app/Domain/PurchasingV2/FundRequestV2V6I05HandoffGate.php';

use App\Domain\PurchasingV2\FundRequestV2V6I05HandoffGate as Gate;

$checks = 0;
$check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) throw new RuntimeException('FAILED V6-I05: ' . $label);
    $checks++;
};
$doc = ['mode' => 'PENGAJUAN', 'status' => 'FINANCE_REVIEW', 'category_code' => 'PURCHASE',
    'company_code' => 'BKJB', 'source_chamber' => 'HUMAN_RESOURCE', 'lock_version' => 3];
$exec = ['id' => 'E1', 'step_code' => 'EXECUTIVE', 'round_no' => 1, 'status' => 'APPROVED',
    'decision' => 'APPROVE', 'decided_at' => '2026-11-10 01:00:00'];
$finance = ['id' => 'F1', 'step_code' => 'FINANCE_REVIEW', 'round_no' => 1,
    'status' => 'PENDING', 'assigned_role' => 'FINANCE', 'assigned_access_level' => 'REVIEWER',
    'assigned_user_id' => null, 'metadata' => ['company_code' => 'BKJB', 'source_chamber' => 'HUMAN_RESOURCE',
        'origin_executive_event_id' => 'EV2']];
$execEvent = ['id' => 'EV2', 'action_code' => 'EXECUTIVE_APPROVE', 'sequence_no' => 2,
    'from_status' => 'SUBMITTED', 'to_status' => 'EXECUTIVE_APPROVED', 'metadata' => ['approval_task_id' => 'E1']];
$route = ['id' => 'EV3', 'action_code' => 'ROUTE_TO_FINANCE', 'sequence_no' => 3,
    'from_status' => 'EXECUTIVE_APPROVED', 'to_status' => 'FINANCE_REVIEW', 'metadata' => ['approval_task_id' => 'F1']];
$tasks = [$exec, $finance];
$events = [$execEvent, $route];
$inspect = static fn (array $d, array $t, array $e, string $user = 'U1') => Gate::inspect($d, $t, $e, $user);
$check($inspect($doc, $tasks, $events)['ready'], 'non-GA normal handoff');
$check($inspect($doc, $tasks, array_reverse($events))['ready'], 'sort events by sequence, not input order');
$check($inspect([...$doc, 'mode' => 'REIMBURSE'], $tasks, $events)['ready'] === false, 'reject non-pengajuan');
$check($inspect([...$doc, 'status' => 'SUBMITTED'], $tasks, $events)['ready'] === false, 'no reviewer before Executive');
$check($inspect([...$doc, 'category_code' => 'STOCK'], $tasks, $events)['ready'] === false, 'unsupported category');
$check($inspect([...$doc, 'company_code' => 'MDMF'], $tasks, $events)['ready'] === false, 'cross PT mismatch');
$check($inspect([...$doc, 'source_chamber' => 'FINANCE'], $tasks, $events)['ready'] === false, 'cross chamber mismatch');
$check($inspect([...$doc, 'lock_version' => 5], $tasks, $events)['ready'] === false, 'reject stale audit');
$check($inspect($doc, [$exec], $events)['ready'] === false, 'missing reviewer task');
$check($inspect($doc, [$exec, $finance, [...$finance, 'id' => 'F2']], $events)['ready'] === false, 'duplicate reviewer task');
$check($inspect($doc, [[...$exec, 'status' => 'OVERRIDDEN'], $finance], $events)['ready'] === false, 'overridden Executive is not approved');
$check($inspect($doc, [[...$exec, 'decision' => 'REJECT'], $finance], $events)['ready'] === false, 'rejected executive');
$check($inspect($doc, [[...$exec, 'decided_at' => null], $finance], $events)['ready'] === false, 'undecided executive');
$check($inspect($doc, [...$tasks, [...$exec, 'id' => 'E2', 'round_no' => 2, 'status' => 'PENDING']], $events)['ready'] === false, 'pending newer executive');
$check($inspect($doc, [$exec, [...$finance, 'assigned_role' => 'GENERAL_AFFAIR']], $events)['ready'] === false, 'wrong reviewer role');
$check($inspect($doc, [$exec, [...$finance, 'assigned_access_level' => 'APPROVER']], $events)['ready'] === false, 'wrong reviewer level');
$check($inspect($doc, [$exec, [...$finance, 'assigned_user_id' => 'U2']], $events)['ready'] === false, 'assigned to someone else');
$check($inspect($doc, [$exec, [...$finance, 'assigned_user_id' => 'U1']], $events)['ready'], 'assigned reviewer allowed');
$check($inspect($doc, [$exec, [...$finance, 'metadata' => ['company_code' => 'MDMF', 'source_chamber' => 'HUMAN_RESOURCE']]], $events)['ready'] === false, 'task cross-PT metadata');
$check($inspect($doc, $tasks, [ [...$execEvent, 'metadata' => ['approval_task_id' => 'OLD']], $route ])['ready'] === false, 'old executive approval event not accepted');
$check($inspect($doc, $tasks, [ $execEvent, [...$route, 'metadata' => ['approval_task_id' => 'F2']] ])['ready'] === false, 'wrong route destination task');
$check($inspect($doc, [$exec, [...$finance, 'metadata' => ['company_code'=>'BKJB', 'source_chamber'=>'HUMAN_RESOURCE', 'origin_executive_event_id'=>'OLD']]], $events)['ready'] === false, 'old executive event link rejected');
$check($inspect($doc, $tasks, [[...$execEvent, 'sequence_no'=>1], $route])['ready'] === false, 'no skipped routing sequence');
$check($inspect([...$doc, 'lock_version' => 4], $tasks, [$execEvent, $route,
    ['id'=>'EV4', 'sequence_no'=>4, 'action_code'=>'REVISE_REQUEST', 'to_status'=>'FINANCE_REVIEW']])['ready'] === false, 'revision revokes previous approval');
$check($inspect([...$doc, 'lock_version' => 4], $tasks, [$execEvent, $route,
    ['id'=>'EV4', 'sequence_no'=>4, 'action_code'=>'ADMIN_OVERRIDE_EXECUTIVE', 'to_status'=>'FINANCE_REVIEW']])['ready'] === false, 'admin override revokes previous approval');

$gaDoc = [...$doc, 'category_code' => 'ASSET', 'lock_version'=>4];
$gaTask = ['id' => 'G1', 'step_code' => 'GA', 'round_no' => 1, 'status' => 'APPROVED',
    'decision' => 'SUBMIT', 'decided_at' => '2026-11-10 02:00:00',
    'metadata' => ['origin_executive_event_id' => 'EV2', 'company_code' => 'BKJB', 'source_chamber' => 'HUMAN_RESOURCE']];
$gaRoute = [...$route, 'action_code'=>'ROUTE_TO_GA', 'to_status'=>'GA_REVIEW', 'metadata'=>['approval_task_id'=>'G1']];
$gaSubmit = ['id'=>'EV4', 'sequence_no'=>4, 'action_code'=>'GA_SUBMIT',
    'from_status'=>'GA_REVIEW', 'to_status'=>'FINANCE_REVIEW', 'metadata'=>['ga_task_id'=>'G1']];
$gaFinance = [...$finance, 'metadata'=>['company_code'=>'BKJB', 'source_chamber'=>'HUMAN_RESOURCE','ga_review_id'=>'GA-REVIEW-1']];
$gaTasks = [$exec, $gaTask, $gaFinance];
$gaEvents = [$execEvent, $gaRoute, $gaSubmit];
$check($inspect($gaDoc, $gaTasks, $gaEvents)['ready'], 'ASSET via GA allowed');
$check($inspect([...$gaDoc, 'category_code'=>'SERVICE'], $gaTasks, $gaEvents)['ready'], 'SERVICE via GA allowed');
$check($inspect($gaDoc, $gaTasks, [$execEvent, $gaRoute])['ready'] === false, 'GA event required');
$check($inspect($gaDoc, [$exec, [...$gaTask,'status'=>'PENDING'], $gaFinance], $gaEvents)['ready'] === false, 'GA pending denied');
$check($inspect($gaDoc, [$exec, [...$gaTask,'decision'=>'RETURN'], $gaFinance], $gaEvents)['ready'] === false, 'GA rejected denied');
$check($inspect($gaDoc, [$exec, $gaTask, [...$gaFinance, 'metadata'=>['company_code'=>'BKJB','source_chamber'=>'HUMAN_RESOURCE']]], $gaEvents)['ready'] === false, 'GA review source id required');
$check($inspect($gaDoc, $gaTasks, [$execEvent, $gaRoute, [...$gaSubmit, 'metadata'=>['ga_task_id'=>'OLD']]])['ready'] === false, 'GA event task mismatch');
$check($inspect($gaDoc, [$exec, [...$gaTask, 'metadata'=>['company_code'=>'MDMF', 'source_chamber'=>'HUMAN_RESOURCE', 'origin_executive_event_id'=>'EV2']], $gaFinance], $gaEvents)['ready'] === false, 'GA PT mismatch');

$reworkEvents = [...$events,
    ['id'=>'EV4','sequence_no'=>4,'action_code'=>'REVIEWER_APPROVE','from_status'=>'FINANCE_REVIEW','to_status'=>'FINANCE_APPROVAL'],
    ['id'=>'EV5','sequence_no'=>5,'action_code'=>'APPROVER_REJECT','from_status'=>'FINANCE_APPROVAL','to_status'=>'REJECTED_BY_APPROVER'],
    ['id'=>'EV6','sequence_no'=>6,'action_code'=>'REVIEWER_REWORK','from_status'=>'REJECTED_BY_APPROVER','to_status'=>'FINANCE_REVIEW','metadata'=>['rework_task_id'=>'RW1']]];
$reworkTask=['id'=>'RW1','step_code'=>'FINANCE_REWORK','status'=>'APPROVED','decision'=>'ACK_REWORK'];
$finance2=[...$finance,'id'=>'F2','round_no'=>2,'metadata'=>['company_code'=>'BKJB','source_chamber'=>'HUMAN_RESOURCE','rework_event_id'=>'EV6']];
$reworkTasks=[$exec,[...$finance,'status'=>'APPROVED'],$reworkTask,$finance2];
$reworkDoc=[...$doc,'lock_version'=>6];
$check($inspect($reworkDoc,$reworkTasks,$reworkEvents)['ready'], 'reviewer rework allowed, no repeat Exec approval');
$check($inspect($reworkDoc,[$exec,[...$finance,'status'=>'APPROVED'],[...$reworkTask,'decision'=>'REJECT'], $finance2],$reworkEvents)['ready']===false,'rework task decision mandatory');
$check($inspect($reworkDoc,[$exec,[...$finance,'status'=>'APPROVED'],$reworkTask,[...$finance2,'metadata'=>['company_code'=>'BKJB','source_chamber'=>'HUMAN_RESOURCE','rework_event_id'=>'wrong']]],$reworkEvents)['ready']===false,'rework event id mandatory');
$check($inspect($reworkDoc,$reworkTasks,array_values(array_filter($reworkEvents,fn ($x)=>$x['action_code']!=='REVIEWER_APPROVE')))['ready']===false,'rework requires previous reviewer approval');
$check($inspect($reworkDoc,$reworkTasks,array_values(array_filter($reworkEvents,fn ($x)=>$x['action_code']!=='APPROVER_REJECT')))['ready']===false,'rework requires approver reject');

$gaReworkEvents=[...$gaEvents,
    ['id'=>'EV5','sequence_no'=>5,'action_code'=>'REVIEWER_APPROVE','to_status'=>'FINANCE_APPROVAL'],
    ['id'=>'EV6','sequence_no'=>6,'action_code'=>'APPROVER_REJECT','to_status'=>'REJECTED_BY_APPROVER'],
    ['id'=>'EV7','sequence_no'=>7,'action_code'=>'REVIEWER_REWORK','from_status'=>'REJECTED_BY_APPROVER','to_status'=>'FINANCE_REVIEW','metadata'=>['rework_task_id'=>'RW1']]];
$gaReworkTasks=[$exec,$gaTask,[...$gaFinance,'status'=>'APPROVED'],$reworkTask,
    [...$finance2,'metadata'=>['company_code'=>'BKJB','source_chamber'=>'HUMAN_RESOURCE','rework_event_id'=>'EV7']]];
$check($inspect([...$gaDoc,'lock_version'=>7],$gaReworkTasks,$gaReworkEvents)['ready'], 'GA Finance rework allowed after GA approval');
$check($inspect([...$gaDoc,'lock_version'=>7],$gaReworkTasks,array_values(array_filter($gaReworkEvents,fn($x)=>$x['action_code']!=='GA_SUBMIT')))['ready']===false,'GA rework requires GA_SUBMIT history');

echo "PASS ERP-V6-I05: {$checks} handoff integrity checks\n";
