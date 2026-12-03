<?php

namespace App\Console\Commands;

use App\Services\Finance\ErpBoSimplifyS02Hf05RepostEvidence;
use App\Services\Finance\FinanceF03Hf02JournalReferenceAdapter;
use App\Services\Finance\FinanceF15ALocalGpWriterService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** READ ONLY: no POST, UNPOST, migration, permission grant or cutover. */
final class ErpBoSimplifyS02Hf05RepostAuditCommand extends Command
{
    protected $signature = 'erp-bo:s02-hf05-repost-audit
        {--company=BKJB : BKJB or MDMF}
        {--posting= : Exact 26-char GP ULID}
        {--json : JSON output}';

    protected $description = 'Read-only V1 reversal proof, V2 repost preflight and effective PT GL verification.';

    public function handle(): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        $id = strtoupper(trim((string) $this->option('posting')));
        if (!in_array($company, ['BKJB', 'MDMF'], true)
            || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $id)) {
            $this->line(json_encode(['contract'=>'ERP-BO-SIMPLIFY-S02-HF05',
                'status'=>'INVALID_FILTER', 'database_writes'=>0], JSON_PRETTY_PRINT));
            return self::FAILURE;
        }
        $output = [
            'contract'=>'ERP-BO-SIMPLIFY-S02-HF05', 'mode'=>'READ_ONLY_PT_V2_REPOST_AUDIT',
            'company'=>$company, 'posting_id'=>$id,
            'database_writes'=>0, 'gl_posted_by_this_command'=>false,
            'legacy_coa_used'=>false, 'production_writer_armed'=>false,
            'runtime_http_verified'=>false,
        ];
        try {
            $lane = app(FinanceF15ALocalGpWriterService::class)->laneStatus();
            $output['runtime_guard'] = array_intersect_key($lane, array_flip([
                'enabled','environment_is_local','database_is_local_pos_jaya',
                'mysql_loopback','i20_dummy_enabled','production_writer_switched',
            ]));
            if (($lane['enabled'] ?? false) !== true
                || ($lane['i20_dummy_enabled'] ?? false) !== true) {
                $output['status'] = 'LOCAL_DUMMY_LANE_INACTIVE';
                return $this->emit($output);
            }
            foreach (['finance_general_postings','finance_pt_general_posting_links',
                'finance_pt_journal_entries','finance_pt_journal_lines'] as $tableName) {
                if (!Schema::hasTable($tableName)) {
                    $output['status'] = 'REQUIRED_TABLE_MISSING';
                    $output['missing_table'] = $tableName;
                    return $this->emit($output);
                }
            }
            $gp = DB::table('finance_general_postings')->where('id',$id)
                ->where('company_code',$company)->first();
            if (!$gp) {
                $output['status'] = 'GP_NOT_FOUND';
                return $this->emit($output);
            }
            $meta = json_decode((string) $gp->metadata, true);
            $identity = (string) ($meta['source_identity'] ?? '');
            if (!preg_match('/^ERP_RA_I20(B:PO_ACCRUAL|C:PREPAYMENT_TRANSFER|D:ADVANCE_CLEARING):[0-9A-HJKMNP-TV-Z]{26}$/D', $identity)) {
                $output['status'] = 'NOT_I20_DUMMY_GP';
                return $this->emit($output);
            }
            $output['posting_no'] = (string) $gp->posting_no;
            $output['gp_status'] = (string) $gp->status;
            $output['posting_version'] = (int) $gp->posting_version;
            $output['source_identity'] = $identity;
            $links = DB::table('finance_pt_general_posting_links as l')
                ->leftJoin('finance_pt_journal_entries as j', function ($join): void {
                    $join->on('j.id','=','l.journal_entry_id')
                        ->on('j.company_code','=','l.company_code');
                })->where('l.company_code',$company)
                ->where('l.general_posting_id',$id)
                ->orderBy('l.posting_version')
                ->get(['l.posting_version','l.source_key','l.journal_entry_id',
                    'j.status as journal_status','j.reversal_journal_id','j.snapshot_sha256']);
            $output['history'] = $links->map(static fn ($l) => [
                'version'=>(int)$l->posting_version,
                'pt_journal_id'=>(string)$l->journal_entry_id,
                'journal_status'=>(string)$l->journal_status,
                'reversed'=>!empty($l->reversal_journal_id),
            ])->all();
            $identityProof = app(FinanceF03Hf02JournalReferenceAdapter::class)->inspect($company,$id);
            $output['lineage_issues'] = $identityProof['issues'] ?? [];

            if ((string)$gp->status === 'DRAFT' && (int)$gp->posting_version === 1) {
                try {
                    $output['v1_reversal_evidence'] = app(ErpBoSimplifyS02Hf05RepostEvidence::class)
                        ->inspect($gp, $identityProof);
                    $preflight = app(FinanceF15ALocalGpWriterService::class)->preflight($id,'post');
                    $output['preflight'] = [
                        'status'=>$preflight['status'] ?? 'UNKNOWN',
                        'blockers'=>$preflight['blockers'] ?? [],
                    ];
                    $output['status'] = ($preflight['status'] ?? '') === 'ELIGIBLE_FOR_EXPLICIT_LOCAL_ACTION'
                        ? 'V2_ELIGIBLE_FOR_MANUAL_HTTP_POST' : 'V2_BLOCKED_NO_POST';
                } catch (Throwable $e) {
                    $output['status'] = 'V2_BLOCKED_NO_POST';
                    $output['reason'] = $e->getMessage();
                }
            } elseif ((string)$gp->status === 'POSTED' && (int)$gp->posting_version === 2) {
                $v1 = $links->firstWhere('posting_version',1);
                $v2 = $links->firstWhere('posting_version',2);
                $active = DB::table('finance_pt_journal_entries')->where('company_code',$company)
                    ->where('source_type','GENERAL')->where('source_id',$id)
                    ->where('status','POSTED')->whereNull('reversal_journal_id')->count();
                $okay = $links->count() === 2 && $v1 && $v2
                    && !empty($v1->reversal_journal_id)
                    && empty($v2->reversal_journal_id)
                    && (string)$v2->journal_status === 'POSTED' && $active === 1
                    && ($identityProof['issues'] ?? []) === [];
                $output['active_pt_journal_count'] = $active;
                $output['status'] = $okay ? 'POSTED_V2_PT_LEDGER_VERIFIED' : 'V2_GL_PARITY_REVIEW_REQUIRED';
            } elseif ((string)$gp->status === 'DRAFT' && (int)$gp->posting_version === 2) {
                $output['status'] = 'V2_REVERSED_V3_NOT_SUPPORTED';
            } else {
                $output['status'] = 'NOT_V2_REPOST_CANDIDATE';
            }
        } catch (Throwable $e) {
            $output['status'] = 'AUDIT_ERROR_SAFE_STOP';
            $output['reason'] = $e->getMessage();
        }
        return $this->emit($output);
    }

    private function emit(array $data): int
    {
        $this->line(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return self::SUCCESS;
    }
}
