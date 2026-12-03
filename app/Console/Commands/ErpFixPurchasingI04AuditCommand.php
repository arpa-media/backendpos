<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpRaV1\ErpRaV1I20dFinalDraftService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * I04 diagnosis is read-only. It never promotes a purchasing state, creates
 * realisation evidence, stages GP, or writes to either GL implementation.
 */
final class ErpFixPurchasingI04AuditCommand extends Command
{
    protected $signature = 'erp:fix-purchasing-i04-audit
        {--company= : Exact company BKJB or MDMF}
        {--request= : Exact 26-character request ULID}
        {--mode=ALL : ALL / PURCHASE / REIMBURSE_ACCRUAL / REIMBURSE_PAYMENT}
        {--json : Output JSON}';

    protected $description = 'Read-only I04 source, I20B/C and I20D GP DRAFT readiness audit.';

    public function handle(ErpRaV1I20dFinalDraftService $i20d): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        $requestId = strtoupper(trim((string) $this->option('request')));
        $selection = strtoupper(trim((string) $this->option('mode')));
        $report = [
            'contract' => 'ERP-FIX-POSTING-PURCHASING-I04',
            'mode' => 'READ_ONLY',
            'company_code' => $company,
            'request_id' => $requestId,
            'database_writes' => 0,
            'gp_drafts_created' => 0,
            'gl_posted' => false,
            'auto_post_gl' => false,
            'gate' => 'NO_GO_GL_POST_UNTIL_I06',
        ];

        try {
            if (!in_array($company, ['BKJB', 'MDMF'], true)
                || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $requestId) !== 1
                || !in_array($selection, ['ALL', 'PURCHASE', 'REIMBURSE_ACCRUAL', 'REIMBURSE_PAYMENT'], true)) {
                throw new \InvalidArgumentException('Company, request ULID atau mode tidak valid.');
            }
            foreach (['pur_v2_requests', 'finance_general_postings', 'erp_ra_i20b_po_accrual_links',
                'erp_ra_i20c_transfer_gp_links', 'erp_ra_i20d_gp_links'] as $table) {
                if (!Schema::hasTable($table)) {
                    throw new \InvalidArgumentException('Tabel belum siap: '.$table);
                }
            }

            $request = DB::table('pur_v2_requests')->where('id', $requestId)
                ->where('company_code', $company)
                ->first(['id', 'request_number', 'mode', 'status', 'category_code']);
            if (!$request || !in_array((string) $request->mode, ['PENGAJUAN', 'REIMBURSE'], true)) {
                throw new \InvalidArgumentException('Permintaan tidak ditemukan pada PT atau bukan pengajuan/reimburse V2.');
            }
            $modes = (string) $request->mode === 'PENGAJUAN'
                ? ['PURCHASE'] : ['REIMBURSE_ACCRUAL', 'REIMBURSE_PAYMENT'];
            if ($selection !== 'ALL') {
                if (!in_array($selection, $modes, true)) {
                    throw new \InvalidArgumentException('Mode audit tidak cocok dengan tipe permintaan.');
                }
                $modes = [$selection];
            }
            $report['request_number'] = (string) $request->request_number;
            $report['source_mode'] = (string) $request->mode;
            $report['source_status'] = (string) $request->status;
            $report['category_code'] = (string) $request->category_code;

            $upstream = [];
            if ((string) $request->mode === 'PENGAJUAN') {
                foreach (['I20B_PO_ACCRUAL' => 'erp_ra_i20b_po_accrual_links',
                    'I20C_FUND_TRANSFER' => 'erp_ra_i20c_transfer_gp_links'] as $leg => $table) {
                    $link = DB::table($table)->where('company_code', $company)
                        ->where('request_id', $requestId)->first(['general_posting_id']);
                    $gp = $link ? DB::table('finance_general_postings')
                        ->where('id', $link->general_posting_id)->where('company_code', $company)
                        ->first(['id', 'status']) : null;
                    $upstream[] = ['leg' => $leg,
                        'gp_id' => $gp ? (string) $gp->id : null,
                        'gp_status' => $gp ? (string) $gp->status : 'NOT_STAGED'];
                }
            }
            $report['upstream_gp'] = $upstream;

            $existing = DB::table('erp_ra_i20d_gp_links')->where('company_code', $company)
                ->where('request_id', $requestId)->orderBy('leg_code')
                ->get(['leg_code', 'general_posting_id']);
            $report['i20d_gp'] = $existing->map(function ($link) use ($company) {
                $gp = DB::table('finance_general_postings')->where('id', $link->general_posting_id)
                    ->where('company_code', $company)->first(['status']);
                return ['leg' => (string) $link->leg_code,
                    'gp_id' => (string) $link->general_posting_id,
                    'gp_status' => $gp ? (string) $gp->status : 'MISSING'];
            })->all();

            $previews = [];
            foreach ($modes as $mode) {
                $candidate = $i20d->preview($company, $requestId, $mode);
                $previews[] = ['mode' => $mode, 'status' => $candidate['status'],
                    'ready' => $candidate['ready'], 'linked_count' => $candidate['linked_count'],
                    'legs' => $candidate['legs'], 'blockers' => $candidate['blockers']];
            }
            $report['i20d_previews'] = $previews;

            if ((string) $request->mode === 'PENGAJUAN'
                && (string) $request->status !== 'GR_COMPLETED') {
                $report['status'] = 'AWAITING_I12_GR_SA_COMPLETED';
                $report['next_step'] = 'Selesaikan penerimaan/realisasi I12 yang sah. I04 tidak mengubah status sumber.';
            } elseif ((string) $request->mode === 'REIMBURSE'
                && !in_array((string) $request->status, ['APPROVED_FOR_PAYMENT', 'PAID'], true)) {
                $report['status'] = 'AWAITING_REIMBURSE_APPROVAL';
                $report['next_step'] = 'Selesaikan approval reimburse dan separation of duties; jangan membuat payout dummy.';
            } elseif ((string) $request->mode === 'REIMBURSE'
                && (string) $request->status !== 'PAID'
                && in_array('REIMBURSE_PAYMENT', $modes, true)) {
                $report['status'] = 'AWAITING_REIMBURSE_PAYMENT';
                $report['next_step'] = 'Draft accrual jika sudah READY; payment menunggu PAID dan bukti bank asli.';
            } elseif (collect($previews)->contains(fn ($p) => $p['status'] === 'BLOCKED')) {
                $report['status'] = 'REVIEW_REQUIRED';
                $report['next_step'] = 'Review blocker per leg, bukti, dan mapping V11. Jangan POST GL.';
            } elseif (collect($previews)->every(fn ($p) => $p['status'] === 'ALREADY_STAGED')) {
                $report['status'] = 'ALL_SELECTED_LEGS_STAGED';
                $report['next_step'] = 'Review draft di General Posting; I06 masih mengontrol POST GL.';
            } else {
                $report['status'] = 'READY_FOR_EXPLICIT_I20D_DRAFT';
                $report['next_step'] = 'Jalankan erp-ra:i20d-final-drafts dengan --apply --ack=I20D_DRAFT_ONLY hanya setelah review.';
            }
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            return self::SUCCESS;
        } catch (Throwable $e) {
            $report['status'] = 'SAFE_STOP';
            $report['error'] = $e->getMessage();
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            return self::FAILURE;
        }
    }
}
