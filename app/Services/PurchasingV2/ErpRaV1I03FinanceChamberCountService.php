<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2I20FinanceApproverContract;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * I03 read-only Chamber KPI. Each candidate is re-authorized using the same
 * canonical Matrix/Spatie + PT/outlet + SoD policy as the workflow actions.
 * One bounded scan for the three relevant stages, never six queue downloads.
 */
final class ErpRaV1I03FinanceChamberCountService
{
    private const SCAN_LIMIT = 2500;
    private const COMPANIES = ['BKJB', 'MDMF', 'APB'];

    public function __construct(
        private readonly FundRequestV2MatrixAccessService $matrix,
        private readonly FundRequestV2V7I03DataScopeService $scope,
    ) {}

    public function summary(User $actor, ?string $company = null): array
    {
        if (!$actor->is_active) throw new AuthorizationException('Akun tidak aktif.');
        $company = strtoupper(trim((string) $company));
        if ($company !== '' && !in_array($company, self::COMPANIES, true)) {
            throw new \DomainException('PT tidak valid.');
        }

        $identity = $this->scope->identity($actor);
        $reviewer = $identity['active'] && $identity['role'] === 'FINANCE'
            && $identity['level'] === 'REVIEWER';
        $approver = $identity['active'] && FundRequestV2I20FinanceApproverContract::actor(
            $identity['role'], $identity['level']);
        $permission = $reviewer ? 'purchasing_v2.approval.finance_reviewer.process'
            : 'purchasing_v2.approval.finance_approver.process';
        if ((!$reviewer && !$approver) || !$actor->can($permission)) {
            throw new AuthorizationException('Tidak ada hak Process Finance pada role/level aktif.');
        }
        foreach (['pur_v2_requests', 'pur_v2_approval_tasks', 'pur_v2_request_events',
            'pur_v2_purchase_orders', 'pur_v2_disbursements', 'pur_v2_realizations',
            'pur_v2_i11_final_reviews', 'pur_v2_i11_acceptance_drafts',
            'pur_v2_final_reviews', 'pur_v2_goods_receipts', 'pur_v2_finance_settlements'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new \DomainException('Skema Purchasing V2 belum siap untuk KPI Finance.');
            }
        }
        $this->assertMatrixProcess($actor, $reviewer ? 'pur-v2-approval-finance-reviewer'
            : 'pur-v2-approval-finance-approver');

        // A missing Matrix Process grant is denied for every document through
        // authorize(); Spatie alone cannot produce a positive count.
        $candidate = FundRequestV2::query()->where('mode', 'PENGAJUAN');
        if ($company !== '') $candidate->where('company_code', $company);
        $candidate->where(function ($query) use ($reviewer, $actor): void {
            if ($reviewer) {
                $query->where(function ($q): void {
                    $q->where('status', 'FINANCE_REVIEW')
                        ->whereHas('approvalTasks', fn ($t) => $t->where('step_code', 'FINANCE_REVIEW')
                            ->where('status', 'PENDING')->where('assigned_role', 'FINANCE')
                            ->where('assigned_access_level', 'REVIEWER'));
                })->orWhere(function ($q): void {
                    $q->where('status', 'PO_ISSUED')
                        ->whereHas('events', fn ($e) => $e->where('action_code', 'APPROVER_APPROVE'))
                        ->whereExists(fn ($e) => $e->selectRaw('1')->from('pur_v2_purchase_orders as po')
                            ->whereColumn('po.request_id', 'pur_v2_requests.id'))
                        ->whereNotExists(fn ($e) => $e->selectRaw('1')->from('pur_v2_disbursements as d')
                            ->whereColumn('d.request_id', 'pur_v2_requests.id'));
                })->orWhere(function ($q): void {
                    $q->where('status', 'FINAL_REVIEW')
                        ->whereExists(fn ($e) => $e->selectRaw('1')->from('pur_v2_realizations as r')
                            ->whereColumn('r.request_id', 'pur_v2_requests.id')
                            ->where('r.classification', 'SESUAI'))
                        ->whereNotExists(fn ($e) => $e->selectRaw('1')->from('pur_v2_i11_acceptance_drafts as d')
                            ->whereColumn('d.request_id', 'pur_v2_requests.id'))
                        ->whereNotExists(fn ($e) => $e->selectRaw('1')->from('pur_v2_final_reviews as f')
                            ->whereColumn('f.request_id', 'pur_v2_requests.id'))
                        ->whereNotExists(fn ($e) => $e->selectRaw('1')->from('pur_v2_goods_receipts as g')
                            ->whereColumn('g.request_id', 'pur_v2_requests.id'))
                        ->whereNotExists(fn ($e) => $e->selectRaw('1')->from('pur_v2_finance_settlements as s')
                            ->whereColumn('s.request_id', 'pur_v2_requests.id'));
                });
            } else {
                $query->where(function ($q): void {
                    $q->where('status', 'FINANCE_APPROVAL')
                        ->whereHas('approvalTasks', fn ($t) => $t->where('step_code', 'FINANCE_APPROVAL')
                            ->where('status', 'PENDING')->where('assigned_access_level', 'APPROVER')
                            ->whereIn('assigned_role', ['EXECUTIVE', 'FINANCE']));
                })->orWhere(function ($q): void {
                    $q->where('status', 'FINAL_APPROVAL')
                        ->whereHas('approvalTasks', fn ($t) => $t->where('step_code', 'FINAL_APPROVAL')
                            ->where('status', 'PENDING')->where('assigned_role', 'FINANCE')
                            ->where('assigned_access_level', 'APPROVER'))
                        ->whereExists(fn ($e) => $e->selectRaw('1')->from('pur_v2_i11_final_reviews as f')
                            ->whereColumn('f.request_id', 'pur_v2_requests.id')
                            ->where('f.status', 'PENDING_APPROVAL'))
                        ->whereNotExists(fn ($e) => $e->selectRaw('1')->from('pur_v2_i11_acceptance_drafts as d')
                            ->whereColumn('d.request_id', 'pur_v2_requests.id'));
                });
            }
        });

        $rows = $candidate->orderBy('id')->limit(self::SCAN_LIMIT + 1)->get();
        $partial = $rows->count() > self::SCAN_LIMIT;
        $totals = ['pr_review' => 0, 'po_review' => 0, 'gr_review' => 0,
            'pr_approval' => 0, 'po_approval' => 0, 'gr_approval' => 0];
        $byCompany = [];
        $memo = [];
        $action = $reviewer ? [
            'FINANCE_REVIEW' => ['pr_review', 'REVIEWER_APPROVE'],
            'PO_ISSUED' => ['po_review', 'RECORD_RELEASE'],
            'FINAL_REVIEW' => ['gr_review', 'FINAL_REVIEWER_APPROVE'],
        ] : [
            'FINANCE_APPROVAL' => ['pr_approval', 'APPROVER_APPROVE'],
            'FINAL_APPROVAL' => ['gr_approval', 'FINAL_APPROVER_APPROVE'],
        ];
        foreach ($rows->take(self::SCAN_LIMIT) as $doc) {
            $stage = $action[(string) $doc->status] ?? null;
            if ($stage === null) continue;
            if (!$this->matrix->canReadInBatch($doc, $actor, $memo)) continue;
            try {
                $this->matrix->authorize($doc, $stage[1], (string) $actor->getKey());
            } catch (AuthorizationException|\DomainException) {
                continue;
            }
            if (in_array((string) $doc->status, ['FINANCE_REVIEW', 'FINANCE_APPROVAL', 'FINAL_APPROVAL'], true)) {
                $step = (string) $doc->status;
                $tasks = $doc->approvalTasks()->where('step_code', $step)
                    ->where('status', 'PENDING')->get(['id', 'round_no', 'assigned_role', 'assigned_access_level', 'assigned_user_id']);
                if ($tasks->count() !== 1) continue;
                $task = $tasks->first();
                $assignment = $step === 'FINANCE_REVIEW'
                    ? (string) $task->assigned_role === 'FINANCE' && (string) $task->assigned_access_level === 'REVIEWER'
                    : ($step === 'FINANCE_APPROVAL'
                        ? FundRequestV2I20FinanceApproverContract::pendingTask((string) $task->assigned_role,
                            (string) $task->assigned_access_level)
                        : (string) $task->assigned_role === 'FINANCE' && (string) $task->assigned_access_level === 'APPROVER');
                if (!$assignment || ($task->assigned_user_id !== null
                    && (string) $task->assigned_user_id !== (string) $actor->getKey())) continue;
                if ($step === 'FINAL_APPROVAL') {
                    $latestReview = DB::table('pur_v2_i11_final_reviews')->where('request_id', $doc->getKey())
                        ->orderByDesc('round_no')->first(['approval_task_id', 'round_no', 'status', 'reviewer_user_id']);
                    if (!$latestReview || (string) $latestReview->status !== 'PENDING_APPROVAL'
                        || (string) $latestReview->approval_task_id !== (string) $task->id
                        || (int) $latestReview->round_no !== (int) $task->round_no
                        || (string) $latestReview->reviewer_user_id === (string) $actor->getKey()) continue;
                }
            }
            // A positive KPI is always a pending, authorized *unique request*.
            $totals[$stage[0]]++;
            $pt = (string) $doc->company_code;
            $byCompany[$pt] ??= ['pr_review' => 0, 'po_review' => 0, 'gr_review' => 0,
                'pr_approval' => 0, 'po_approval' => 0, 'gr_approval' => 0];
            $byCompany[$pt][$stage[0]]++;
        }

        return [
            'role' => $reviewer ? 'reviewer' : 'approver',
            'company_code' => $company === '' ? null : $company,
            'counts' => $totals,
            'by_company' => $byCompany,
            'partial' => $partial,
            'scan_limit' => self::SCAN_LIMIT,
            'not_applicable' => ['po_approval'], // No second PO approval stage in canonical flow.
            'gr_semantics' => 'FINAL_REVIEW/FINAL_APPROVAL adalah antrean finalisasi realisasi sebelum GR terbit.',
        ];
    }

