<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpRaV1\ErpRaV1I20bPoAccrualDraftService;
use App\Services\ErpRaV1\ErpRaV1I20cFundReleasedDraftService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Finance operator's read-only stage diagnosis; never changes master or journals. */
final class ErpFixPurchasingI02Hf03aHf01DiagnosticCommand extends Command
{
    protected $signature = 'erp:fix-purchasing-i02-hf03a-hf01-diagnostic
        {--company=BKJB : BKJB / MDMF}
        {--request= : Exact 26-char request ULID}
        {--json : Print JSON}';

    protected $description = 'I02-HF03A-HF01: diagnose PO and bank V11 GP draft readiness; READ ONLY.';

    public function handle(ErpRaV1I20bPoAccrualDraftService $poService,
        ErpRaV1I20cFundReleasedDraftService $releaseService): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        $request = strtoupper(trim((string) $this->option('request')));
        $result = ['contract' => 'ERP-FIX-POSTING-PURCHASING-I02-HF03A-HF01',
            'mode' => 'READ_ONLY', 'database_writes' => 0, 'gl_posted' => false,
            'company_code' => $company, 'request_id' => $request];
        if (!in_array($company, ['BKJB','MDMF'], true)
            || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $request) !== 1) {
            $result['status'] = 'SAFE_STOP';
            $result['error'] = 'PT atau ULID tidak valid.';
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return self::FAILURE;
        }
        try {
            $doc = DB::table('pur_v2_requests')->where('id', $request)
                ->where('company_code', $company)->where('mode', 'PENGAJUAN')
                ->first(['id', 'request_number', 'status', 'category_code']);
            if (!$doc) throw new \InvalidArgumentException('PR Pengajuan Dana tidak ditemukan pada PT.');
            $result['request_number'] = (string) $doc->request_number;
            $result['source_status'] = (string) $doc->status;
            $result['category_code'] = (string) $doc->category_code;
            $result['mapping_rows'] = DB::table('finance_pd_v2_policy_b_maps as m')
                ->leftJoin('finance_v11_company_coas as c', function ($join) {
                    $join->on('c.id', '=', 'm.v11_coa_id')
                        ->on('c.company_code', '=', 'm.company_code');
                })
                ->where('m.company_code', $company)
                ->whereIn('m.role', ['AP_PO', 'PO_COST_OR_ASSET', 'PO_PREPAYMENT', 'BANK_CASH'])
                ->orderBy('m.role')->orderBy('m.category_code')->limit(100)
                ->get(['m.role', 'm.category_code', 'm.treasury_account_id',
                    'm.is_active as mapping_active', 'c.code as v11_code',
                    'c.name as v11_name', 'c.account_type',
                    'c.is_active as v11_active', 'c.is_postable as v11_postable'])
                ->map(fn ($row) => (array) $row)->all();
            $transfer = DB::table('pur_v2_disbursements')->where('request_id', $request)
                ->where('company_code', $company)->orderByDesc('created_at')->first();
            $treasury = $transfer ? DB::table('finance_treasury_accounts')
                ->where('id', $transfer->funding_treasury_account_id)
                ->where('company_code', $company)
                ->first(['id', 'code', 'bank_name', 'account_number', 'is_active']) : null;
            $result['bank'] = $treasury ? [
                'id' => (string) $treasury->id, 'code' => (string) $treasury->code,
                'bank_name' => (string) $treasury->bank_name,
                'active' => (bool) $treasury->is_active,
                // No full bank account number in any CLI output.
                'number_valid' => (bool) preg_match('/^[0-9]{6,30}$/D',
                    preg_replace('/\D/u', '', (string) $treasury->account_number)),
            ] : null;
            $po = $poService->preview($company, $request, true);
            $result['i20b'] = ['status' => $po['status'], 'ready' => $po['ready'],
                'gp_id' => $po['general_posting_id'] ?? null,
                'blockers' => $po['blockers'] ?? []];
            $release = $releaseService->preview($company, $request, true);
            $result['i20c'] = ['status' => $release['status'], 'ready' => $release['ready'],
                'gp_id' => $release['general_posting_id'] ?? null,
                'blockers' => $release['blockers'] ?? []];
            $poReady = (bool) ($po['ready'] ?? false) || $po['status'] === 'ALREADY_STAGED';
            $releaseReady = (bool) ($release['ready'] ?? false) || $release['status'] === 'ALREADY_STAGED';
            $result['status'] = $poReady && $releaseReady
                ? 'BOTH_READY_OR_STAGED' : 'REVIEW_REQUIRED';
        } catch (Throwable $error) {
            $result['status'] = 'SAFE_STOP';
            $result['error'] = $error->getMessage();
        }
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return $result['status'] === 'SAFE_STOP' ? self::FAILURE : self::SUCCESS;
    }
}
