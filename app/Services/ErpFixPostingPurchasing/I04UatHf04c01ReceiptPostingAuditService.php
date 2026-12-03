<?php

declare(strict_types=1);

namespace App\Services\ErpFixPostingPurchasing;

use App\Services\ErpRaV1\ErpRaV1I20dFinalDraftService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Side-by-side, exact-request diagnostics. Intentionally has NO database mutation methods. */
final class I04UatHf04c01ReceiptPostingAuditService
{
    public const CONTRACT = 'ERP-FIX-POSTING-PURCHASING-I04-UAT-HF04C01';
    public const COMPANY = 'BKJB';
    public const REQUEST = '01M8CF6Q3GQX6960SBQCJ49ZVR';

    public function __construct(private readonly ErpRaV1I20dFinalDraftService $i20d) {}

    public function inspect(string $company, string $requestId): array
    {
        $out = [
            'contract' => self::CONTRACT, 'mode' => 'READ_ONLY',
            'company_code' => $company, 'request_id' => $requestId,
            'database_writes' => 0, 'gl_writes' => 0, 'gp_drafts_created' => 0,
            'no_schema_change' => true,
        ];
        if ($company !== self::COMPANY || $requestId !== self::REQUEST) {
            return [...$out, 'status' => 'SAFE_STOP_EXACT_SCOPE_ONLY'];
        }
        $tables = [
            'pur_v2_requests', 'pur_v2_i11_acceptance_drafts', 'pur_v2_i11_final_reviews',
            'pur_v2_i12_completions', 'pur_v2_i12_posting_intents',
            'pur_v2_request_events', 'pur_v2_realizations', 'pur_v2_realization_documents',
            'pur_v2_disbursements', 'pur_v2_surplus_returns',
            'finance_treasury_accounts', 'finance_chart_of_accounts',
            'finance_v11_company_coas', 'finance_pd_v2_policy_b_maps',
            'finance_general_postings', 'erp_ra_i20b_po_accrual_links',
            'erp_ra_i20c_transfer_gp_links', 'erp_ra_i20d_gp_links',
        ];
        $missing = array_values(array_filter($tables, static fn(string $table): bool => !Schema::hasTable($table)));
        if ($missing) return [...$out, 'status' => 'SAFE_STOP_SCHEMA_MISSING', 'missing_tables' => $missing];

        $req = DB::table('pur_v2_requests')->where('id', $requestId)
            ->where('company_code', $company)->where('mode', 'PENGAJUAN')->first();
        if (!$req) return [...$out, 'status' => 'SAFE_STOP_REQUEST_NOT_FOUND'];
        $draft = DB::table('pur_v2_i11_acceptance_drafts')->where('request_id', $requestId)->first();
        $review = DB::table('pur_v2_i11_final_reviews')->where('request_id', $requestId)
            ->orderByDesc('round_no')->first();
        $completion = DB::table('pur_v2_i12_completions')->where('request_id', $requestId)->first();
        $event = $completion && $completion->completion_event_id
            ? DB::table('pur_v2_request_events')->where('request_id', $requestId)
                ->where('id', (string) $completion->completion_event_id)->first() : null;
        $eventMeta = $event ? json_decode((string) $event->metadata, true) : [];
        $eventMeta = is_array($eventMeta) ? $eventMeta : [];
        $draftNumber = trim((string) ($draft->draft_reference ?? ''));
        $eventNumber = trim((string) ($eventMeta['document_number'] ?? ''));
        $numberMatches = $draftNumber !== '' && $draftNumber === $eventNumber;
        $valid410 = $numberMatches && preg_match('/^410[0-9]{12}$/D', $draftNumber) === 1;
        $realization = DB::table('pur_v2_realizations')->where('request_id', $requestId)->first();
        $docs = $realization ? DB::table('pur_v2_realization_documents')
            ->where('realization_id', (string) $realization->id)
            ->orderBy('document_type')->get(['document_type', 'original_name', 'sha256']) : collect();

        $bankIds = [];
        $disbursement = DB::table('pur_v2_disbursements')->where('request_id', $requestId)->first();
        $surplus = DB::table('pur_v2_surplus_returns')->where('request_id', $requestId)
            ->orderByDesc('round_no')->first();
        if ($disbursement) $bankIds['FUND_RELEASED'] = (string) $disbursement->funding_treasury_account_id;
        if ($surplus) $bankIds['SURPLUS_REFUND'] = (string) $surplus->receiving_treasury_account_id;
        $banks = [];
        foreach ($bankIds as $leg => $bankId) {
            $treasury = DB::table('finance_treasury_accounts')->where('id', $bankId)
                ->where('company_code', $company)->first();
            $legacy = $treasury && $treasury->finance_coa_id
                ? DB::table('finance_chart_of_accounts')->where('id', (string) $treasury->finance_coa_id)->first(['code', 'name'])
                : null;
            $mapped = DB::table('finance_pd_v2_policy_b_maps as m')
                ->leftJoin('finance_v11_company_coas as c', 'c.id', '=', 'm.v11_coa_id')
                ->where('m.company_code', $company)->where('m.role', 'BANK_CASH')
                ->where('m.treasury_account_id', $bankId)->where('m.is_active', true)
                ->get(['m.v11_coa_id', 'c.code', 'c.name', 'c.account_type', 'c.is_active as coa_active',
                    'c.is_postable', 'm.revision']);
            $banks[$leg] = [
                'treasury_id' => $bankId,
                'treasury_found' => (bool) $treasury,
                'bank_name' => $treasury ? (string) $treasury->bank_name : null,
                'bank_number_masked' => $treasury ? '****'.substr(preg_replace('/\D/', '', (string) $treasury->account_number), -4) : null,
                'treasury_active' => $treasury ? (bool) $treasury->is_active : false,
                'legacy_coa_code_for_diagnostic_only' => $legacy ? (string) $legacy->code : null,
                'bank_cash_v11_map_count' => $mapped->count(),
                'bank_cash_v11_maps' => $mapped->map(static fn(object $m): array => [
                    'v11_coa_id' => (string) $m->v11_coa_id, 'coa_code' => (string) ($m->code ?? ''),
                    'coa_name' => (string) ($m->name ?? ''), 'account_type' => (string) ($m->account_type ?? ''),
                    'active_postable' => (bool) ($m->coa_active ?? false) && (bool) ($m->is_postable ?? false),
                    'revision' => (int) $m->revision,
                ])->all(),
            ];
        }

        $intents = DB::table('pur_v2_i12_posting_intents')->where('request_id', $requestId)
            ->orderBy('leg_code')->get(['leg_code', 'status', 'amount', 'general_posting_id']);
        $gp = [];
        foreach (['PO_ACCRUAL' => 'erp_ra_i20b_po_accrual_links',
            'FUND_TRANSFER' => 'erp_ra_i20c_transfer_gp_links',
            'REALIZATION' => 'erp_ra_i20d_gp_links'] as $leg => $table) {
            $rows = DB::table($table)->where('request_id', $requestId)->where('company_code', $company)->get();
            $gp[$leg] = $rows->map(static function(object $link) use ($company): array {
                $posting = DB::table('finance_general_postings')->where('id', (string) $link->general_posting_id)
                    ->where('company_code', $company)->first(['status']);
                return [
                    'leg' => (string) ($link->leg_code ?? ''),
                    'gp_id' => (string) $link->general_posting_id,
                    'gp_status' => $posting ? (string) $posting->status : 'MISSING',
                ];
            })->all();
        }

        try {
            $preview = $this->i20d->preview($company, $requestId, 'PURCHASE');
            $i20d = [
                'status' => $preview['status'] ?? 'UNKNOWN',
                'ready' => (bool) ($preview['ready'] ?? false),
                'blockers' => $preview['blockers'] ?? [],
                'legs' => array_map(static fn(array $leg): array => [
                    'code' => (string) ($leg['code'] ?? ''),
                    'debit_total' => (string) ($leg['debit_total'] ?? ''),
                    'credit_total' => (string) ($leg['credit_total'] ?? ''),
                ], $preview['legs'] ?? []),
            ];
        } catch (Throwable $e) {
            $i20d = ['status' => 'SAFE_STOP_PREVIEW_FAILED', 'exception_class' => get_class($e)];
        }
        return [
            ...$out, 'request_number' => (string) $req->request_number,
            'source_status' => (string) $req->status,
            'receipt' => [
                'i11_approved' => $review && (string) $review->status === 'APPROVED',
                'draft_status' => (string) ($draft->status ?? ''),
                'draft_reference' => $draftNumber ?: null,
                'event_document_number' => $eventNumber ?: null,
                'number_consistent' => $numberMatches,
                'official_410_format' => (bool) $valid410,
                'completion_status' => (string) ($completion->status ?? ''),
                'completion_id' => $completion ? (string) $completion->id : null,
                'completion_event_action' => $event ? (string) $event->action_code : null,
                'completion_document_type' => $completion ? (string) $completion->document_type : null,
                'realization_evidence' => $docs->map(static fn(object $d): array => [
                    'type' => (string) $d->document_type,
                    'name' => (string) $d->original_name,
                    'sha256_present' => preg_match('/^[a-f0-9]{64}$/D', (string) $d->sha256) === 1,
                ])->all(),
                'separate_gr_pdf_not_evidenced_by_i12_completion' => true,
            ],
            'bank_mapping' => $banks,
            'i12_intents' => $intents->map(static fn(object $row): array => [
                'leg' => (string) $row->leg_code,
                'status' => (string) $row->status,
                'amount' => (string) $row->amount,
                'linked_to_gp' => !empty($row->general_posting_id),
            ])->all(),
            'general_posting' => $gp,
            'i20d_preview' => $i20d,
            'status' => 'AUDIT_COMPLETE_REVIEW_REQUIRED',
            'next_step' => 'Verifikasi nomor GR dalam sidecar I12 dan COA BANK_CASH rekening SURPLUS_REFUND. Jangan membuat GR baru atau posting GL sebelum bukti cocok.',
        ];
    }
}
