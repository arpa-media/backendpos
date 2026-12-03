<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2FinalContract as Rules;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\{DB, Schema};

/** Zero-write I11 final preflight for SESUAI / KURANG / LEBIH. */
final class ErpPdFlowV2I11Hf03GateAuditService
{
    public const CONTRACT = 'ERP-PD-FLOW-V2-I11-HF03';

    public function __construct(private readonly ErpPdFlowV2I11FinalService $final) {}

    public function http(User $actor, string $id, string $role): array
    {
        if (!in_array($role, ['reviewer', 'approver'], true)) {
            throw new AuthorizationException('Role Final Review tidak valid.');
        }
        // Reuse existing I11 Matrix/Spatie/PT and separation-of-duties authorizer.
        // The query role is never sufficient by itself.
        $this->final->show($actor, $id, $role);
        $request = FundRequestV2::query()->whereKey($id)->firstOrFail();
        return $this->inspect($request);
    }

    /** Local Artisan-only, bounded to one exact PT and one request. */
    public function cli(string $company, string $requestKey): array
    {
        $company = strtoupper(trim($company));
        $requestKey = trim($requestKey);
        if (!in_array($company, ['BKJB', 'MDMF', 'APB'], true)
            || strlen($requestKey) < 8 || strlen($requestKey) > 64
            || !preg_match('/^[A-Za-z0-9-]+$/D', $requestKey)) {
            throw new DomainException('Wajib --company BKJB/MDMF/APB dan --request ULID/nomor exact.');
        }
        $query = FundRequestV2::query()->where('company_code', $company);
        $doc = $query->where(static function ($q) use ($requestKey): void {
            $q->where('id', $requestKey)->orWhere('request_number', $requestKey);
        })->firstOrFail();
        return $this->inspect($doc);
    }

