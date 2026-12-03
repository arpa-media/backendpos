<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2MatrixAccessService;
use App\Services\PurchasingV2\FundRequestV2V6I05HandoffService;
use App\Services\PurchasingV2\FundRequestV2V7I03DataScopeService;
use App\Services\PurchasingV2\FundRequestV2V7I07FinanceProofService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * I07 read-only readiness gate for ONE existing PRv2 document and ONE reviewer.
 * Does not invoke approval/PO/release/GL writes or impersonate a login session.
 * Its output is diagnostic evidence, never authorization to perform decisions.
 */
final class ErpPdFixV1I07ReadinessCommand extends Command
{
    protected $signature = 'erp-pd:i07-readiness
        {--request= : Exact PRv2 request number or ULID}
        {--reviewer= : Exact reviewer username or NISJ}
        {--strict : Exit nonzero if document readiness evidence has blockers}';

    protected $description = 'I07 read-only PRv2 lifecycle, Purchasing V1 separation, Matrix, PO, GR and GL evidence audit';

    public function handle(FundRequestV2MatrixAccessService $matrix, FundRequestV2V7I03DataScopeService $scope): int
    {
        try {
            $request = trim((string) $this->option('request'));
            $reviewer = trim((string) $this->option('reviewer'));
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.\/-]{2,127}$/D', $request)
                || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $reviewer)) {
                throw new RuntimeException('Use exact --request=<number-or-ULID> and --reviewer=<username-or-NISJ>.');
            }
            if ((bool) config('permission.teams', false) || !array_key_exists('web', (array) config('auth.guards', []))) {
                throw new RuntimeException('Spatie must use canonical web guard with teams=false.');
            }
            foreach (['users', 'pur_v2_requests', 'pur_v2_request_events', 'pur_v2_approval_tasks',
                'finance_companies', 'access_roles', 'access_levels', 'user_access_assignments',
                'access_menus', 'access_role_menu_permissions', 'permissions'] as $tableName) {
                if (!Schema::hasTable($tableName)) throw new RuntimeException('Missing prerequisite table: '.$tableName);
            }
            $documents = FundRequestV2::query()->where(static fn ($q) =>
                $q->where('request_number', $request)->orWhere('id', $request))->limit(2)->get();
            $reviewers = User::query()->where(static fn ($q) =>
                $q->where('username', $reviewer)->orWhere('nisj', $reviewer))->limit(2)->get();
            if ($documents->count() !== 1 || $reviewers->count() !== 1) {
                throw new RuntimeException('Exact document and reviewer must each resolve to one record.');
            }
            /** @var FundRequestV2 $doc */
            $doc = $documents->first();
            /** @var User $actor */
            $actor = $reviewers->first();

            // Bounded history. A scan truncated at 500 is explicitly noted.
            $events = DB::table('pur_v2_request_events')->where('request_id', $doc->getKey())
                ->orderByDesc('sequence_no')->limit(501)->get(['sequence_no', 'action_code', 'from_status', 'to_status']);
            $tasks = DB::table('pur_v2_approval_tasks')->where('request_id', $doc->getKey())
                ->orderByDesc('created_at')->limit(101)->get(['step_code', 'round_no', 'status', 'assigned_role', 'assigned_access_level']);
            $truncated = $events->count() > 500 || $tasks->count() > 100;
            $actions = $events->take(500)->pluck('action_code')->map('strval')->all();
            $pending = $tasks->take(100)->filter(static fn ($t) => (string) $t->status === 'PENDING');
            $pendingByStep = $pending->countBy(static fn ($t) => (string) $t->step_code)->all();
            $mode = (string) $doc->mode;
            $status = (string) $doc->status;
            $company = (string) $doc->company_code;
            $blockers = [];
            $warnings = [];
            if ($truncated) $warnings[] = 'HISTORY_TRUNCATED: only latest 500 events / 100 tasks scanned.';
            if (!in_array($company, ['BKJB', 'MDMF', 'APB'], true)) $blockers[] = 'UNKNOWN_PT';
            if ($mode === 'PENGAJUAN') {
                if ($status === 'FINANCE_REVIEW') {
                    if (($pendingByStep['FINANCE_REVIEW'] ?? 0) !== 1) $blockers[] = 'FINANCE_REVIEW_PENDING_TASK_NOT_UNIQUE';
                    if (!array_intersect($actions, ['ROUTE_TO_FINANCE', 'GA_SUBMIT'])) $blockers[] = 'FINANCE_HANDOFF_EVENT_MISSING_IN_SCAN';
                }
                if ($status === 'FINANCE_APPROVAL' && ($pendingByStep['FINANCE_APPROVAL'] ?? 0) !== 1) {
                    $blockers[] = 'FINANCE_APPROVAL_PENDING_TASK_NOT_UNIQUE';
                }
                if ($status === 'GA_REVIEW' && in_array((string) $doc->category_code, ['ASSET', 'SERVICE'], true)
                    && ($pendingByStep['GA'] ?? 0) !== 1) $blockers[] = 'GA_PENDING_TASK_NOT_UNIQUE';
            }

            // Counts are deliberately source-key scoped. Do not merge legacy rows.
            $tables = ['pur_v2_purchase_orders', 'pur_v2_ap_liabilities', 'pur_v2_goods_receipts',
                'pur_v2_finance_settlements', 'pur_fund_requests', 'finance_v11_i14_events', 'finance_general_postings'];
            $present = [];
            foreach ($tables as $tableName) $present[$tableName] = Schema::hasTable($tableName);
            $count = static fn (string $table): ?int => $present[$table]
                ? (int) DB::table($table)->where('request_id', $doc->getKey())->count() : null;
            $po = $count('pur_v2_purchase_orders');
            $ap = $count('pur_v2_ap_liabilities');
            $gr = $count('pur_v2_goods_receipts');
            $settlement = $count('pur_v2_finance_settlements');
            $legacyIdCollision = $present['pur_fund_requests']
                ? (int) DB::table('pur_fund_requests')->where('source_id', $doc->getKey())->count() : null;
            $legacyNumberCollision = $present['pur_fund_requests']
                ? (int) DB::table('pur_fund_requests')->where('request_number', (string) $doc->request_number)->count() : null;
            if ($mode === 'REIMBURSE' && ($po ?? 0) > 0) $blockers[] = 'REIMBURSE_MUST_NOT_CREATE_PO';
            if ($mode === 'PENGAJUAN') {
                $poRequired = ['PO_ISSUED', 'FUNDS_RELEASED', 'REALIZATION_SUBMITTED', 'SHORTFALL_APPROVAL',
                    'SHORTFALL_RELEASED', 'SURPLUS_RETURN_PENDING', 'SURPLUS_RETURN_VERIFICATION',
                    'TAX_DOCUMENTS_REQUIRED', 'FINAL_REVIEW', 'FINAL_APPROVAL', 'GR_COMPLETED', 'SETTLED'];
                if (in_array($status, $poRequired, true) && $po !== 1) $blockers[] = 'PO_NOT_EXACTLY_ONE';
                if (in_array($status, $poRequired, true) && $ap !== 1) $blockers[] = 'AP_NOT_EXACTLY_ONE';
                if (in_array($status, ['GR_COMPLETED', 'SETTLED'], true) && $gr !== 1) $blockers[] = 'GR_NOT_EXACTLY_ONE';
                if ($status === 'SETTLED' && $settlement !== 1) $blockers[] = 'SETTLEMENT_NOT_EXACTLY_ONE';
            }
            if ($po !== null && $po > 1) $blockers[] = 'DUPLICATE_PRV2_PO';
            if ($ap !== null && $ap > 1) $blockers[] = 'DUPLICATE_PRV2_AP';
            if (($legacyIdCollision ?? 0) > 0) $warnings[] = 'LEGACY_SOURCE_ID_MATCH: inspect existing integration, never auto-copy.';
            if (($legacyNumberCollision ?? 0) > 0) $warnings[] = 'LEGACY_REQUEST_NUMBER_MATCH: source identifiers are independent.';

            $identity = $scope->identity($actor);
            $scopePermits = $scope->permits($actor, $doc);
            $matrixView = false;
            $reviewerView = null;
            try { $matrix->assertCanView($doc, $actor); $matrixView = true; }
            catch (AuthorizationException|\DomainException $ignored) { /* Denied, not a grant. */ }
            if (method_exists($matrix, 'assertCanViewFinanceReviewerDocument')) {
                $reviewerView = false;
                try { $matrix->assertCanViewFinanceReviewerDocument($doc, $actor); $reviewerView = true; }
                catch (AuthorizationException|\DomainException $ignored) { /* Denied, not a grant. */ }
            } else {
                $warnings[] = 'I05_REVIEWER_VIEW_GATE_NOT_PRESENT';
            }
            $roleMatches = ($identity['role'] ?? null) === 'FINANCE' && ($identity['level'] ?? null) === 'REVIEWER';
            if (!$roleMatches) $blockers[] = 'REVIEWER_ROLE_LEVEL_NOT_FINANCE_REVIEWER';
            if (!$scopePermits) $blockers[] = 'REVIEWER_HR_PT_SCOPE_DENIED';
            if (!$matrixView || $reviewerView !== true) $blockers[] = 'REVIEWER_MATRIX_DOCUMENT_VIEW_DENIED';
            $spatieView = $actor->can('purchasing_v2.approval.finance_reviewer.view');
            $spatieProcess = $actor->can('purchasing_v2.approval.finance_reviewer.process');
            if (!$spatieView) $blockers[] = 'REVIEWER_SPATIE_VIEW_MISSING';
            $decisionMatrix = null;
            $handoffReady = null;
            $financeProofReady = null;
            if ($mode === 'PENGAJUAN' && $status === 'FINANCE_REVIEW') {
                if (!$spatieProcess) $blockers[] = 'REVIEWER_SPATIE_PROCESS_MISSING';
                $decisionMatrix = false;
                try { $matrix->authorize($doc, 'REVIEWER_APPROVE', (string) $actor->getKey()); $decisionMatrix = true; }
                catch (AuthorizationException|\DomainException $ignored) { /* Read-only decision gate. */ }
                if (!$decisionMatrix) $blockers[] = 'REVIEWER_MATRIX_PROCESS_DENIED';
                $handoffReady = app(FundRequestV2V6I05HandoffService::class)
                    ->inspect($doc, (string) $actor->getKey())['ready'] === true;
                $financeProofReady = app(FundRequestV2V7I07FinanceProofService::class)
                    ->inspect($doc, 'FINANCE_REVIEW', (string) $actor->getKey())['ready'] === true;
                if (!$handoffReady) $blockers[] = 'V6_EXECUTIVE_GA_HANDOFF_INVALID';
                if (!$financeProofReady) $blockers[] = 'V7_FINANCE_PROOF_INVALID';
            }

            // GL sidecar is NOT proof that a general posting has reached POSTED.
            $accounting = [];
            if ($present['finance_v11_i14_events']) {
                $glRows = DB::table('finance_v11_i14_events')->where('request_id', $doc->getKey())
                    ->orderBy('stage')->limit(12)->get(['stage', 'status', 'general_posting_id', 'company_code']);
                foreach ($glRows as $row) {
                    $generalStatus = null;
                    $matchedCompany = null;
                    if ($row->general_posting_id && $present['finance_general_postings']) {
                        $posting = DB::table('finance_general_postings')->where('id', $row->general_posting_id)
                            ->first(['status', 'company_code']);
                        $generalStatus = $posting?->status;
                        $matchedCompany = $posting !== null && (string) $posting->company_code === $company;
                    }
                    if ($row->general_posting_id && ($generalStatus === null || !$matchedCompany)) {
                        $blockers[] = 'GL_POSTING_REFERENCE_OR_COMPANY_MISMATCH';
                    }
                    if ((string) $row->status === 'POSTED' && $generalStatus !== 'POSTED') {
                        $blockers[] = 'POSTED_SIDECAR_WITHOUT_POSTED_GL';
                    }
                    $accounting[] = ['stage' => (string) $row->stage, 'sidecar_status' => (string) $row->status,
                        'has_general_posting' => $row->general_posting_id !== null,
                        'general_posting_status' => $generalStatus, 'pt_match' => $matchedCompany];
                }
            } else {
                $warnings[] = 'FINANCE_V11_I14_NOT_PRESENT: no GL proof can be asserted.';
            }

            $bridgeRoute = Route::has('purchasing-v2.erp-pd-i06.bridge.index')
                && Route::has('purchasing-v2.erp-pd-i06.bridge.show');
            if (!$bridgeRoute) $blockers[] = 'I06_PURCHASING_BRIDGE_ROUTES_MISSING';
            if (!$present['pur_v2_purchase_orders']) $blockers[] = 'PRV2_PO_TABLE_MISSING';
            if (!$present['pur_fund_requests']) $warnings[] = 'LEGACY_FUND_REQUEST_TABLE_MISSING';

            $blockers = array_values(array_unique($blockers));
            $this->line(json_encode([
                'contract' => 'ERP-PD-FIX-V1-I07', 'mode' => 'READ_ONLY',
                'status' => $blockers === [] ? 'READY_FOR_HTTP_NEGATIVE_TESTS' : 'BLOCKED_REVIEW_REQUIRED',
                'request_id_sha256' => hash('sha256', (string) $doc->getKey()),
                'reviewer_user_sha256' => hash('sha256', (string) $actor->getKey()),
                'document' => ['source' => 'PRV2', 'mode' => $mode, 'status' => $status,
                    'company_code' => $company, 'source_chamber' => (string) $doc->source_chamber,
                    'category_code' => (string) $doc->category_code, 'lock_version' => (int) $doc->lock_version],
                'matrix' => ['reviewer_role_level' => $roleMatches, 'hr_pt_scope' => $scopePermits,
                    'document_view' => $matrixView, 'reviewer_view' => $reviewerView,
                    'spatie_view' => $spatieView, 'spatie_process' => $spatieProcess,
                    'matrix_process' => $decisionMatrix],
                'workflow' => ['event_actions_in_scan' => array_values(array_unique($actions)),
                    'pending_by_step' => $pendingByStep, 'history_truncated' => $truncated,
                    'v6_handoff_ready' => $handoffReady, 'v7_finance_proof_ready' => $financeProofReady],
                'purchasing' => ['bridge_routes' => $bridgeRoute, 'prv2_po_count' => $po,
                    'prv2_ap_count' => $ap, 'prv2_gr_count' => $gr, 'prv2_settlement_count' => $settlement,
                    'legacy_same_source_id_count' => $legacyIdCollision,
                    'legacy_same_number_count' => $legacyNumberCollision],
                'accounting' => $accounting, 'blockers' => $blockers, 'warnings' => $warnings,
                'next_gate' => 'Run I07 GET-only HTTP canary with allowed, denied, POS tokens; then browser/mobile QA.',
                'database_writes' => 0,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            return ((bool) $this->option('strict') && $blockers !== []) ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error(json_encode(['contract' => 'ERP-PD-FIX-V1-I07', 'mode' => 'READ_ONLY',
                'status' => 'AUDIT_FAILED', 'error_type' => class_basename($exception),
                'message' => $exception instanceof RuntimeException ? $exception->getMessage() : 'Consult application log (sensitive message withheld).',
                'database_writes' => 0], JSON_UNESCAPED_SLASHES));
            return self::FAILURE;
        }
    }
}
