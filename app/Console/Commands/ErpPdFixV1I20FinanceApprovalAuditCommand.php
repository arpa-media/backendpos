<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\PurchasingV2\FundRequestV2I20FinanceApproverContract as Contract;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2MatrixAccessService;
use App\Services\PurchasingV2\FundRequestV2V7I03DataScopeService;
use App\Services\PurchasingV2\FundRequestV2V7I07FinanceProofService;
use Illuminate\Console\Command;
use Throwable;

/** Read-only live check for actor, PT scope, Matrix/Spatie, task and evidence. */
final class ErpPdFixV1I20FinanceApprovalAuditCommand extends Command
{
    protected $signature = 'erp-pd:i20-finance-approval-audit
        {--user= : Exact actor ULID (required)}
        {--request= : Exact PRv2 ULID (optional)}
        {--company= : Optional BKJB/MDMF/APB filter}
        {--strict : Fail when actor or an inspected task is not actionable}';

    protected $description = 'I20: read-only EXECUTIVE/FINANCE_APPROVAL contract, task/Matrix/Spatie/PT/proof audit';

    public function handle(): int
    {
        $id = trim((string) $this->option('user'));
        $requestId = trim((string) $this->option('request'));
        $company = strtoupper(trim((string) $this->option('company')));
        if ($id === '' || ($company !== '' && !in_array($company, ['BKJB','MDMF','APB'], true))) {
            $this->error('User ULID required; company must be BKJB/MDMF/APB.');
            return self::FAILURE;
        }
        $user = User::query()->find($id);
        if (!$user) { $this->error('Actor not found.'); return self::FAILURE; }

        $scope = app(FundRequestV2V7I03DataScopeService::class);
        $identity = $scope->identity($user);
        $validIdentity = $identity['active'] && Contract::actor($identity['role'], $identity['level']);
        $query = FundRequestV2::query()->where('mode', 'PENGAJUAN')->where('status', 'FINANCE_APPROVAL');
        if ($requestId !== '') $query->whereKey($requestId);
        if ($company !== '') $query->where('company_code', $company);
        $records = $query->orderBy('id')->limit($requestId !== '' ? 1 : 20)->get();
        $access = app(FundRequestV2MatrixAccessService::class);
        $proof = app(FundRequestV2V7I07FinanceProofService::class);
        $findings = [];
        foreach ($records as $doc) {
            $tasks = $doc->approvalTasks()->where('step_code', 'FINANCE_APPROVAL')
                ->where('status', 'PENDING')->get(['id','assigned_role','assigned_access_level','assigned_user_id']);
            $task = $tasks->count() === 1 ? $tasks->first() : null;
            $taskEligible = $task && Contract::pendingTask(
                (string) $task->assigned_role, (string) $task->assigned_access_level)
                && (!$task->assigned_user_id || (string) $task->assigned_user_id === $id);
            $view = false; $process = false; $viewError = ''; $processError = '';
            try { $access->assertCanView($doc, $user); $view = true; }
            catch (Throwable $e) { $viewError = class_basename($e); }
            try { $access->authorize($doc, 'APPROVER_APPROVE', $id); $process = true; }
            catch (Throwable $e) { $processError = class_basename($e); }
            $evidence = $proof->inspect($doc, 'FINANCE_APPROVAL', $id);
            $findings[] = [
                'request_id' => (string) $doc->getKey(),
                'company' => (string) $doc->company_code,
                'pending_count' => $tasks->count(),
                'task_assignment' => $task ? (string) $task->assigned_role.'/'.(string) $task->assigned_access_level : null,
                'legacy_task' => $task && (string) $task->assigned_role === 'FINANCE',
                'task_eligible' => (bool) $taskEligible,
                'pt_scoped' => $scope->permits($user, $doc),
                'matrix_spatie_view' => $view,
                'matrix_spatie_process' => $process,
                'view_error' => $viewError,
                'process_error' => $processError,
                'handoff_ready' => (bool) $evidence['ready'],
                'handoff_reason' => (string) $evidence['reason'],
                'actionable' => $validIdentity && $taskEligible && $view && $process && $evidence['ready'],
            ];
        }
        $allReady = $validIdentity && $user->can('purchasing_v2.approval.finance_approver.view')
            && $user->can('purchasing_v2.approval.finance_approver.process')
            && ($requestId === '' || count($findings) === 1)
            && !in_array(false, array_column($findings, 'actionable'), true);
        $this->line(json_encode([
            'contract' => 'ERP-PD-FIX-V1-I20', 'mode' => 'READ_ONLY',
            'actor' => $id, 'identity' => $identity, 'required_identity' => Contract::ROLE.'/'.Contract::LEVEL,
            'actor_identity_match' => $validIdentity,
            'spatie_view' => $user->can('purchasing_v2.approval.finance_approver.view'),
            'spatie_process' => $user->can('purchasing_v2.approval.finance_approver.process'),
            'records' => $findings, 'records_checked' => count($findings),
            'status' => $allReady ? 'READY_FOR_HTTP_NEGATIVE_TEST' : 'REVIEW_REQUIRED',
            'database_writes' => 0,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $this->option('strict') && !$allReady ? self::FAILURE : self::SUCCESS;
    }
}
