<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * I20-B: one source PO -> one GP DRAFT. Never POST, never generate legacy GL.
 * Issuance is the accrual proposal date; recognition requires later cutoff evidence.
 * The Finance GP service is the only writer for draft/journal rows.
 */
final class ErpRaV1I20bPoAccrualDraftService
{
    private const LINKS = 'erp_ra_i20b_po_accrual_links';
    private const PT = ['BKJB', 'MDMF'];

    public function __construct(
        private readonly I12I13R02UniversalTemplateService $templates,
        private readonly ErpRaV1I20NativeDraftAdapter $general,
    ) {}

    private static function prerequisites(): void
    {
        foreach ([
            self::LINKS, 'pur_v2_requests', 'pur_v2_request_events',
            'pur_v2_purchase_orders', 'pur_v2_ap_liabilities', 'pur_v2_disbursements',
            'finance_general_postings', 'finance_general_posting_journals',
            'finance_journal_entries', 'finance_v11_i14_events',
            'finance_v11_company_coas',
            'finance_pd_v2_policy_b_maps',
        ] as $table) {
            if (!Schema::hasTable($table)) {
                throw new InvalidArgumentException('I20-B schema belum siap: '.$table);
            }
        }
    }

    private static function decimal(mixed $input): string
    {
        $value = trim((string) $input);
        if (preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $value) !== 1) {
            throw new InvalidArgumentException('Nilai PO bukan nominal dua desimal yang valid.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $result = (ltrim($whole, '0') ?: '0').'.'.str_pad($fraction, 2, '0');
        if ($result === '0.00') throw new InvalidArgumentException('Nominal PO wajib positif.');
        return $result;
    }

    /**
     * Safe to call after the Purchasing approval transaction commits.
     * Missing mapping must never cancel an already-approved PO.
     */
    public function afterIssue(string $company, string $requestId, ?string $actorId): array
    {
        try {
            return $this->stage($company, $requestId, $actorId, false);
        } catch (Throwable $error) {
            Log::warning('ERP_RA_V1_I20B_PO_GP_DRAFT_PENDING', [
                'company_code' => $company, 'request_id' => $requestId,
                'error_code' => class_basename($error),
            ]);
            return ['contract' => 'ERP-RA-V1-I20B', 'status' => 'PENDING_FINANCE_REVIEW',
                'gp_drafts_created' => 0, 'gl_posted' => false];
        }
    }

    /** Preview is read-only; it never stages missing historical requests. */
    public function preview(string $company, string $requestId, bool $historical = false): array
    {
        self::prerequisites();
        if (!in_array($company, self::PT, true) || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $requestId) !== 1) {
            throw new InvalidArgumentException('PT / ULID PR tidak valid.');
        }
        $doc = DB::table('pur_v2_requests')->where('id', $requestId)
            ->where('company_code', $company)->first([
                'id', 'request_number', 'mode', 'status', 'company_code', 'category_code', 'outlet_id',
            ]);
        $blocks = [];
        if (!$doc || (string) $doc->mode !== 'PENGAJUAN') {
            throw new InvalidArgumentException('PR Pengajuan Dana tidak ditemukan pada PT ini.');
        }
        if (!$historical && (string) $doc->status !== 'PO_ISSUED') {
            $blocks[] = 'DRAFT otomatis hanya untuk PO baru pada tahap PO_ISSUED.';
        }
        // HF03A-HF01: one explicitly replayed FUNDS_RELEASED PO may recover its
        // missed issuance DRAFT. This never creates a GL journal or advances source status.
        $releasedTransfers = $historical && (string) $doc->status === 'FUNDS_RELEASED'
            ? DB::table('pur_v2_disbursements as d')
                ->join('pur_v2_purchase_orders as p', 'p.id', '=', 'd.purchase_order_id')
                ->join('pur_v2_request_events as e', 'e.id', '=', 'd.release_event_id')
                ->where('d.request_id', $requestId)->where('d.company_code', $company)
                ->where('d.status', 'RELEASED')->whereNotNull('d.release_event_id')
                ->whereNotNull('d.proof_sha256')->whereNotNull('d.proof_storage_path')
                ->where('e.request_id', $requestId)->where('e.action_code', 'RECORD_RELEASE')
                ->whereColumn('e.actor_user_id', 'd.released_by_user_id')
                ->where('p.request_id', $requestId)->where('p.company_code', $company)
                ->where('p.status', 'RELEASED')->limit(2)->get(['d.id']) : collect();
        $historicalReleaseEligible = $releasedTransfers->count() === 1;
        $historicalAccepted = $historical && (string) $doc->status === 'GR_COMPLETED'
            && Schema::hasTable('pur_v2_i12_completions')
            && DB::table('pur_v2_i12_completions')->where('request_id', $requestId)
                ->where('company_code', $company)->where('status', 'COMPLETED')->exists();
        if ($historical && (string) $doc->status !== 'PO_ISSUED'
            && !$historicalAccepted && !$historicalReleaseEligible) {
            $blocks[] = 'Backfill hanya untuk PO_ISSUED, FUNDS_RELEASED dengan satu bukti transfer, atau GR_COMPLETED yang disahkan.';
        }
        $orders = DB::table('pur_v2_purchase_orders')->where('request_id', $requestId)->limit(2)->get();
        if ($orders->count() !== 1) $blocks[] = 'Jumlah PO untuk PR ini harus tepat satu.';
        $po = $orders->count() === 1 ? $orders->first() : null;
        $issue = null;
        if ($po) {
            if ((string) $po->company_code !== $company || (string) $po->category_code !== (string) $doc->category_code
                || !in_array((string) $po->status, ['ISSUED', 'RELEASED'], true)
                || trim((string) $po->order_number) === '' || $po->issued_at === null) {
                $blocks[] = 'Identitas/status PO dan PT tidak konsisten.';
            }
            $issue = DB::table('pur_v2_request_events')->where('id', $po->issue_event_id)
                ->where('request_id', $requestId)->first(['id','action_code','to_status']);
            if (!$issue || (string) $issue->action_code !== 'APPROVER_APPROVE'
                || (string) $issue->to_status !== 'PO_ISSUED') {
                $blocks[] = 'Event persetujuan PO belum dapat diverifikasi.';
            }
        }
        $link = DB::table(self::LINKS)->where('request_id', $requestId)->first();
        $existingGp = $link ? DB::table('finance_general_postings')->where('id', $link->general_posting_id)
            ->first(['id','status','company_code','outlet_id']) : null;
        if ($link) {
            // Once linked, later legitimate lifecycle movement does not invalidate replay.
            $blocks = array_values(array_filter($blocks, static fn (string $message): bool =>
                !in_array($message, [
                    'DRAFT otomatis hanya untuk PO baru pada tahap PO_ISSUED.',
                    'Backfill hanya untuk PO_ISSUED, FUNDS_RELEASED dengan satu bukti transfer, atau GR_COMPLETED yang disahkan.',
                ], true)));
            if (!$existingGp || (string) $link->company_code !== $company
                || (string) $existingGp->company_code !== $company
                || (string) $link->purchase_order_id !== (string) ($po?->id ?? '')
                || (string) ($existingGp->outlet_id ?? '') !== (string) ($doc->outlet_id ?? '')) {
                $blocks[] = 'Tautan GP I20-B perlu rekonsiliasi.';
            }
            return [
                'contract' => 'ERP-RA-V1-I20B', 'company_code' => $company, 'request_id' => $requestId,
                'po_number' => $po?->order_number, 'source_status' => (string) $doc->status,
                'status' => $blocks ? 'REVIEW_REQUIRED' : 'ALREADY_STAGED',
                'general_posting_id' => $existingGp?->id, 'gp_status' => $existingGp?->status,
                'blockers' => $blocks, 'ready' => false, 'database_writes' => 0,
                'gp_drafts_created' => 0, 'gl_posted' => false,
            ];
        }
        $apRows = $po ? DB::table('pur_v2_ap_liabilities')->where('request_id', $requestId)
            ->where('purchase_order_id', $po->id)->limit(2)->get() : collect();
        if ($apRows->count() !== 1) $blocks[] = 'Provisional AP harus tepat satu untuk PO.';
        $ap = $apRows->count() === 1 ? $apRows->first() : null;
        $amount = null;
        if ($po && $ap) {
            try {
                $amount = self::decimal($po->estimated_total);
                if (self::decimal($ap->provisional_amount) !== $amount
                    || (string) $ap->company_code !== $company
                    || (string) $ap->gl_posting_status !== 'NOT_POSTED') {
                    $blocks[] = 'Nilai/status AP provisional tidak sesuai sumber PO.';
                }
            } catch (Throwable $error) { $blocks[] = 'Nominal PO/AP tidak valid.'; }
        }
        // I14 commitment is explicitly NON-LEDGER. Every other I14 leg is a competing writer.
        if (DB::table('finance_v11_i14_events')->where('request_id', $requestId)
            ->where('stage', '<>', 'PO_COMMITMENT')->exists()) {
            $blocks[] = 'Ada jurnal I14 untuk PR ini. Rekonsiliasi sebelum membuat draft baru.';
        }
        foreach (['erp_ra_i11_hf05_gp_links', 'erp_ra_i11_hf06a_gp_links'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->where('request_id', $requestId)->exists()) {
                $blocks[] = 'Sudah ada draft Policy B/Prepayment terdahulu.';
            }
        }
        // I20-C can be staged before recovered I20-B; its own verified source link
        // must not be mistaken for an unrelated competing General Posting.
        $transferLinks = DB::table('erp_ra_i20c_transfer_gp_links')
            ->where('request_id', $requestId)->where('company_code', $company)
            ->limit(2)->get(['general_posting_id']);
        if ($transferLinks->count() > 1) $blocks[] = 'Link I20-C transfer ganda; rekonsiliasi dahulu.';
        $allowedTransferGp = [];
        if ($transferLinks->count() === 1) {
            $cGp = DB::table('finance_general_postings')
                ->where('id', $transferLinks->first()->general_posting_id)
                ->where('company_code', $company)->where('status', 'DRAFT')
                ->where('posting_version', 0)->first(['id', 'metadata']);
            $cMeta = $cGp ? json_decode((string) $cGp->metadata, true) : null;
            if (!$cGp || !is_array($cMeta)
                || ($cMeta['posting_mode'] ?? '') !== 'V11_NATIVE_SNAPSHOT') {
                $blocks[] = 'Link I20-C existing tidak menunjuk draft V11 yang aman.';
            } else {
                $allowedTransferGp = [(string) $cGp->id];
            }
        }
        if (DB::table('finance_general_postings')->where('company_code', $company)
                ->whereIn('reference_no', array_filter([(string) $doc->request_number,
                    (string) ($po?->order_number ?? '')]))->whereIn('status', ['DRAFT','POSTED'])
                ->when($allowedTransferGp, static fn ($q) => $q->whereNotIn('id', $allowedTransferGp))->exists()
            || DB::table('finance_journal_entries')->where('company_code', $company)
                ->where('source_id', $requestId)->exists()) {
            $blocks[] = 'Ada referensi GP/GL lain untuk dokumen ini.';
        }
        $date = null;
        if ($po && $po->issued_at) {
            try { $date = CarbonImmutable::parse((string) $po->issued_at, 'Asia/Jakarta')->toDateString(); }
            catch (Throwable $error) { $blocks[] = 'Tanggal PO tidak valid.'; }
        }
        $lines = [];
        $roles = [];
        if ($po && $amount !== null) {
            try {
                $defaults = $this->templates->resolveForPostingSystem(
                    $company, 'PURCHASE_ORDER', (string) $doc->category_code);
                foreach (['PO_COST_OR_ASSET', 'AP_PO'] as $role) {
                    $roles[$role] = $defaults['resolved_roles'][$role]['company_coa_id'] ?? null;
                    if (!$roles[$role]) $blocks[] = 'Mapping CoA '.$role.' belum lengkap.';
                }
                if ($roles['PO_COST_OR_ASSET'] && $roles['AP_PO']
                    && (string) $roles['PO_COST_OR_ASSET'] === (string) $roles['AP_PO']) {
                    $blocks[] = 'Akun Biaya/Aset dan Hutang harus berbeda.';
                }
                if (!in_array(null, $roles, true) && count(array_unique($roles)) === 2) {
                    $lines = [
                        ['v11_coa_id' => $roles['PO_COST_OR_ASSET'], 'debit' => $amount,
                            'credit' => '0.00', 'description' => 'Pengakuan biaya/aset PO (menunggu cutoff)'],
                        ['v11_coa_id' => $roles['AP_PO'], 'debit' => '0.00',
                            'credit' => $amount, 'description' => 'Utang pembelian PO'],
                    ];
                    $this->general->prepare($company, $doc->outlet_id ?: null, $lines);
                }
            } catch (Throwable $error) {
                $blocks[] = 'Mapping COA V11 PO_COST_OR_ASSET / AP_PO belum siap atau akun biaya salah klasifikasi.';
                $lines = [];
            }
        }
        $snapshot = $po ? hash('sha256', (string) $po->item_snapshot.'|'.(string) $po->review_snapshot) : null;
        $fingerprint = hash('sha256', json_encode([
            $company, $requestId, $po?->id, $po?->issue_event_id,
            $po?->estimated_total, $date, $snapshot, $roles,
        ], JSON_THROW_ON_ERROR));
        return [
            'contract' => 'ERP-RA-V1-I20B', 'company_code' => $company, 'request_id' => $requestId,
            'request_number' => (string) $doc->request_number, 'po_id' => $po?->id,
            'po_number' => $po?->order_number, 'source_status' => (string) $doc->status,
            'category_code' => (string) $doc->category_code, 'outlet_id' => $doc->outlet_id,
            'issue_event_id' => $issue?->id, 'business_date' => $date,
            'amount' => $amount, 'source_snapshot_sha256' => $snapshot,
            'fingerprint' => $fingerprint, 'lines' => $lines,
            'status' => $blocks ? 'BLOCKED' : 'READY_TO_DRAFT',
            'ready' => $blocks === [] && count($lines) === 2,
            'blockers' => array_values(array_unique($blocks)),
            'posting_hold' => 'I20D_RECEIPT_CUTOFF_TAX_REVIEW',
            'database_writes' => 0, 'gp_drafts_created' => 0, 'gl_posted' => false,
        ];
    }

