<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF15AHf09LocalPostingPreflightService;
use App\Services\Finance\FinanceF15ALocalGpWriterService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * S02: read-only local proof and Purchasing I20B/C/D GP -> PT GL parity.
 * The ONLY POST/UNPOST route remains FinanceGeneralPostingController with
 * Sanctum, Access Matrix/Spatie and the existing F15-A/F03 writer.
 */
final class ErpBoSimplifyS02LocalPilotCommand extends Command
{
    protected $signature = 'erp-bo:s02-local-pilot
        {--probe-only : Verify actual DB connection and test-only local writer before changing .env}
        {--company=BKJB : BKJB or MDMF; APB is explicitly unsupported}
        {--posting= : Optional exact GP ULID}
        {--limit=10 : Maximum returned samples, 1-20}
        {--action=post : post or reverse (read-only preflight; no write)}
        {--journal-date= : Required date YYYY-MM-DD for reverse preview}
        {--json : JSON result}';

    protected $description = 'S02 local-only Purchasing I20 GP preflight and PT General Ledger parity (read-only)';

    private const REQUIRED = [
        'finance_general_postings', 'finance_v11_company_coas',
        'finance_pt_general_posting_links', 'finance_pt_journal_entries',
        'finance_pt_journal_lines', 'finance_f03_gp_v11_draft_lines',
        'erp_ra_i20b_po_accrual_links', 'erp_ra_i20c_transfer_gp_links',
        'erp_ra_i20d_gp_links',
    ];

