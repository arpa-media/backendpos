<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\ErpPdFlowV2I09ReviewContract as I09Contract;
use App\Models\PurchasingV2\{FundRequestV2, FundRequestV2Event};
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;

/**
 * Explicit late attestation after I13 was lawfully approved without an I09 snapshot.
 * Append-only: one I09 ALIGNED snapshot and one request event, never tax/approval/GL changes.
 */
final class ErpPdFlowV2I11Hf05RecoveryService
{
    public const CONTRACT = 'ERP-PD-FLOW-V2-I11-HF05';
    private const EVENT = 'I09_POST_TAX_RECOVERY';
    private const ACK = 'I09_LATE_ATTESTATION_CONFIRMED';

    public function __construct(
        private readonly FundRequestV2MatrixAccessService $matrix,
        private readonly ErpPdFlowV2I09ReviewService $i09,
        private readonly ErpPdFlowV2I11Hf03GateAuditService $gates,
    ) {}

    public function preview(User $actor, string $id): array
    {
        $this->schema();
        $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->authorize($actor, $doc);
        $result = $this->validateEvidence($doc, $actor);
        $lines = $this->i09->show($actor, $id);
        $tax = $result['tax'];
        $documents = json_decode((string) $tax->required_document_types, true);
        return [
            'contract' => self::CONTRACT,
            'mode' => 'READ_ONLY_PREVIEW',
            'request_id' => $id,
            'request_number' => (string) $doc->request_number,
            'company_code' => (string) $doc->company_code,
            'classification' => (string) $result['realization']->classification,
            'status' => (string) $doc->status,
            'lock_version' => (int) $doc->lock_version,
            'ready_for_late_attestation' => true,
            'requester_actual_total' => (string) $result['realization']->actual_total,
            'tax' => [
                'status' => (string) $tax->status,
                'dpp' => (string) $tax->dpp,
                'ppn_rate_bps' => (int) $tax->ppn_rate_bps,
                'pph_rate_bps' => (int) $tax->pph_rate_bps,
                'ppn_amount' => (string) $tax->ppn_amount,
                'pph_amount' => (string) $tax->pph_amount,
                'net_after_withholding' => (string) $tax->net_after_withholding,
                'required_documents' => is_array($documents) ? array_values($documents) : [],
            ],
            'lines' => $lines['lines'],
            'required_confirmations' => ['ACTUAL_LINES', 'TAX_APPROVED', 'DOCUMENTS_VERIFIED'],
            'database_writes' => 0,
            'gp_drafts_created' => 0,
            'gl_writes' => 0,
            'note' => 'Late attestation is a NEW dated event; it never changes the original I13 approval.',
        ];
    }