    private function inspect(FundRequestV2 $request): array
    {
        $id = (string) $request->getKey();
        $company = (string) $request->company_code;
        $status = (string) $request->status;
        $tables = ['pur_v2_purchase_orders', 'pur_v2_disbursements', 'pur_v2_realizations',
            'pur_v2_tax_reviews', 'pur_v2_ap_liabilities', 'pur_v2_i09_reviewer_snapshots',
            'pur_v2_realization_documents', 'pur_v2_realization_lines', 'pur_v2_tax_documents',
            'pur_v2_approval_tasks', 'pur_v2_shortfalls', 'pur_v2_surplus_returns',
            'pur_v2_i10_beneficiaries', 'pur_v2_i11_final_reviews',
            'pur_v2_final_reviews', 'pur_v2_i11_acceptance_drafts', 'pur_v2_ga_reviews'];
        $missing = array_values(array_filter($tables, static fn(string $t): bool => !Schema::hasTable($t)));
        if ($missing !== []) {
            return ['contract' => self::CONTRACT, 'mode' => 'READ_ONLY', 'status' => 'SCHEMA_BLOCKED',
                'company_code' => $company, 'request_id' => $id, 'request_number' => (string) $request->request_number,
                'request_status' => $status, 'missing_tables' => $missing, 'checks' => [], 'blocking_codes' => ['SCHEMA_INCOMPLETE'],
                'database_writes' => 0, 'gp_drafts_created' => 0, 'gl_writes' => 0, 'runtime_http_verified' => false];
        }

        $record = static fn(string $table): ?object => DB::table($table)->where('request_id', $id)->first();
        $po = $record('pur_v2_purchase_orders');
        $transfer = $record('pur_v2_disbursements');
        $real = $record('pur_v2_realizations');
        $tax = $record('pur_v2_tax_reviews');
        $ap = $record('pur_v2_ap_liabilities');
        $i09 = DB::table('pur_v2_i09_reviewer_snapshots')->where('request_id', $id)
            ->orderByDesc('revision')->first();
        $classification = $real ? (string) $real->classification : null;
        $taxConsolidatedReady = $classification === 'LEBIH' && $tax
            && (string) $tax->status === 'PENDING_APPROVAL'
            && DB::table('pur_v2_surplus_returns as s')
                ->join('pur_v2_approval_tasks as t', 't.id', '=', 's.approval_task_id')
                ->where('s.request_id', $id)->where('s.company_code', $company)
                ->where('s.status', 'VERIFIED')->whereNotNull('s.verify_event_id')
                ->where('t.step_code', 'SURPLUS_BANK_SELECTION')
                ->whereColumn('t.round_no', 's.round_no')
                ->where('t.status', 'COMPLETED')
                ->where('t.assigned_role', 'FINANCE')
                ->where('t.assigned_access_level', 'REVIEWER')
                ->where('t.decision', 'SELECT_BANK')->exists();
        $checks = [];
        $add = static function (string $code, bool $ok, string $detail, string $next = '') use (&$checks): void {
            $checks[] = ['code' => $code, 'status' => $ok ? 'PASS' : 'BLOCKED',
                'detail' => $detail, 'next_step' => $ok ? null : $next];
        };
        $scope = static fn(?object $row): bool => $row !== null
            && (string) ($row->company_code ?? '') === $company
            && (string) ($row->request_id ?? '') === $id;

        $add('PENGAJUAN_MODE', (string) $request->mode === 'PENGAJUAN', 'I11 tidak menangani reimburse.', 'Tetap pada flow reimburse yang sah.');
        $add('ASSET_SERVICE_I13_SUPPORTED', !in_array((string) $request->category_code, ['ASSET', 'SERVICE'], true)
            || ($scope($tax) && (string) $tax->status === 'APPROVED'),
            'Review Pajak I13 existing belum memproses ASET/JASA kecuali dokumen sudah disetujui melalui alur sah.',
            'Memerlukan compatibility GA + I13 tersendiri; jangan bypass dual approval.');
        $add('PO_PRESENT', $scope($po), 'PO pada PT/request ini.', 'Periksa Finance Approval dan histori penerbitan PO.');
        $add('PO_ISSUED_OR_RELEASED', $scope($po) && in_array((string) $po->status, ['ISSUED', 'RELEASED'], true),
            'Status PO ISSUED/RELEASED.', 'Rekonsiliasi status PO dari alur aslinya.');
        $add('INITIAL_TRANSFER_PRESENT', $scope($transfer), 'Transfer dana awal pada PT/request ini.', 'Periksa dokumen pencairan Finance.');
        $add('INITIAL_TRANSFER_RELEASED_PROOF', $scope($transfer) && (string) $transfer->status === 'RELEASED'
            && !empty($transfer->proof_sha256), 'Status transfer RELEASED dengan metadata bukti.',
            'Tuntaskan rilis dan validasi bukti transfer melalui Finance.');
        $add('REALIZATION_PRESENT', $scope($real), 'Realisasi requester tersimpan.', 'Requester/GA mengirim realisasi dari chamber.');
        $add('REALIZATION_CLASSIFICATION', $scope($real) && in_array($classification, ['SESUAI', 'LEBIH', 'KURANG'], true),
            'Klasifikasi SESUAI, LEBIH, KURANG.', 'Periksa nominal realisasi dan klasifikasi selisih.');
        $add('TAX_REVIEW_PRESENT', $scope($tax), 'Kajian pajak I13 tersedia.', 'Finance Reviewer: jalankan Review Aktual & Pajak I09/I13.');
        $add('TAX_APPROVED', $scope($tax) && ((string) $tax->status === 'APPROVED' || $taxConsolidatedReady),
            'Pajak telah disetujui atau siap disatukan dengan Final Approval setelah refund VERIFIED.',
            'Lengkapi dokumen pajak dan verifikasi refund, lalu lakukan satu Final Approval.');
        $add('AP_PRESENT', $scope($ap), 'AP provisional dibuat saat PO di-approve.',
            'Audit penerbitan PO/AP historis; jangan insert AP atau jurnal secara manual.');
        $add('AP_PROVISIONAL_LINKED', $scope($ap) && $scope($po)
            && (string) $ap->purchase_order_id === (string) $po->id
            && (string) $ap->status === 'PROVISIONAL_UNPAID',
            'AP provisional belum dibayar dan terkait PO yang sama.', 'Rekonsiliasi PO–AP sebelum Final Review.');
        $add('TAX_LINKED_REALIZATION', $scope($tax) && $scope($real)
            && (string) $tax->realization_id === (string) $real->id,
            'Kajian pajak terkait realisasi yang sama.', 'Audit transaksi I13, hindari backfill tanpa otorisasi.');
        $add('I09_ALIGNED', $scope($i09) && (string) $i09->status === 'ALIGNED' && $scope($real)
            && $this->moneyEqual((string) $i09->reviewed_actual_total, (string) $real->actual_total),
            'Reviewer aktual I09 ALIGNED.', 'Selesaikan koreksi nominal I09/I10.');
        $add('NO_LEGACY_FINAL_REVIEW', !DB::table('pur_v2_final_reviews')->where('request_id', $id)->exists(),
            'Tidak ada Final Review legacy yang belum direkonsiliasi.',
            'Audit I14 legacy; jangan timpa historis keputusan.');
        $add('NO_EXISTING_ACCEPTANCE_DRAFT', !DB::table('pur_v2_i11_acceptance_drafts')->where('request_id', $id)->exists()
            || in_array($status, ['FINAL_APPROVAL', 'GR_COMPLETED', 'SETTLED'], true),
            'Tidak ada draft GR/SA ganda pada tahap reviewer.', 'Selesaikan draft existing; jangan buat GR/SA baru.');
        $lastReview = DB::table('pur_v2_i11_final_reviews')->where('request_id', $id)
            ->orderByDesc('round_no')->first();
        $add('I11_PREVIOUS_REVIEW_CLOSED', $status !== 'FINAL_REVIEW' || !$lastReview
            || (string) $lastReview->status === 'REJECTED',
            'Review final sebelumnya tidak masih terbuka.', 'Rekonsiliasi task final sebelumnya; tidak boleh approval duplikat.');

        $documents = $real ? DB::table('pur_v2_realization_documents')->where('realization_id', $real->id)
            ->whereIn('document_type', ['INVOICE', 'SUPPORT'])->pluck('document_type')->all() : [];
        $add('TWO_REALIZATION_DOCUMENTS', in_array('INVOICE', $documents, true) && in_array('SUPPORT', $documents, true),
            'Bukti asli INVOICE dan SUPPORT terdaftar.', 'Requester lengkapi dua lampiran; jangan membuat bukti fiktif.');

        $task = $tax && $tax->current_approval_task_id
            ? DB::table('pur_v2_approval_tasks')->where('id', (string) $tax->current_approval_task_id)->first() : null;
        $add('TAX_APPROVAL_TASK', $scope($tax) && $task
            && (string) $task->request_id === $id && (string) $task->step_code === 'TAX_REVIEW_APPROVAL'
            && (int) $task->round_no === (int) $tax->review_round
            && ((string) $task->status === 'APPROVED' && !empty($task->decided_by_user_id)
                || $taxConsolidatedReady && (string) $task->status === 'PENDING'
                    && (string) $task->assigned_role === 'FINANCE'
                    && (string) $task->assigned_access_level === 'APPROVER'),
            'Tax task APPROVED atau PENDING yang akan ditutup secara atomik di Final Approval.',
            'Periksa task pajak I13 dan pemenuhan bukti sebelum persetujuan final.');
        $required = $tax ? json_decode((string) $tax->required_document_types, true) : [];
        $required = is_array($required) ? $required : [];
        foreach ($required as $kind) {
            if (!is_string($kind) || strlen($kind) > 24) continue;
            $latest = DB::table('pur_v2_tax_documents')->where('tax_review_id', $tax->id)
                ->where('review_round', $tax->review_round)->where('document_type', $kind)
                ->orderByDesc('version_no')->first();
            $add('TAX_DOCUMENT_'.strtoupper($kind), $latest && (string) $latest->status === 'ACCEPTED',
                'Dokumen tambahan pajak '.$kind.' diterima.', 'Requester upload, Finance Reviewer periksa di I13.');
        }

        if ($scope($tax) && $scope($real) && $scope($transfer)) {
            $add('TRANSFER_REALIZATION_TAX_TOTAL', $this->moneyEqual((string) $transfer->amount, (string) $real->released_amount)
                && $this->moneyEqual((string) $tax->invoice_total, (string) $real->actual_total),
                'Nilai transfer awal, realisasi, dan invoice konsisten.', 'Koreksi angka melalui I09/I13, jangan lewat SQL.');
        }
        if ($scope($tax) && $scope($i09)) {
            $want = $required;
            $actual = json_decode((string) $i09->required_document_types, true) ?: [];
            sort($want); sort($actual);
            $add('I09_I13_TAX_PARITY', $want === $actual
                && $this->moneyEqual((string) $i09->dpp, (string) $tax->dpp)
                && (int) $i09->ppn_rate_bps === (int) $tax->ppn_rate_bps
                && (int) $i09->pph_rate_bps === (int) $tax->pph_rate_bps,
                'I09/I13 pajak dan dokumen wajib identik.', 'Lakukan review koreksi dan approval pajak yang sah.');
        }

        $variance = null;
        $extra = null;
        $refund = null;
        if ($classification === 'KURANG') {
            $variance = DB::table('pur_v2_shortfalls')->where('request_id', $id)->orderByDesc('round_no')->first();
            $bank = $record('pur_v2_i10_beneficiaries');
            $add('SHORTFALL_CONFIRMED', $variance && (string) $variance->status === 'CONFIRMED'
                && !empty($variance->proof_sha256) && !empty($variance->confirmed_at),
                'Tambahan dana sudah ditransfer dan dikonfirmasi requester.',
                'Finance proses shortfall → Approver → release → requester konfirmasi.');
            $add('SHORTFALL_BANK_VERIFIED', $scope($bank) && (string) $bank->status === 'VERIFIED'
                && !empty($bank->verified_by_user_id), 'Bank tujuan tambahan dana telah diverifikasi Finance.',
                'Finance Reviewer verifikasi rekening tujuan I10.');
            if ($variance && (string) $variance->status === 'CONFIRMED') $extra = (string) $variance->confirmed_amount;
        } elseif ($classification === 'LEBIH') {
            $variance = DB::table('pur_v2_surplus_returns')->where('request_id', $id)->orderByDesc('round_no')->first();
            $add('SURPLUS_RETURN_VERIFIED', $variance && (string) $variance->status === 'VERIFIED'
                && !empty($variance->verified_at) && !empty($variance->verify_event_id),
                'Kelebihan dana sudah dikembalikan dan diverifikasi Finance.',
                'Finance proses surplus → Approver → requester upload bukti → Finance verifikasi.');
            if ($variance && (string) $variance->status === 'VERIFIED') $refund = (string) $variance->verified_amount;
        }
        if ($scope($real)) {
            try {
                Rules::reconcile((string) $real->released_amount, (string) $real->actual_total,
                    (string) $real->difference_amount, (string) $real->classification, $extra, $refund);
                $add('VARIANCE_AMOUNT_RECONCILED', true, 'Selisih nominal selesai tepat menurut integer cents.');
            } catch (DomainException $error) {
                $add('VARIANCE_AMOUNT_RECONCILED', false, 'Nilai tambahan/refund harus sama dengan selisih.',
                    'Tuntaskan transaksi KURANG/LEBIH melalui alur resmi sebelum final.');
            }
            $lines = DB::table('pur_v2_realization_lines')->where('realization_id', $real->id)->pluck('actual_amount')->all();
            try {
                Rules::assertLineTotal($lines, (string) $real->actual_total);
                $add('REALIZATION_LINE_TOTAL', true, 'Total baris sama dengan nominal aktual.');
            } catch (DomainException $error) {
                $add('REALIZATION_LINE_TOTAL', false, 'Total baris realisasi tidak sesuai.',
                    'Tuntaskan koreksi nominal I09/I10.');
            }
        }
        if ($scope($tax) && $scope($real)) {
            try {
                Rules::assertTaxSnapshot((string) $tax->dpp, (int) $tax->ppn_rate_bps,
                    (int) $tax->pph_rate_bps, (string) $real->actual_total,
                    (string) $tax->ppn_amount, (string) $tax->pph_amount);
                $add('TAX_SNAPSHOT_INTEGRITY', true, 'Perhitungan pajak tidak berubah.');
            } catch (DomainException $error) {
                $add('TAX_SNAPSHOT_INTEGRITY', false, 'Angka kajian pajak tidak konsisten.', 'Tinjau ulang PPN/PPh I13.');
            }
        }
        if (in_array((string) $request->category_code, ['ASSET', 'SERVICE'], true)) {
            $ga = $record('pur_v2_ga_reviews');
            $add('GA_EXECUTOR_FINAL', $scope($ga) && $scope($real)
                && in_array((string) $ga->status, ['SUBMITTED', 'CONFIRMED'], true)
                && (string) $real->submitted_by_user_id === (string) $ga->ga_executor_user_id,
                'Realisasi ASET/JASA dilakukan executor General Affair yang sah.',
                'Selesaikan approval dan eksekusi GA resmi sebelum GR/SA draft.');
        }

        $phase = $this->phase($classification, $status, $variance ? (string) $variance->status : null);
        $blocked = array_values(array_map(static fn(array $c): string => $c['code'],
            array_filter($checks, static fn(array $c): bool => $c['status'] === 'BLOCKED')));
        $eligibleStage = in_array($status, ['REALIZATION_SUBMITTED', 'FINAL_REVIEW'], true)
            && ($classification === 'SESUAI' || $status === 'FINAL_REVIEW');
        $ready = $eligibleStage && $blocked === [];
        $overall = $ready ? 'FINAL_REVIEW_READY'
            : (in_array($status, ['GR_COMPLETED', 'SETTLED'], true) ? 'FINAL_COMPLETED'
                : ($status === 'FINAL_APPROVAL' ? 'AWAITING_FINAL_APPROVER' : 'REVIEW_REQUIRED'));
        return ['contract' => self::CONTRACT, 'mode' => 'READ_ONLY',
            'status' => $overall,
            'company_code' => $company, 'request_id' => $id,
            'request_number' => (string) $request->request_number,
            'request_status' => $status, 'category_code' => (string) $request->category_code,
            'classification' => $classification,
            'released_amount' => $real ? (string) $real->released_amount : null,
            'actual_amount' => $real ? (string) $real->actual_total : null,
            'difference_amount' => $real ? (string) $real->difference_amount : null,
            'next_flow' => $phase, 'ready_for_final_reviewer' => $ready,
            'blocking_codes' => $blocked, 'checks' => $checks,
            'database_writes' => 0, 'gp_drafts_created' => 0, 'gl_writes' => 0,
            'runtime_http_verified' => false];
    }