    public function stage(string $company, string $requestId, ?string $actorId, bool $historical): array
    {
        return DB::transaction(function () use ($company, $requestId, $actorId, $historical): array {
            $lock = DB::table('pur_v2_requests')->where('id', $requestId)
                ->where('company_code', $company)->lockForUpdate()->first(['id']);
            if (!$lock) throw new InvalidArgumentException('PR tidak ada dalam scope perusahaan.');
            $preview = $this->preview($company, $requestId, $historical);
            if (($preview['status'] ?? '') === 'ALREADY_STAGED') {
                return ['contract' => 'ERP-RA-V1-I20B', 'status' => 'SKIP_IDENTICAL',
                    'general_posting_id' => $preview['general_posting_id'],
                    'gp_drafts_created' => 0, 'gl_posted' => false];
            }
            if (!$preview['ready']) {
                return ['contract' => 'ERP-RA-V1-I20B', 'status' => 'PENDING_FINANCE_REVIEW',
                    'blockers' => $preview['blockers'], 'gp_drafts_created' => 0, 'gl_posted' => false];
            }
            $gp = $this->general->stage([
                'company_code' => $company, 'outlet_id' => $preview['outlet_id'],
                'source_module' => 'BIAYA',
                'source_identity' => 'ERP_RA_I20B:PO_ACCRUAL:'.$preview['po_id'],
                'business_date' => $preview['business_date'],
                'journal_date' => $preview['business_date'],
                'marking' => 'UNMARKING', 'reference_no' => $preview['request_number'],
                'description' => 'Draft pengakuan PO '.$preview['po_number'].' (perlu penerimaan/cutoff)',
                'lines' => $preview['lines'],
            ], $actorId);
            if (($gp['status'] ?? '') !== 'DRAFT') {
                throw new InvalidArgumentException('GP tidak menghasilkan draft baru.');
            }
            DB::table(self::LINKS)->insert([
                'id' => (string) Str::ulid(), 'request_id' => $requestId,
                'purchase_order_id' => $preview['po_id'], 'issue_event_id' => $preview['issue_event_id'],
                'company_code' => $company, 'general_posting_id' => $gp['general_posting_id'],
                'source_snapshot_sha256' => $preview['source_snapshot_sha256'],
                'mapping_snapshot_sha256' => hash('sha256', json_encode($preview['lines'], JSON_THROW_ON_ERROR)),
                'source_fingerprint' => $preview['fingerprint'],
                'trigger_origin' => $historical ? 'OPERATOR_CLI' : 'PO_ISSUED_AFTER_COMMIT',
                'source_actor_user_id' => $actorId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            return [
                'contract' => 'ERP-RA-V1-I20B', 'status' => 'DRAFT_CREATED',
                'company_code' => $company, 'request_id' => $requestId,
                'general_posting_id' => $gp['general_posting_id'],
                'gp_drafts_created' => 1, 'gl_posted' => false,
                'posting_hold' => 'I20D_RECEIPT_CUTOFF_TAX_REVIEW',
            ];
        }, 3);
    }
}
