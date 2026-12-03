<?php
/** php backend/tests/Unit/PurchasingV2/V6I02ExecutiveTaskGateSmoke.php */
declare(strict_types=1);
require_once dirname(__DIR__, 3).'/app/Domain/PurchasingV2/FundRequestV2V6I02ExecutiveTaskGate.php';
use App\Domain\PurchasingV2\FundRequestV2V6I02ExecutiveTaskGate as Gate;
$n = 0;
$check = static function (bool $condition, string $title) use (&$n): void {
    ++$n;
    if (!$condition) { fwrite(STDERR, "FAIL: {$title}\n"); exit(1); }
};
$doc = (object) ['mode'=>'PENGAJUAN','status'=>'SUBMITTED','source_chamber'=>'HUMAN_RESOURCE','approval_chamber'=>'HUMAN_RESOURCE'];
$task = (object) ['id'=>'task01','step_code'=>'EXECUTIVE','status'=>'PENDING','round_no'=>1,'assigned_role'=>'HUMAN_RESOURCE','assigned_access_level'=>'EXECUTIVE'];
$check(Gate::pendingTask($doc, [$task]) === $task,'HR pending task actionable');
$check(Gate::assertPending($doc, [$task]) === $task,'assert returns exact task');
$check(Gate::pendingTask($doc, []) === null,'missing task denied');
$check(Gate::pendingTask($doc, [$task, clone $task]) === null,'duplicate tasks denied');
$check(Gate::pendingTask((object)[...((array)$doc), 'status'=>'FINANCE_REVIEW'], [$task]) === null,'finance stage denied');
$check(Gate::pendingTask((object)[...((array)$doc), 'mode'=>'REALISASI'], [$task]) === null,'other mode denied');
$check(Gate::pendingTask((object)[...((array)$doc), 'approval_chamber'=>'FINANCE'], [$task]) === null,'chamber mismatch denied');
$check(Gate::pendingTask($doc, [(object)[...((array)$task),'status'=>'APPROVED']]) === null,'processed task denied');
$check(Gate::pendingTask($doc, [(object)[...((array)$task),'step_code'=>'GA']]) === null,'GA task denied');
$check(Gate::pendingTask($doc, [(object)[...((array)$task),'assigned_role'=>'FINANCE']]) === null,'task assigned to other chamber denied');
$check(Gate::pendingTask($doc, [(object)[...((array)$task),'assigned_access_level'=>'DEFAULT']]) === null,'wrong Executive level denied');
$check(Gate::pendingTask($doc, [(object)[...((array)$task),'id'=>'']]) === null,'missing task id denied');
$check(Gate::pendingTask($doc, [(object)[...((array)$task),'round_no'=>0]]) === null,'invalid round denied');
$check(Gate::pendingTask($doc, [(object)['step_code'=>'FINANCE_REVIEW','status'=>'PENDING'], $task]) === $task,'ignore other stage task');
try { Gate::assertPending($doc, [$task, clone $task]); $check(false,'duplicate throws'); }
catch (DomainException $e) { $check(str_contains($e->getMessage(), 'sudah diproses'), 'duplicate throws safe conflict'); }
echo "PASS V6-I02: {$n} task-gate checks\n";
