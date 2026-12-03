<?php

declare(strict_types=1);

namespace App\Services\ErpFixPostingPurchasing;

use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\PurchasingV2\FundRequestV2ApprovalTask;
use App\Models\PurchasingV2\FundRequestV2Event;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2MatrixAccessService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Explicit, one-request, append-only lineage cutover. Never edits GL or bank movements. */
final class I04UatHf04bPendingCutoverService
{
    public const CONTRACT = 'ERP-FIX-POSTING-PURCHASING-I04-UAT-HF04B';
    public const TARGET_COMPANY = 'BKJB';
    public const TARGET_REQUEST = '01M8CF6Q3GQX6960SBQCJ49ZVR';
    public const TARGET_SURPLUS = '01M8CR02HX3KZPTDAHTT24VBMZ';
    public const TARGET_AMOUNT = '5000.00';
    public const CONFIRM = 'CONVERT BKJB SURPLUS 5000 HF04B';

    public function __construct(private readonly FundRequestV2MatrixAccessService $matrix) {}

    public function preview(string $company, string $request): array
    {
        return $this->inspect($company, $request, false);
    }

    public function execute(string $company, string $request, string $plan, string $nisj): array
    {
        return DB::transaction(function () use ($company, $request, $plan, $nisj): array {
            $before = $this->inspect($company, $request, true);
            if (($before['status'] ?? '') !== 'READY_TO_CONVERT'
                || !hash_equals((string) ($before['plan_id'] ?? ''), $plan)) {
                return [...$before, 'mode' => 'EXECUTE_SAFE_STOP', 'status' => 'SAFE_STOP_STALE_OR_BLOCKED',
                    'database_writes' => 0, 'gl_writes' => 0];
            }
            $doc = FundRequestV2::query()->whereKey($request)->lockForUpdate()->firstOrFail();
            $oldSurplus = DB::table('pur_v2_surplus_returns')->where('id', self::TARGET_SURPLUS)
                ->where('request_id', $request)->lockForUpdate()->first();
            if (!$oldSurplus) throw new DomainException('Data surplus telah berubah.');
            $oldTask = FundRequestV2ApprovalTask::query()->whereKey((string) $oldSurplus->approval_task_id)
                ->lockForUpdate()->firstOrFail();

            $actors = User::query()->where('nisj', $nisj)->limit(2)->get();
            if ($actors->count() !== 1 || !$actors[0]->is_active
                || (string) $actors[0]->getKey() !== (string) $oldSurplus->proposed_by_user_id) {
                throw new DomainException('NISJ harus tepat milik Finance Reviewer awal dan masih aktif.');
            }
            $actor = $actors[0];
            $this->matrix->assertCanView($doc, $actor);
            $this->matrix->authorize($doc, 'CLASSIFY_SURPLUS', (string) $actor->getKey());

            $newTask = new FundRequestV2ApprovalTask();
            $newTask->forceFill([
                'request_id' => $request, 'step_code' => 'SURPLUS_BANK_SELECTION',
                'round_no' => (int) $oldSurplus->round_no, 'status' => 'COMPLETED',
                'assigned_role' => 'FINANCE', 'assigned_access_level' => 'REVIEWER',
                'decision' => 'SELECT_BANK', 'decided_by_user_id' => (string) $actor->getKey(),
                'actor_snapshot' => $this->actor($actor), 'decided_at' => now(),
                'metadata' => [
                    'surplus_id' => self::TARGET_SURPLUS,
                    'company_code' => self::TARGET_COMPANY,
                    'source_chamber' => (string) $doc->source_chamber,
                    'amount' => self::TARGET_AMOUNT,
                    'legacy_task_id' => (string) $oldTask->getKey(),
                    'policy' => 'REVIEWER_SELECTED_NO_BANK_APPROVER_HF04B',
                ],
            ])->save();

            $next = Machine::next((string) $doc->status, 'BANK_SELECTION_CUTOVER',
                (string) $doc->category_code, (string) $doc->mode);
            $version = (int) $doc->lock_version + 1;
            $fingerprint = hash('sha256', implode('|', [self::CONTRACT, $request, $plan, (string) $actor->getKey()]));
            $event = new FundRequestV2Event();
            $event->forceFill([
                'request_id' => $request, 'sequence_no' => $version,
                'action_code' => 'BANK_SELECTION_CUTOVER',
                'from_status' => (string) $doc->status, 'to_status' => $next,
                'actor_user_id' => (string) $actor->getKey(),
                'actor_snapshot' => $this->actor($actor),
                'reason' => 'Konversi terkontrol: pilihan rekening Reviewer; approval rekening lama disupersede tanpa menghapus histori.',
                'idempotency_key' => 'HF04B-CUTOVER-' . self::TARGET_SURPLUS,
                'operation_fingerprint' => $fingerprint,
                'metadata' => [
                    'surplus_id' => self::TARGET_SURPLUS,
                    'old_task_id' => (string) $oldTask->getKey(),
                    'new_task_id' => (string) $newTask->getKey(),
                    'plan_id' => $plan, 'amount' => self::TARGET_AMOUNT,
                    'company_code' => self::TARGET_COMPANY,
                    'history_preserved' => true,
                ],
                'occurred_at' => now(),
            ])->save();

            $oldTask->forceFill([
                'status' => 'SUPERSEDED',
                'decision_reason' => 'Digantikan oleh penetapan rekening Reviewer HF04B. Histori task tetap disimpan.',
                // Do not forge an Approver decision or decided_by_user_id.
            ])->save();

            DB::table('pur_v2_surplus_returns')->where('id', self::TARGET_SURPLUS)->update([
                'status' => 'BANK_SELECTED',
                'approval_task_id' => (string) $newTask->getKey(),
                'updated_at' => now(),
            ]);
            $doc->forceFill(['status' => $next, 'lock_version' => $version,
                'status_changed_at' => now()])->save();

            // Verification is in the SAME transaction, so any mismatch rolls back everything.
            $verified = DB::table('pur_v2_surplus_returns')->where('id', self::TARGET_SURPLUS)
                ->where('status', 'BANK_SELECTED')->where('approval_task_id', (string) $newTask->getKey())
                ->whereNull('approved_by_user_id')->whereNull('decision_event_id')->exists()
                && DB::table('pur_v2_approval_tasks')->where('id', (string) $oldTask->getKey())
                    ->where('status', 'SUPERSEDED')->exists()
                && DB::table('pur_v2_request_events')->where('id', (string) $event->getKey())
                    ->where('action_code', 'BANK_SELECTION_CUTOVER')->exists()
                && DB::table('pur_v2_tax_reviews')->where('request_id', $request)
                    ->where('status', 'PENDING_APPROVAL')->exists()
                && DB::table('pur_v2_surplus_return_proofs')->where('surplus_return_id', self::TARGET_SURPLUS)->count() === 0;
            if (!$verified) throw new DomainException('Verifikasi atomik konversi gagal; transaksi di-rollback.');

            return [
                ...$before, 'mode' => 'CONTROLLED_EXECUTE',
                'status' => 'CONVERTED_VERIFIED', 'database_writes' => 'SURPLUS_TASK_EVENT_STATE_ONLY',
                'gl_writes' => 0, 'gp_drafts_created' => 0,
                'old_bank_approval_task_id' => (string) $oldTask->getKey(),
                'old_task_status' => 'SUPERSEDED',
                'new_reviewer_selection_task_id' => (string) $newTask->getKey(),
                'cutover_event_id' => (string) $event->getKey(),
                'source_status_after' => $next, 'surplus_status_after' => 'BANK_SELECTED',
                'history_preserved' => true, 'tax_approval_preserved_pending' => true,
                'next_step' => 'Requester unggah bukti Rp5.000; Finance Reviewer cocokkan mutasi bank; Final Reviewer; satu Final Approver.',
            ];
        }, 3);
    }