    /** Verify the same effective level-specific deny rules even for an EMPTY queue. */
    private function assertMatrixProcess(User $actor, string $menuCode): void
    {
        $assignment = DB::table('user_access_assignments as ua')
            ->join('access_roles as r', 'r.id', '=', 'ua.access_role_id')
            ->leftJoin('access_levels as l', 'l.id', '=', 'ua.access_level_id')
            ->where('ua.user_id', $actor->getKey())->limit(2)
            ->get(['ua.access_role_id', 'ua.access_level_id', 'r.is_active as role_active',
                'l.is_active as level_active']);
        if ($assignment->count() !== 1) throw new AuthorizationException('Assignment Matrix tidak tunggal.');
        $a = $assignment->first();
        if (!$a->role_active || ($a->access_level_id !== null && !$a->level_active)) {
            throw new AuthorizationException('Assignment Matrix tidak aktif.');
        }
        $portal = DB::table('access_portals')->where('code', Catalog::PORTAL_CODE)
            ->where('is_active', true)->first(['id']);
        $registered = Catalog::menus()[$menuCode] ?? null;
        if (!$portal || !$registered) throw new AuthorizationException('Menu KPI tidak terdaftar.');
        $menu = DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', $menuCode)->where('is_active', true)->first();
        if (!$menu || (string) $menu->permission_view !== $registered['permission_view']
            || (string) $menu->permission_update !== $registered['permission_update']) {
            throw new AuthorizationException('Konfigurasi Matrix Finance berbeda dari katalog.');
        }
        $portalRows = DB::table('access_role_portal_permissions')
            ->where('access_role_id', $a->access_role_id)->where('portal_id', $portal->id)
            ->where(fn ($q) => $q->whereNull('access_level_id')
                ->when($a->access_level_id, fn ($q) => $q->orWhere('access_level_id', $a->access_level_id)))
            ->get(['access_level_id', 'can_view']);
        $menuRows = DB::table('access_role_menu_permissions')
            ->where('access_role_id', $a->access_role_id)->where('menu_id', $menu->id)
            ->where(fn ($q) => $q->whereNull('access_level_id')
                ->when($a->access_level_id, fn ($q) => $q->orWhere('access_level_id', $a->access_level_id)))
            ->get(['access_level_id', 'can_view', 'can_edit']);
        $p = $this->matrixRow($portalRows->all(), $a->access_level_id);
        $m = $this->matrixRow($menuRows->all(), $a->access_level_id);
        if (!$p || !$p->can_view || !$m || !$m->can_view || !$m->can_edit) {
            throw new AuthorizationException('Finance Process belum aktif pada Matrix.');
        }
    }

    private function matrixRow(array $rows, ?string $levelId): ?object
    {
        if ($levelId !== null) {
            $exact = array_values(array_filter($rows, fn ($r) => (string) ($r->access_level_id ?? '') === $levelId));
            if (count($exact) > 1) return null;
            if (count($exact) === 1) return $exact[0];
        }
        $base = array_values(array_filter($rows, fn ($r) => $r->access_level_id === null));
        return count($base) === 1 ? $base[0] : null;
    }
}