    public function handle(): int
    {
        $result = [
            'contract' => 'ERP-BO-SIMPLIFY-S02',
            'mode' => 'READ_ONLY_LOCAL_DUMMY_I20_GP_GL',
            'status' => 'STARTED',
            'database_writes' => 0,
            'gl_posted' => false,
            'permission_grants' => 0,
            'production_writer_armed' => false,
            'legacy_coa_used' => false,
            'http_sanctum_verified' => false,
        ];
        try {
            $writer = app(FinanceF15ALocalGpWriterService::class);
            $lane = $writer->laneStatus();
            $connection = DB::connection();
            $database = (string) ($connection->selectOne('SELECT DATABASE() AS db_name')?->db_name ?? '');
            $localVerified = $lane['enabled'] === true && $database === 'pos_jaya'
                && ($lane['environment_is_local'] ?? false) === true
                && ($lane['mysql_loopback'] ?? false) === true
                && ($lane['production_writer_switched'] ?? true) === false;
            $result['runtime_guard'] = [
                'app_env_local' => ($lane['environment_is_local'] ?? false) === true,
                'mysql_loopback' => ($lane['mysql_loopback'] ?? false) === true,
                'connected_database_pos_jaya' => $database === 'pos_jaya',
                'writer_f15a_enabled' => ($lane['enabled'] ?? false) === true,
                'i20_dummy_enabled' => ($lane['i20_dummy_enabled'] ?? false) === true,
                'local_verified' => $localVerified,
            ];
            if ($this->option('probe-only')) {
                $result['status'] = $localVerified
                    ? 'LOCAL_BASELINE_VERIFIED'
                    : 'SAFE_STOP_NOT_VERIFIED_LOCAL_DUMMY';
                $result['next_step'] = $localVerified
                    ? 'Test-only base lane verified; S02 opt-in still requires explicit operator acknowledgement.'
                    : 'Stop: backend runtime must be APP_ENV=local, MySQL loopback database pos_jaya, F15-A enabled.';
                $this->emit($result);
                return $localVerified ? self::SUCCESS : self::FAILURE;
            }

            $company = strtoupper(trim((string) $this->option('company')));
            $id = strtoupper(trim((string) $this->option('posting')));
            $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
            $action = strtolower(trim((string) $this->option('action')));
            $journalDate = trim((string) $this->option('journal-date'));
            if (!in_array($company, ['BKJB', 'MDMF'], true)
                || $limit === false || $limit < 1 || $limit > 20
                || ($id !== '' && !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $id))
                || !in_array($action, ['post', 'reverse'], true)
                || ($action === 'reverse' && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $journalDate))) {
                $result['status'] = 'INVALID_OPTIONS';
                $result['next_step'] = '--company=BKJB|MDMF --posting=ULID --limit=1..20 --action=post|reverse --journal-date=YYYY-MM-DD';
                $this->emit($result);
                return self::FAILURE;
            }
            if (!$localVerified) {
                $result['status'] = 'SAFE_STOP_NOT_LOCAL_DUMMY';
                $this->emit($result);
                return self::FAILURE;
            }
            $tables = [];
            foreach (self::REQUIRED as $table) $tables[$table] = Schema::hasTable($table);
            $result['missing_tables'] = array_keys(array_filter($tables, static fn (bool $present) => !$present));
            if ($result['missing_tables'] !== []) {
                $result['status'] = 'SCHEMA_BLOCKED';
                $this->emit($result);
                return self::SUCCESS;
            }
            $result['company'] = $company;
            $result['requested_action'] = $action;
            $query = DB::table('finance_general_postings')->where('company_code', $company);
            if ($id !== '') {
                $rows = (clone $query)->where('id', $id)->limit(1)->get();
            } else {
                $rows = (clone $query)->where('metadata', 'like', '%ERP_RA_I20%')
                    ->whereIn('source_code', ['ERP11_BIAYA', 'ERP11_TRANSFER'])
                    ->orderByDesc('created_at')->limit($limit)->get();
            }
            $items = [];
            $chain = [];
            foreach ($rows as $gp) {
                $meta = json_decode((string) $gp->metadata, true);
                $identity = is_array($meta) ? (string) ($meta['source_identity'] ?? '') : '';
                if (!preg_match('/^ERP_RA_I20([BCD]):/D', $identity, $match)) {
                    if ($id !== '') $items[] = [
                        'general_posting_id' => (string) $gp->id,
                        'status' => 'OUTSIDE_S02_PURCHASING_SCOPE',
                    ];
                    continue;
                }
                $type = $match[1];
                $item = [
                    'general_posting_id' => (string) $gp->id,
                    'posting_no' => (string) $gp->posting_no,
                    'type' => 'I20'.$type,
                    'company' => (string) $gp->company_code,
                    'gp_status' => (string) $gp->status,
                    'posting_version' => (int) $gp->posting_version,
                    'business_date' => (string) $gp->business_date,
                    'journal_date' => (string) $gp->journal_date,
                    'source_fingerprint_present' => preg_match('/^[a-f0-9]{64}$/iD', (string) $gp->source_fingerprint) === 1,
                ];
                try {
                    $requestId = app(\App\Services\Finance\FinanceF15AHf07Hf01I20DummyEvidenceService::class)
                        ->requestId($gp);
                    $item['request_id'] = $requestId;
                    if ($requestId) $chain[$requestId][$type] = (string) $gp->posting_no;
                } catch (Throwable $e) {
                    $item['request_link_issue'] = $e->getMessage();
                }
                if ((string) $gp->status === 'DRAFT' && (int) $gp->posting_version === 0) {
                    $preflight = app(FinanceF15AHf09LocalPostingPreflightService::class)
                        ->inspect((string) $gp->id, 'post', null);
                    $item['exact_preflight_status'] = $preflight['status'];
                    $item['blockers'] = $preflight['blockers'];
                    $item['classification'] = $preflight['status'] === 'ELIGIBLE_FOR_EXPLICIT_LOCAL_ACTION'
                        ? 'READY_FOR_MANUAL_HTTP_POST_CONFIRMATION'
                        : 'BLOCKED_NO_POST';
                } elseif ((string) $gp->status === 'POSTED' && (int) $gp->posting_version === 1) {
                    $item['ledger'] = $this->ledgerParity($gp);
                    $item['classification'] = $item['ledger']['visible_in_pt_gl']
                        ? 'POSTED_PT_GENERAL_LEDGER_VERIFIED'
                        : 'POSTED_LEDGER_PARITY_BLOCKED';
                    if ($action === 'reverse') {
                        $preflight = app(FinanceF15AHf09LocalPostingPreflightService::class)
                            ->inspect((string) $gp->id, 'reverse', $journalDate);
                        $item['reverse_preflight_status'] = $preflight['status'];
                        $item['reverse_blockers'] = $preflight['blockers'];
                    }
                } else {
                    $item['classification'] = 'INELIGIBLE_STATUS_OR_VERSION';
                }
                $items[] = $item;
            }
            $result['items'] = $items;
            $result['chain_by_request'] = $chain;
            $result['post_order'] = ['I20B_PO_ACCRUAL', 'I20C_TRANSFER', 'I20D_ADVANCE_CLEARING'];
            $result['reverse_order'] = ['I20D_ADVANCE_CLEARING', 'I20C_TRANSFER', 'I20B_PO_ACCRUAL'];
            $result['status'] = $items === [] ? 'NO_I20_GP_FOUND' : 'AUDIT_COMPLETE_REVIEW_ITEMS';
            $result['instructions'] = [
                'S02 command never POSTs/UNPOSTs; submit one row only through existing authorized HTTP Backoffice UI after exact preflight.',
                'If a B/C/D row reports BLOCKED, stop that row; do not bypass prerequisites, signoffs or accounting periods.',
                'After each HTTP POST run S02 again and confirm POSTED_PT_GENERAL_LEDGER_VERIFIED before the next leg.',
                'S02 dummy activation never authorizes production writer or live data.',
            ];
            $this->emit($result);
            return self::SUCCESS;
        } catch (Throwable $e) {
            $result['status'] = 'SAFE_STOP_RUNTIME_EXCEPTION';
            $result['error_class'] = get_class($e);
            $result['error'] = $e->getMessage();
            $this->emit($result);
            return self::FAILURE;
        }
    }

    private function ledgerParity(object $gp): array
    {
        $links = DB::table('finance_pt_general_posting_links')
            ->where('company_code', $gp->company_code)
            ->where('general_posting_id', $gp->id)
            ->where('posting_version', 1)->limit(2)->get();
        $result = ['pt_link_count' => $links->count(), 'visible_in_pt_gl' => false, 'issues' => []];
        if ($links->count() !== 1) {
            $result['issues'][] = 'PT_LINK_NOT_EXACTLY_ONE';
            return $result;
        }
        $link = $links[0];
        $header = DB::table('finance_pt_journal_entries')
            ->where('id', $link->journal_entry_id)
            ->where('company_code', $gp->company_code)->first();
        if (!$header || $header->status !== 'POSTED'
            || $header->reversal_journal_id !== null
            || (string) $header->source_id !== (string) $gp->id
            || (string) $header->source_key !== 'GENERAL:'.(string)$gp->source_key.':V1') {
            $result['issues'][] = 'PT_JOURNAL_MISSING_REVERSED_OR_SOURCE_MISMATCH';
            return $result;
        }
        $rows = DB::table('finance_pt_journal_lines as l')
            ->leftJoin('finance_v11_company_coas as c', function ($join): void {
                $join->on('c.id', '=', 'l.company_coa_id')
                    ->on('c.company_code', '=', 'l.company_code');
            })->where('l.company_code', $gp->company_code)
            ->where('l.journal_entry_id', $header->id)
            ->orderBy('l.line_no')
            ->get(['l.line_no', 'l.debit', 'l.credit', 'l.account_code',
                'c.id as matched_coa_id', 'c.code as matched_coa_code']);
        $debit = 0;
        $credit = 0;
        foreach ($rows as $row) {
            $debit += \App\Services\Finance\PtJournalDraftPlanner::decimalToCents((string)$row->debit);
            $credit += \App\Services\Finance\PtJournalDraftPlanner::decimalToCents((string)$row->credit);
            if (!$row->matched_coa_id || (string)$row->matched_coa_code !== (string)$row->account_code) {
                $result['issues'][] = 'LATEST_COMPANY_COA_JOIN_MISMATCH';
            }
        }
        if ($rows->count() < 2 || $debit <= 0 || $debit !== $credit) {
            $result['issues'][] = 'PT_LINES_UNBALANCED_OR_MISSING';
        }
        if ($debit !== \App\Services\Finance\PtJournalDraftPlanner::decimalToCents((string)$header->total_debit)
            || $credit !== \App\Services\Finance\PtJournalDraftPlanner::decimalToCents((string)$header->total_credit)) {
            $result['issues'][] = 'HEADER_TOTAL_MISMATCH';
        }
        if ($debit !== \App\Services\Finance\PtJournalDraftPlanner::decimalToCents((string)$gp->amount)) {
            $result['issues'][] = 'GENERAL_POSTING_AMOUNT_MISMATCH';
        }
        $result['journal_no'] = (string)$header->journal_no;
        $result['journal_date'] = (string)$header->journal_date;
        $result['outlet_id'] = $header->outlet_id;
        $result['marking'] = (string)$header->marking;
        $result['line_count'] = $rows->count();
        $result['total_debit'] = (string)$header->total_debit;
        $result['total_credit'] = (string)$header->total_credit;
        $result['visible_in_pt_gl'] = $result['issues'] === [];
        return $result;
    }

    private function emit(array $data): void
    {
        $this->line(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