    private function moneyEqual(string $a, string $b): bool
    {
        try { return Rules::equal($a, $b); }
        catch (DomainException $error) { return false; }
    }

    private function phase(?string $classification, string $status, ?string $varianceStatus): array
    {
        if ($status === 'FINAL_APPROVAL') return ['code' => 'FINANCE_APPROVER',
            'label' => 'Menunggu Finance Final Approver', 'route' => 'purchasing-v2-i14-finance-final-approver'];
        if ($status === 'GR_COMPLETED' || $status === 'SETTLED') return ['code' => 'DONE',
            'label' => 'Final Review sudah selesai.', 'route' => null];
        if ($status === 'FINAL_REVIEW') return ['code' => 'FINANCE_FINAL_REVIEWER',
            'label' => 'Review final setelah seluruh gate lengkap.', 'route' => 'purchasing-v2-i14-finance-final-reviewer'];
        if ($classification === 'SESUAI' && $status === 'REALIZATION_SUBMITTED') return ['code' => 'CLASSIFY_EQUAL',
            'label' => 'SESUAI: validasi pajak dan I09, lalu Lanjut ke Final Review.',
            'route' => 'purchasing-v2-i13-finance-tax-reviewer'];
        if ($classification === 'KURANG') {
            return match ($status) {
                'REALIZATION_SUBMITTED' => ['code' => 'SHORTFALL_FINANCE',
                    'label' => 'KURANG: Finance Reviewer tentukan sumber bank dan ajukan tambahan dana.',
                    'route' => 'purchasing-v2-i11-finance-shortfall-reviewer'],
                'SHORTFALL_APPROVAL' => $varianceStatus === 'PENDING_APPROVAL'
                    ? ['code' => 'SHORTFALL_APPROVER', 'label' => 'Finance Approver menyetujui kekurangan dana.',
                        'route' => 'purchasing-v2-i11-finance-shortfall-approver']
                    : ['code' => 'SHORTFALL_RELEASE', 'label' => 'Finance Reviewer merilis transfer tambahan yang sudah approved.',
                        'route' => 'purchasing-v2-i11-finance-shortfall-reviewer'],
                'SHORTFALL_RELEASED' => ['code' => 'SHORTFALL_REQUESTER_CONFIRM',
                    'label' => 'Requester mengonfirmasi penerimaan tambahan dana.',
                    'route' => 'purchasing-v2-i11-requester-shortfall'],
                default => ['code' => 'SHORTFALL_REVIEW', 'label' => 'Periksa tahapan kekurangan dana.',
                    'route' => 'purchasing-v2-i11-finance-shortfall-reviewer'],
            };
        }
        if ($classification === 'LEBIH') {
            return match ($status) {
                'REALIZATION_SUBMITTED' => ['code' => 'SURPLUS_FINANCE',
                    'label' => 'LEBIH: Finance Reviewer tentukan bank penerima refund dan ajukan review.',
                    'route' => 'purchasing-v2-i12-finance-surplus-reviewer'],
                'SURPLUS_RETURN_PENDING' => ['code' => 'SURPLUS_APPROVER',
                    'label' => 'Finance Approver menyetujui tujuan pengembalian dana.',
                    'route' => 'purchasing-v2-i12-finance-surplus-approver'],
                'SURPLUS_RETURN_VERIFICATION' => ['code' => 'SURPLUS_REFUND_PROOF',
                    'label' => 'Requester unggah bukti refund; Finance verifikasi dana masuk.',
                    'route' => 'purchasing-v2-i12-finance-surplus-reviewer'],
                default => ['code' => 'SURPLUS_REVIEW', 'label' => 'Periksa tahapan pengembalian kelebihan.',
                    'route' => 'purchasing-v2-i12-finance-surplus-reviewer'],
            };
        }
        return ['code' => 'REALIZATION_WORKFLOW', 'label' => 'Lengkapi realisasi terlebih dahulu.',
            'route' => 'purchasing-v2-i13-finance-tax-reviewer'];
    }
}