    public function attest(User $actor, string $id, array $input): array
    {
        $this->schema();
        $version = $input['expected_version'] ?? null;
        $key = trim((string) ($input['idempotency_key'] ?? ''));
        $note = trim((string) ($input['reviewer_note'] ?? ''));
        $ack = (string) ($input['acknowledgment'] ?? '');
        $confirmations = $input['confirmed_checks'] ?? null;
        $lines = $input['lines'] ?? null;
        $discount = (string) ($input['discount_amount'] ?? '0.00');
        $deduction = (string) ($input['deduction_amount'] ?? '0.00');

        if (!is_int($version) || $version < 0 || strlen($key) < 16 || strlen($key) > 100
            || preg_match('/^[A-Za-z0-9_.:-]+$/D', $key) !== 1
            || $ack !== self::ACK || mb_strlen($note) < 20 || mb_strlen($note) > 2000
            || !is_array($confirmations) || !array_is_list($confirmations)
            || !is_array($lines) || !array_is_list($lines)) {
            throw new DomainException('Konfirmasi pemulihan I09, versi, bukti per item, atau catatan minimal 20 karakter belum lengkap.');
        }
        $expected = ['ACTUAL_LINES', 'DOCUMENTS_VERIFIED', 'TAX_APPROVED'];
        sort($confirmations);
        if ($confirmations !== $expected) {
            throw new DomainException('Ketiga konfirmasi pemeriksaan wajib ditandai secara eksplisit.');
        }
        $fingerprint = hash('sha256', json_encode([$id, (string) $actor->getKey(), $version, $key,
            $note, $ack, $confirmations, $lines, $discount, $deduction],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return DB::transaction(function () use ($actor, $id, $version, $key, $note, $lines, $discount, $deduction, $fingerprint): array {
            $doc = FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->authorize($actor, $doc);

            // Authorized idempotent retry is checked before the new post-recovery gate state.
            $previous = FundRequestV2Event::query()->where('request_id', $id)
                ->where('idempotency_key', $key)->first();
            if ($previous) {
                if ((string) $previous->action_code !== self::EVENT
                    || (string) $previous->actor_user_id !== (string) $actor->getKey()
                    || !hash_equals((string) $previous->operation_fingerprint, $fingerprint)) {
                    throw new DomainException('Idempotency key sudah digunakan untuk aksi berbeda.');
                }
                $saved = DB::table('pur_v2_i09_reviewer_snapshots')->where('review_event_id', $previous->getKey())->first();
                if (!$saved || (string) $saved->status !== 'ALIGNED') {
                    throw new DomainException('Riwayat pemulihan I09 tidak konsisten.');
                }
                return ['contract' => self::CONTRACT, 'status' => 'RECOVERY_REPLAYED',
                    'replayed' => true, 'request_id' => $id, 'snapshot_id' => (string) $saved->id,
                    'lock_version' => (int) $doc->lock_version, 'database_writes' => 0,
                    'gp_drafts_created' => 0, 'gl_writes' => 0];
            }
            if ((int) $doc->lock_version !== $version) {
                throw new DomainException('Versi pengajuan berubah; muat ulang sebelum mengonfirmasi pemulihan.');
            }
            $context = $this->validateEvidence($doc, $actor);
            $tax = $context['tax'];
            $real = $context['realization'];
            $items = $doc->items()->orderBy('line_no')->get();
            $originalLines = DB::table('pur_v2_realization_lines')->where('realization_id', $real->id)->get();
            if ($items->isEmpty() || $originalLines->count() !== $items->count()) {
                throw new DomainException('Baris realisasi tidak lengkap atau tidak identik dengan pengajuan.');
            }
            $required = json_decode((string) $tax->required_document_types, true);
            if (!is_array($required)) throw new DomainException('Dokumen pajak I13 tidak valid.');
            $normalized = I09Contract::normalize([
                'lines' => $lines,
                'dpp' => (string) $tax->dpp,
                'ppn_rate_bps' => (int) $tax->ppn_rate_bps,
                'pph_rate_bps' => (int) $tax->pph_rate_bps,
                'required_documents' => $required,
                'discount_amount' => $discount,
                'deduction_amount' => $deduction,
                'reviewer_note' => $note,
            ], $items, (string) $real->actual_total, $originalLines);
            if ($normalized['status'] !== 'ALIGNED'
                || (string) $normalized['reviewed_actual_total'] !== (string) $real->actual_total
                || (string) $normalized['ppn_amount'] !== (string) $tax->ppn_amount
                || (string) $normalized['pph_amount'] !== (string) $tax->pph_amount
                || (string) $normalized['net_after_withholding'] !== (string) $tax->net_after_withholding) {
                throw new DomainException('Nilai I09 tidak identik dengan realisasi dan kajian pajak yang sudah disetujui.');
            }

            $sequence = (int) $doc->lock_version + 1;
            $event = new FundRequestV2Event();
            $event->forceFill([
                'request_id' => $id,
                'sequence_no' => $sequence,
                'action_code' => self::EVENT,
                'from_status' => (string) $doc->status,
                'to_status' => (string) $doc->status,
                'actor_user_id' => (string) $actor->getKey(),
                'actor_snapshot' => ['user_id' => (string) $actor->getKey(),
                    'name' => (string) ($actor->name ?? ''), 'nisj' => (string) ($actor->nisj ?? '')],
                'reason' => $note,
                'idempotency_key' => $key,
                'operation_fingerprint' => $fingerprint,
                'metadata' => [
                    'recovery_type' => 'LATE_I09_AFTER_APPROVED_I13',
                    'not_a_backdated_event' => true,
                    'tax_review_id' => (string) $tax->id,
                    'tax_approval_task_id' => (string) $tax->current_approval_task_id,
                    'tax_approved_at' => (string) ($tax->decided_at ?? ''),
                    'realization_id' => (string) $real->id,
                    'requester_actual_total' => (string) $real->actual_total,
                    'required_documents' => $required,
                    'source_i11_hf03_blocker' => 'I09_ALIGNED',
                ],
                'occurred_at' => now(),
            ])->save();
            $snapshotId = (string) Str::ulid();
            DB::table('pur_v2_i09_reviewer_snapshots')->insert([
                'id' => $snapshotId,
                'request_id' => $id,
                'realization_id' => (string) $real->id,
                'company_code' => (string) $doc->company_code,
                'revision' => 1,
                'status' => 'ALIGNED',
                'requester_actual_total' => $normalized['requester_actual_total'],
                'reviewed_actual_total' => $normalized['reviewed_actual_total'],
                'discount_amount' => $normalized['discount_amount'],
                'deduction_amount' => $normalized['deduction_amount'],
                'dpp' => $normalized['dpp'],
                'ppn_rate_bps' => $normalized['ppn_rate_bps'],
                'pph_rate_bps' => $normalized['pph_rate_bps'],
                'ppn_amount' => $normalized['ppn_amount'],
                'pph_amount' => $normalized['pph_amount'],
                'net_after_withholding' => $normalized['net_after_withholding'],
                'lines_snapshot' => json_encode($normalized['lines'], JSON_THROW_ON_ERROR),
                'required_document_types' => json_encode($normalized['required_documents'], JSON_THROW_ON_ERROR),
                'reviewer_note' => $note,
                'reviewer_user_id' => (string) $actor->getKey(),
                'review_event_id' => (string) $event->getKey(),
                'idempotency_key' => $key,
                'operation_fingerprint' => $fingerprint,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $doc->forceFill(['lock_version' => $sequence])->save();

            // Re-check every I11-HF03 requirement, including I09/I13 parity,
            // inside the same transaction. Any failure rolls back both inserts.
            $after = $this->gates->cli((string) $doc->company_code, $id);
            if ($after['blocking_codes'] !== [] || $after['ready_for_final_reviewer'] !== true) {
                throw new DomainException('Final gate setelah attestation belum lengkap; transaksi dibatalkan tanpa snapshot baru.');
            }
            return ['contract' => self::CONTRACT, 'status' => 'LATE_I09_ATTESTED',
                'replayed' => false, 'request_id' => $id, 'snapshot_id' => $snapshotId,
                'lock_version' => $sequence, 'next_step' => 'I11 Final Reviewer dapat memproses sesuai Access Matrix.',
                'database_writes' => 3, 'gp_drafts_created' => 0, 'gl_writes' => 0];
        }, 3);
    }

    private function authorize(User $actor, FundRequestV2 $doc): void
    {
        if (!(bool) $actor->is_active || (string) $doc->requester_user_id === (string) $actor->getKey()) {
            throw new AuthorizationException('Hanya Finance Reviewer aktif yang berbeda dari requester dapat memulihkan I09.');
        }
        $this->matrix->assertCanView($doc, $actor);
        $this->matrix->authorize($doc, 'REQUEST_TAX_DOCUMENTS', (string) $actor->getKey());
    }

    /** No mutation; must be the ONE missing prerequisite of the existing I11 contract. */
    private function validateEvidence(FundRequestV2 $doc, User $actor): array
    {
        $id = (string) $doc->getKey();
        if ((string) $doc->mode !== 'PENGAJUAN'
            || !in_array((string) $doc->category_code, ['PURCHASE', 'TRANSPORT_ACCOMMODATION', 'RESEARCH_TRAINING'], true)
            || !in_array((string) $doc->status, ['REALIZATION_SUBMITTED', 'FINAL_REVIEW'], true)) {
            throw new DomainException('Pemulihan hanya untuk pengajuan non-GA pada tahap realisasi/final review.');
        }
        if (DB::table('pur_v2_i09_reviewer_snapshots')->where('request_id', $id)->exists()) {
            throw new DomainException('Snapshot I09 sudah ada. Jangan buat pemulihan baru; gunakan alur koreksi yang sah.');
        }
        $gates = $this->gates->cli((string) $doc->company_code, $id);
        if (($gates['blocking_codes'] ?? []) !== ['I09_ALIGNED']) {
            throw new DomainException('Pemulihan tertahan: selain I09 masih ada gate lain atau schema belum lengkap.');
        }
        $real = DB::table('pur_v2_realizations')->where('request_id', $id)->first();
        $tax = DB::table('pur_v2_tax_reviews')->where('request_id', $id)->first();
        if (!$real || !$tax || (string) $real->company_code !== (string) $doc->company_code
            || (string) $tax->company_code !== (string) $doc->company_code
            || (string) $tax->realization_id !== (string) $real->id
            || (string) $tax->status !== 'APPROVED'
            || (string) $tax->reviewer_user_id !== (string) $actor->getKey()
            || (string) $tax->approver_user_id === (string) $actor->getKey()) {
            throw new DomainException('Realisasi, PT, atau identitas reviewer/approver I13 tidak cocok.');
        }
        $task = DB::table('pur_v2_approval_tasks')->where('id', $tax->current_approval_task_id)->first();
        if (!$task || (string) $task->request_id !== $id
            || (string) $task->step_code !== 'TAX_REVIEW_APPROVAL'
            || (string) $task->status !== 'APPROVED'
            || (int) $task->round_no !== (int) $tax->review_round
            || (string) $task->decided_by_user_id !== (string) $tax->approver_user_id) {
            throw new DomainException('Task I13 yang disetujui tidak konsisten dengan review pajak.');
        }
        return ['realization' => $real, 'tax' => $tax];
    }

    private function schema(): void
    {
        foreach (['pur_v2_i09_reviewer_snapshots', 'pur_v2_realization_lines', 'pur_v2_tax_reviews',
            'pur_v2_approval_tasks', 'pur_v2_request_events'] as $table) {
            if (!Schema::hasTable($table)) throw new DomainException('Schema I09/I13/I11 belum lengkap.');
        }
    }
}
