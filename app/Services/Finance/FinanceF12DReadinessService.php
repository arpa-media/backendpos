<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** F12-D: read-only counts and consumer provenance. Never a ledger balance. */
final class FinanceF12DReadinessService
{
    private const COMPANIES = ['BKJB','MDMF','APB'];

    public function snapshot(): array
    {
        $tables=['finance_general_postings','finance_pt_journal_entries','finance_journal_entries'];
        $missing=array_values(array_filter($tables,fn(string $table):bool=>!Schema::hasTable($table)));
        if ($missing) {
            return ['contract'=>'ERP-FIX-FINANCE-F12-D','mode'=>'READ_ONLY',
                'status'=>'SCHEMA_INCOMPLETE_SAFE_STOP','missing_tables'=>$missing,
                'companies'=>[],'database_writes'=>0,'gl_posted'=>false,
                'single_writer_gate'=>'LOCKED'];
        }

        $gp=DB::table('finance_general_postings')
            ->whereIn('company_code',self::COMPANIES)
            ->select('company_code','status')->selectRaw('COUNT(*) as total')
            ->groupBy('company_code','status')->get();
        $pt=DB::table('finance_pt_journal_entries')
            ->whereIn('company_code',self::COMPANIES)
            ->select('company_code','status')->selectRaw('COUNT(*) as total')
            ->groupBy('company_code','status')->get();
        $legacy=DB::table('finance_journal_entries')
            ->whereIn('company_code',self::COMPANIES)
            ->select('company_code','status')->selectRaw('COUNT(*) as total')
            ->groupBy('company_code','status')->get();

        $companies=[];
        foreach(self::COMPANIES as $code) {
            $row=['company_code'=>$code,'gp_draft'=>0,'gp_posted'=>0,
                'pt_posted_journals'=>0,'legacy_posted_journals'=>0];
            foreach($gp as $item) if((string)$item->company_code===$code) {
                if($item->status==='DRAFT') $row['gp_draft']+=(int)$item->total;
                if($item->status==='POSTED') $row['gp_posted']+=(int)$item->total;
            }
            foreach($pt as $item) if((string)$item->company_code===$code && $item->status==='POSTED')
                $row['pt_posted_journals']+=(int)$item->total;
            foreach($legacy as $item) if((string)$item->company_code===$code && $item->status==='POSTED')
                $row['legacy_posted_journals']+=(int)$item->total;
            $companies[]=$row;
        }
        $hasPtPosted=array_sum(array_column($companies,'pt_posted_journals'))>0;
        return [
            'contract'=>'ERP-FIX-FINANCE-F12-D','mode'=>'READ_ONLY',
            'status'=>$hasPtPosted?'PT_POSTED_EXISTS_REPORT_CUTOVER_BLOCKED':'PT_POSTED_FIXTURE_PENDING',
            'companies'=>$companies,
            'read_scope'=>'ALL_PT','gp_draft_affects_gl'=>false,
            'general_ledger_source'=>'LEGACY_ACTIVE_PT_V11_SHADOW_READONLY',
            'financial_statement_export_source'=>'LEGACY_HISTORICAL_UNCERTIFIED',
            'financial_statement_export_allowed'=>!$hasPtPosted,
            'active_legacy_autopost'=>'BLOCKED_F12D',
            'active_gp_writer'=>'LEGACY_UNCHANGED_EXPLICIT_POST_NOT_CERTIFIED',
            'single_writer_gate'=>'LOCKED','database_writes'=>0,'gl_posted'=>false,
            'note'=>'Hitungan dokumen saja, bukan saldo; draft tidak masuk ledger. Opening balance, reversal, laporan PT dan cutover tetap memerlukan signoff.',
        ];
    }
}