    private function inspect(string $company, string $request, bool $lock): array
    {
        $base = [
            'contract' => self::CONTRACT, 'mode' => 'READ_ONLY',
            'database_writes' => 0, 'gl_writes' => 0, 'gp_drafts_created' => 0,
            'company_code' => $company, 'request_id' => $request,
            'confirm_phrase' => self::CONFIRM,
        ];
        if ($company !== self::TARGET_COMPANY || $request !== self::TARGET_REQUEST) {
            return [...$base, 'status' => 'SAFE_STOP_OUTSIDE_EXACT_SCOPE',
                'blockers' => ['HF04B_EXACT_BKJB_REQUEST_ONLY']];
        }
        $tables = [
            'pur_v2_requests', 'pur_v2_realizations', 'pur_v2_disbursements',
            'pur_v2_surplus_returns', 'pur_v2_approval_tasks', 'pur_v2_request_events',
            'pur_v2_surplus_return_proofs', 'pur_v2_tax_reviews', 'pur_v2_tax_documents',
            'pur_v2_i11_final_reviews', 'finance_treasury_accounts', 'finance_chart_of_accounts',
        ];
        $missing = array_values(array_filter($tables, static fn(string $t): bool => !Schema::hasTable($t)));
        if ($missing) return [...$base, 'status' => 'SAFE_STOP_SCHEMA', 'missing_tables' => $missing];

        $read = static function (string $table, string $column, string $id) use ($lock): ?object {
            $q = DB::table($table)->where($column, $id);
            return $lock ? $q->lockForUpdate()->first() : $q->first();
        };
        $doc = $read('pur_v2_requests', 'id', $request);
        $real = $read('pur_v2_realizations', 'request_id', $request);
        $transfer = $read('pur_v2_disbursements', 'request_id', $request);
        $surplus = $read('pur_v2_surplus_returns', 'id', self::TARGET_SURPLUS);
        $task = $surplus ? $read('pur_v2_approval_tasks', 'id', (string) $surplus->approval_task_id) : null;
        $tax = $read('pur_v2_tax_reviews', 'request_id', $request);
        $taxTask = $tax && $tax->current_approval_task_id
            ? $read('pur_v2_approval_tasks', 'id', (string) $tax->current_approval_task_id) : null;
        $proposeEvent = $surplus ? $read('pur_v2_request_events', 'id', (string) $surplus->propose_event_id) : null;
        $bank = $surplus ? DB::table('finance_treasury_accounts as a')
            ->join('finance_chart_of_accounts as c', 'c.id', '=', 'a.finance_coa_id')
            ->where('a.id', (string) $surplus->receiving_treasury_account_id)
            ->where('a.company_code', self::TARGET_COMPANY)->where('a.is_active', true)
            ->where('a.account_type', 'BANK')->where('c.is_active', true)
            ->where('c.is_postable', true)->where('c.is_header', false)
            ->first(['a.id', 'a.account_number']) : null;
        $proofCount = $surplus ? DB::table('pur_v2_surplus_return_proofs')
            ->where('surplus_return_id', self::TARGET_SURPLUS)->count() : -1;
        $eventMax = (int) DB::table('pur_v2_request_events')->where('request_id', $request)->max('sequence_no');
        $eventCount = DB::table('pur_v2_request_events')->where('request_id', $request)->count();
        $finalCount = DB::table('pur_v2_i11_final_reviews')->where('request_id', $request)->count();
        $taxDocs = [];
        $required = $tax ? json_decode((string) $tax->required_document_types, true) : [];
        foreach (is_array($required) ? $required : [] as $kind) {
            $proof = DB::table('pur_v2_tax_documents')->where('tax_review_id', (string) $tax->id)
                ->where('review_round', (int) $tax->review_round)->where('document_type', (string) $kind)
                ->orderByDesc('version_no')->first();
            $taxDocs[] = [(string) $kind, (string) ($proof->status ?? 'MISSING')];
        }
        $blockers = [];
        $check = static function (bool $okay, string $code) use (&$blockers): void {
            if (!$okay) $blockers[] = $code;
        };
        $check((bool) $doc && (string) $doc->company_code === self::TARGET_COMPANY
            && (string) $doc->mode === 'PENGAJUAN' && (string) $doc->status === 'SURPLUS_RETURN_PENDING', 'SOURCE_NOT_PENDING');
        $check((bool) $doc && (int) $doc->lock_version === $eventMax && $eventCount > 0, 'EVENT_SEQUENCE_DRIFT');
        $check((bool) $real && (string) $real->classification === 'LEBIH'
            && (string) $real->difference_amount === self::TARGET_AMOUNT
            && (string) $real->released_amount === '500000.00'
            && (string) $real->actual_total === '495000.00', 'AMOUNT_OR_CLASSIFICATION_DRIFT');
        $check((bool) $transfer && (string) $transfer->status === 'RELEASED'
            && (string) $transfer->company_code === self::TARGET_COMPANY, 'TRANSFER_NOT_RELEASED');
        $check((bool) $surplus && (string) $surplus->request_id === $request
            && (int) $surplus->round_no === 1 && (string) $surplus->surplus_amount === self::TARGET_AMOUNT
            && (string) $surplus->status === 'PENDING_APPROVAL'
            && !$surplus->approved_by_user_id && !$surplus->decision_event_id
            && !$surplus->verify_event_id && !$surplus->latest_proof_id, 'SURPLUS_ROUND_CHANGED');
        $check((bool) $task && (string) $task->request_id === $request
            && (string) $task->step_code === 'SURPLUS_RETURN_APPROVAL'
            && (string) $task->status === 'PENDING' && (int) $task->round_no === 1
            && (string) $task->assigned_role === 'FINANCE'
            && (string) $task->assigned_access_level === 'APPROVER'
            && !$task->decided_by_user_id, 'LEGACY_TASK_CHANGED');
        $check((bool) $proposeEvent && (string) $proposeEvent->request_id === $request
            && (string) $proposeEvent->action_code === 'CLASSIFY_SURPLUS'
            && $surplus && (string) $proposeEvent->actor_user_id === (string) $surplus->proposed_by_user_id,
            'ORIGINAL_REVIEWER_EVENT_MISSING');
        $check((bool) $bank && preg_match('/^[0-9]{6,24}$/D', preg_replace('/\s+/', '', (string) $bank->account_number)) === 1,
            'RECEIVING_BANK_NOT_READY');
        $snapshot = $surplus ? json_decode((string) $surplus->receiving_account_snapshot, true) : null;
        $check(is_array($snapshot) && ($snapshot['id'] ?? null) === (string) ($bank->id ?? ''), 'BANK_SNAPSHOT_MISMATCH');
        $check($proofCount === 0, 'RETURN_PROOF_ALREADY_EXISTS');
        $check($finalCount === 0, 'FINAL_REVIEW_ALREADY_EXISTS');
        $check((bool) $tax && (string) $tax->status === 'PENDING_APPROVAL'
            && (string) $tax->company_code === self::TARGET_COMPANY
            && $real && (string) $tax->realization_id === (string) $real->id,
            'TAX_REVIEW_CHANGED');
        $check((bool) $taxTask && (string) $taxTask->status === 'PENDING'
            && (string) $taxTask->step_code === 'TAX_REVIEW_APPROVAL'
            && (int) $taxTask->round_no === (int) ($tax->review_round ?? -1)
            && (string) $taxTask->assigned_access_level === 'APPROVER', 'TAX_APPROVAL_TASK_CHANGED');
        foreach ($taxDocs as [$kind, $status]) $check($status === 'ACCEPTED', 'TAX_DOCUMENT_NOT_ACCEPTED:' . $kind);
        $check(config('purchasing_v2_i12.surplus_enabled') === true, 'SURPLUS_FEATURE_DISABLED');
        $fingerprint = [
            'request_id' => $request, 'company_code' => $company,
            'source_status' => (string) ($doc->status ?? ''), 'lock_version' => (int) ($doc->lock_version ?? -1),
            'event_count' => $eventCount, 'event_max' => $eventMax,
            'realization_id' => (string) ($real->id ?? ''), 'actual' => (string) ($real->actual_total ?? ''),
            'difference' => (string) ($real->difference_amount ?? ''),
            'surplus_id' => (string) ($surplus->id ?? ''), 'surplus_updated_at' => (string) ($surplus->updated_at ?? ''),
            'surplus_status' => (string) ($surplus->status ?? ''),
            'approval_task_id' => (string) ($task->id ?? ''), 'approval_task_status' => (string) ($task->status ?? ''),
            'original_reviewer_id' => (string) ($surplus->proposed_by_user_id ?? ''),
            'bank_id' => (string) ($bank->id ?? ''), 'tax_id' => (string) ($tax->id ?? ''),
            'tax_status' => (string) ($tax->status ?? ''), 'tax_task_id' => (string) ($taxTask->id ?? ''),
            'tax_docs' => $taxDocs, 'proof_count' => $proofCount, 'final_count' => $finalCount,
        ];
        $plan = hash('sha256', json_encode([self::CONTRACT, $fingerprint], JSON_THROW_ON_ERROR));
        return [
            ...$base, 'request_number' => (string) ($doc->request_number ?? ''),
            'source_status' => (string) ($doc->status ?? ''),
            'surplus_id' => (string) ($surplus->id ?? ''), 'surplus_amount' => (string) ($surplus->surplus_amount ?? ''),
            'surplus_status' => (string) ($surplus->status ?? ''),
            'legacy_task_status' => (string) ($task->status ?? ''),
            'tax_status' => (string) ($tax->status ?? ''), 'tax_docs' => $taxDocs,
            'proof_count' => $proofCount, 'original_reviewer_nisj' => $this->reviewerNisj((string) ($surplus->proposed_by_user_id ?? '')),
            'plan_id' => $plan, 'blockers' => $blockers,
            'status' => $blockers ? 'SAFE_STOP_REVIEW_REQUIRED' : 'READY_TO_CONVERT',
            'next_step' => 'Eksekusi dengan --plan-id hasil preview dan --actor-nisj Finance Reviewer awal; jangan lakukan update SQL manual.',
        ];
    }

    private function reviewerNisj(string $id): ?string
    {
        return $id !== '' ? User::query()->whereKey($id)->value('nisj') : null;
    }

    private function actor(User $actor): array
    {
        return ['user_id' => (string) $actor->getKey(), 'name' => (string) ($actor->name ?? ''),
            'nisj' => (string) ($actor->nisj ?? '')];
    }
}
