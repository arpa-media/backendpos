<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Read-only staging bridge between legacy GP previews and one-PT V11 CoA.
 * All candidates are evidence only; this class has no stage/post/write method.
 */
final class PtGpGlStagingParityService
{
    public function __construct(
        private readonly FinanceGeneralPostingService $generalPosting,
        private readonly PtJournalDraftPlanner $planner
    ) {
    }

    public function inspect(string $pt, string $postingId): array
    {
        $pt = strtoupper(trim($pt));
        if (!in_array($pt, ['BKJB', 'MDMF', 'APB'], true)) {
            throw new InvalidArgumentException('PT harus BKJB, MDMF atau APB.');
        }
        if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $postingId)) {
            throw new InvalidArgumentException('ID General Posting tidak valid.');
        }
        $posting = DB::table('finance_general_postings')->where('id', $postingId)
            ->where('company_code', $pt)->first([
                'id', 'company_code', 'posting_no', 'status', 'posting_version', 'source_key',
            ]);
        if (!$posting) {
            throw new InvalidArgumentException('General Posting tidak tersedia untuk PT ini.');
        }
        $preview = $this->generalPosting->previewOne($postingId);
        if (strtoupper((string) ($preview['company_code'] ?? '')) !== $pt) {
            throw new InvalidArgumentException('PT pada preview jurnal tidak sesuai.');
        }
        $sourceLines = (array) ($preview['lines'] ?? []);
        if (count($sourceLines) < 2 || count($sourceLines) > 100) {
            throw new InvalidArgumentException('Preview harus terdiri dari 2–100 baris.');
        }

        $ids = [];
        foreach ($sourceLines as $line) {
            $id = trim((string) ($line['account_id'] ?? ''));
            if ($id !== '') $ids[] = $id;
        }
        $legacy = DB::table('finance_chart_of_accounts')->whereIn('id', array_values(array_unique($ids)))
            ->get(['id', 'code', 'name', 'account_type', 'normal_balance', 'is_active', 'is_postable'])
            ->keyBy('id');
        $legacyCodes = $legacy->pluck('code')->filter()->unique()->values()->all();
        $companyAccounts = DB::table('finance_v11_company_coas')
            ->where('company_code', $pt)->whereIn('code', $legacyCodes)
            ->get(['id', 'company_code', 'code', 'name', 'account_type', 'normal_balance', 'is_active', 'is_postable', 'is_header'])
            ->keyBy('code');

        $findings = [];
        $candidates = [];
        $planned = [];
        foreach (array_values($sourceLines) as $index => $line) {
            $lineNo = $index + 1;
            $sourceId = trim((string) ($line['account_id'] ?? ''));
            $sourceAccount = $legacy->get($sourceId);
            if (!$sourceAccount || !$sourceAccount->is_active || !$sourceAccount->is_postable) {
                $findings[] = 'LINE_'.$lineNo.'_LEGACY_ACCOUNT_UNAVAILABLE';
                continue;
            }

            $target = $companyAccounts->get((string) $sourceAccount->code);
            if (!$target || !$target->is_active || !$target->is_postable || $target->is_header) {
                $findings[] = 'LINE_'.$lineNo.'_PT_CODE_MAPPING_REVIEW_REQUIRED';
                continue;
            }
            if ((string) $target->account_type !== (string) $sourceAccount->account_type
                || (string) $target->normal_balance !== (string) $sourceAccount->normal_balance) {
                $findings[] = 'LINE_'.$lineNo.'_ACCOUNT_SEMANTICS_REVIEW_REQUIRED';
                continue;
            }
            $debitValue = (float) ($line['debit'] ?? 0);
            $creditValue = (float) ($line['credit'] ?? 0);
            if (!is_finite($debitValue) || !is_finite($creditValue)
                || abs($debitValue - round($debitValue, 2)) > 0.000001
                || abs($creditValue - round($creditValue, 2)) > 0.000001) {
                $findings[] = 'LINE_'.$lineNo.'_LEGACY_AMOUNT_PRECISION_REVIEW_REQUIRED';
                continue;
            }
            $planned[] = [
                'company_code' => $pt,
                'company_coa_id' => (string) $target->id,
                'debit' => number_format($debitValue, 2, '.', ''),
                'credit' => number_format($creditValue, 2, '.', ''),
                'description' => trim((string) ($line['description'] ?? '')),
            ];
            $candidates[] = [
                'line_no' => $lineNo,
                'legacy_account_code' => (string) $sourceAccount->code,
                'company_account_code' => (string) $target->code,
                'company_coa_id' => (string) $target->id,
                'mapping_basis' => 'EXACT_CODE_TYPE_NORMAL_BALANCE_CANDIDATE_ONLY',
            ];
        }

        $plan = null;
        if ($findings === []) {
            try {
                $plan = $this->planner->preview($pt, $planned);
            } catch (\Throwable $error) {
                $findings[] = 'PT_JOURNAL_DRAFT_NOT_BALANCED_OR_UNSAFE';
            }
        }

        $existing = null;
        if (Schema::hasTable('finance_general_posting_journals')) {
            $linked = DB::table('finance_general_posting_journals')
                ->where('general_posting_id', $postingId)->orderByDesc('posting_version')->first([
                    'posting_version', 'journal_entry_id', 'journal_no',
                ]);
            if ($linked) {
                $header = DB::table('finance_journal_entries')
                    ->where('id', (string) $linked->journal_entry_id)->where('company_code', $pt)
                    ->first(['status', 'total_debit', 'total_credit']);
                $existing = [
                    'journal_link_present' => true,
                    'journal_no' => (string) $linked->journal_no,
                    'journal_found_under_same_pt' => $header !== null,
                    'status' => $header ? (string) $header->status : null,
                    'total_debit' => $header ? (string) $header->total_debit : null,
                    'total_credit' => $header ? (string) $header->total_credit : null,
                ];
                if (!$header) $findings[] = 'LINKED_LEGACY_JOURNAL_PT_MISMATCH_OR_MISSING';
                if ($header && $plan && (
                    (string) $header->total_debit !== $plan['total_debit']
                    || (string) $header->total_credit !== $plan['total_credit']
                )) {
                    $findings[] = 'LEGACY_GL_TOTAL_VS_PT_PREVIEW_MISMATCH';
                }
            }
        }

        $newSourceKey = 'GENERAL:'.(string) $posting->source_key.':V'.((int) $posting->posting_version + 1);
        if (strlen($newSourceKey) > 191) {
            $findings[] = 'NEW_JOURNAL_SOURCE_KEY_TOO_LONG';
        }
        $newCollision = strlen($newSourceKey) <= 191
            && DB::table('finance_pt_journal_entries')->where('company_code', $pt)
                ->where('source_key', $newSourceKey)->exists();
        if ($newCollision) $findings[] = 'PT_JOURNAL_SOURCE_KEY_ALREADY_EXISTS';
        if (strtoupper((string) $posting->status) === 'POSTED') {
            $findings[] = 'LEGACY_GP_ALREADY_POSTED_DO_NOT_CREATE_SECOND_JOURNAL';
        }
        if (strlen($newSourceKey) <= 191 && DB::table('finance_journal_entries')
            ->where('source_key', $newSourceKey)->where('company_code', $pt)->exists()) {
            $findings[] = 'LEGACY_JOURNAL_SOURCE_KEY_EXISTS_DO_NOT_DUPLICATE';
        }

        return [
            'company_code' => $pt,
            'posting_id' => (string) $posting->id,
            'posting_number' => (string) $posting->posting_no,
            'posting_status' => (string) $posting->status,
            'source_line_count' => count($sourceLines),
            'mapped_candidate_count' => count($candidates),
            'candidate_mappings' => $candidates,
            'planned_pt_journal' => $plan,
            'existing_legacy_journal' => $existing,
            'new_journal_source_key_collision' => $newCollision,
            'findings' => array_values(array_unique($findings)),
            'status' => $findings === [] ? 'STAGING_CANDIDATES_REQUIRE_FINANCE_REVIEW'
                : 'STAGING_MAPPING_OR_LEDGER_REVIEW_REQUIRED',
            'gp_gl_posting_activated' => false,
            'database_writes' => 0,
        ];
    }
}
