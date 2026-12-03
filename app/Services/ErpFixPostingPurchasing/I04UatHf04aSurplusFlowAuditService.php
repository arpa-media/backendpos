<?php

declare(strict_types=1);

namespace App\Services\ErpFixPostingPurchasing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only UAT inspection: no transaction, lock, schema change, or GL write. */
final class I04UatHf04aSurplusFlowAuditService
{
    private const CONTRACT = 'ERP-FIX-POSTING-PURCHASING-I04-UAT-HF04A';

    public function inspect(string $company, ?string $requestId, bool $list = false): array
    {
        $base = [
            'contract' => self::CONTRACT,
            'mode' => 'READ_ONLY',
            'database_writes' => 0,
            'gl_writes' => 0,
            'source_status_changed' => false,
            'company_code' => $company,
            'target_flow' => 'REVIEWER_SELECTS_BANK__REQUESTER_PROOF__REVIEWER_VERIFIES__FINAL_REVIEW__FINAL_APPROVER',
            'bank_approver_gate_removed' => false,
        ];
        if (!in_array($company, ['BKJB', 'MDMF', 'APB'], true)) {
            return [...$base, 'status' => 'SAFE_STOP', 'blockers' => ['COMPANY_REQUIRED_BKJB_MDMF_APB']];
        }
        $required = [
            'pur_v2_requests', 'pur_v2_realizations', 'pur_v2_surplus_returns',
            'pur_v2_approval_tasks', 'pur_v2_surplus_return_proofs',
            'pur_v2_tax_reviews', 'pur_v2_tax_documents', 'finance_treasury_accounts',
        ];
        $missing = array_values(array_filter($required, static fn (string $t): bool => !Schema::hasTable($t)));
        if ($missing !== []) {
            return [...$base, 'status' => 'SAFE_STOP_SCHEMA_REQUIRED', 'missing_tables' => $missing];
        }
        if ($list) {
            $rows = DB::table('pur_v2_requests as r')
                ->join('pur_v2_realizations as z', 'z.request_id', '=', 'r.id')
                ->where('r.company_code', $company)
                ->where('r.mode', 'PENGAJUAN')
                ->where('z.classification', 'LEBIH')
                ->orderByDesc('r.updated_at')
                ->limit(20)
                ->get(['r.id', 'r.request_number', 'r.status', 'z.difference_amount'])
                ->map(static fn (object $r): array => [
                    'request_id' => (string) $r->id,
                    'request_number' => (string) $r->request_number,
                    'source_status' => (string) $r->status,
                    'surplus_amount' => (string) $r->difference_amount,
                ])->all();
            return [...$base, 'status' => 'LIST_READ_ONLY', 'requests' => $rows];
        }
        if (!is_string($requestId) || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $requestId)) {
            return [...$base, 'status' => 'SAFE_STOP', 'blockers' => ['REQUEST_ULID_REQUIRED_OR_INVALID']];
        }
        $request = DB::table('pur_v2_requests')->where('id', $requestId)
            ->where('company_code', $company)->first();
        if (!$request) {
            return [...$base, 'status' => 'SAFE_STOP_NOT_FOUND_OR_OTHER_PT', 'request_id' => $requestId];
        }
        $real = DB::table('pur_v2_realizations')->where('request_id', $requestId)->first();
        $surplus = DB::table('pur_v2_surplus_returns')->where('request_id', $requestId)
            ->orderByDesc('round_no')->first();
        $task = $surplus && $surplus->approval_task_id
            ? DB::table('pur_v2_approval_tasks')->where('id', (string) $surplus->approval_task_id)->first()
            : null;
        $tax = DB::table('pur_v2_tax_reviews')->where('request_id', $requestId)->first();
        $taxTask = $tax && $tax->current_approval_task_id
            ? DB::table('pur_v2_approval_tasks')->where('id', (string) $tax->current_approval_task_id)->first()
            : null;
        $requiredDocs = $tax ? json_decode((string) $tax->required_document_types, true) : [];
        $taxDocuments = [];
        foreach (is_array($requiredDocs) ? $requiredDocs : [] as $type) {
            $doc = DB::table('pur_v2_tax_documents')->where('tax_review_id', (string) $tax->id)
                ->where('review_round', (int) $tax->review_round)
                ->where('document_type', (string) $type)
                ->orderByDesc('version_no')->first();
            $taxDocuments[] = ['type' => (string) $type,
                'latest_status' => $doc ? (string) $doc->status : 'MISSING'];
        }
        $bankCounts = DB::table('finance_treasury_accounts')
            ->where('company_code', $company)->where('is_active', true)
            ->where('account_type', 'BANK')->count();
        $proofCount = $surplus ? DB::table('pur_v2_surplus_return_proofs')
            ->where('surplus_return_id', (string) $surplus->id)->count() : 0;
        $blockers = [];
        if (!$real) $blockers[] = 'REALIZATION_NOT_FOUND';
        if ((string) $request->mode !== 'PENGAJUAN') $blockers[] = 'NOT_PENGAJUAN';
        if ($real && (string) $real->classification !== 'LEBIH') $blockers[] = 'NOT_SURPLUS';
        if (!in_array((string) $request->status,
            ['REALIZATION_SUBMITTED', 'SURPLUS_RETURN_PENDING', 'SURPLUS_RETURN_VERIFICATION', 'FINAL_REVIEW'], true)) {
            $blockers[] = 'OUTSIDE_ACTIVE_SURPLUS_WORKFLOW';
        }
        if ($surplus && (string) $surplus->status !== 'REJECTED') {
            $blockers[] = 'EXISTING_SURPLUS_ROUND_MUST_BE_PRESERVED_NO_AUTO_MIGRATION';
        }
        if ($bankCounts === 0) $blockers[] = 'NO_ACTIVE_PT_TREASURY_BANK';
        return [
            ...$base, 'request_id' => $requestId,
            'request_number' => (string) $request->request_number,
            'source_status' => (string) $request->status,
            'mode' => 'READ_ONLY',
            'category_code' => (string) $request->category_code,
            'realization' => $real ? [
                'classification' => (string) $real->classification,
                'released_amount' => (string) $real->released_amount,
                'actual_total' => (string) $real->actual_total,
                'surplus_amount' => (string) $real->difference_amount,
            ] : null,
            'surplus' => $surplus ? [
                'id' => (string) $surplus->id,
                'round_no' => (int) $surplus->round_no,
                'status' => (string) $surplus->status,
                'receiving_bank_selected' => $surplus->receiving_treasury_account_id !== null,
                'proof_count' => $proofCount,
                'bank_selection_task' => $task ? [
                    'step_code' => (string) $task->step_code,
                    'status' => (string) $task->status,
                    'assigned_role' => (string) $task->assigned_role,
                    'assigned_access_level' => (string) $task->assigned_access_level,
                ] : null,
                'bank_credit_verified' => (string) $surplus->status === 'VERIFIED'
                    && $surplus->verify_event_id !== null,
            ] : null,
            'tax' => $tax ? [
                'status' => (string) $tax->status,
                'review_round' => (int) $tax->review_round,
                'required_documents' => $taxDocuments,
                'approval_task_status' => $taxTask ? (string) $taxTask->status : null,
            ] : null,
            'treasury' => ['active_bank_accounts_for_pt' => $bankCounts,
                'bank_account_numbers_exposed' => false],
            'known_runtime_contracts_to_refactor' => [
                'PUR_V2_STATE_MACHINE_CLASSIFY_SURPLUS',
                'I12_SURPLUS_SELECTION_PROOF_AND_LEGACY_APPROVAL_TASK',
                'I12_REQUESTER_APPROVED_BANK_NUMBER_GATE_HF03',
                'I13_TAX_QUEUE_AND_FINAL_REVIEW_GATE_HF01',
                'I27_VARIANCE_EVIDENCE_APPROVAL_ASSERTION',
                'I11_FINAL_REVIEW_AND_I20D_NATIVE_V11_GP_PARITY',
            ],
            'status' => $blockers === [] ? 'AUDIT_COMPLETE_NEW_FLOW_ELIGIBLE_AFTER_CODE_CHANGE'
                : 'AUDIT_COMPLETE_REVIEW_REQUIRED',
            'blockers' => $blockers,
            'next_step' => 'Jangan ubah status/surplus manual. HF04B harus mengakomodir bank selection oleh Reviewer, tanpa persetujuan rekening terpisah, sambil mempertahankan bukti uang masuk dan final approval.',
        ];
    }
}
