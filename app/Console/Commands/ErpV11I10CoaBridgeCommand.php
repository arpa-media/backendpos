<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

final class ErpV11I10CoaBridgeCommand extends Command
{
    protected $signature = 'erp-v11:i10-coa-bridge
        {--company= : BKJB|MDMF|APB}
        {--v11-code= : CoA code from I08}
        {--legacy-code= : Existing GL CoA code}
        {--reason= : Approval rationale, min 10 characters}
        {--apply : Write one audited link (dry-run by default)}
        {--verify : Read-only listing and integrity check}';
    protected $description='Preview/approve explicit same-code V11 CoA -> legacy GL crosswalk; never infer account mapping.';

    public function handle():int
    {
        try {
            foreach (['finance_v11_company_coas','finance_chart_of_accounts','finance_v11_i10_coa_gl_bridges'] as $t) {
                if (!Schema::hasTable($t)) throw new \RuntimeException("Missing {$t}; apply I08–I10 migrations.");
            }
            $company=strtoupper(trim((string)$this->option('company')));
            if (!in_array($company,['BKJB','MDMF','APB'],true)) throw new \RuntimeException('--company=BKJB|MDMF|APB is required.');
            if ($this->option('verify')) {
                $rows=DB::table('finance_v11_i10_coa_gl_bridges as b')
                    ->leftJoin('finance_v11_company_coas as v','v.id','=','b.v11_coa_id')
                    ->leftJoin('finance_chart_of_accounts as l','l.id','=','b.legacy_coa_id')
                    ->where('b.company_code',$company)
                    ->get(['b.id','b.is_active','v.code as v11_code','v.name as v11_name','l.code as legacy_code','l.name as legacy_name']);
                $bad=0;
                foreach ($rows as $r) { $mismatch=$r->v11_code!==$r->legacy_code || !$r->v11_code; $bad+=(int)$mismatch; $this->line(($mismatch?'INVALID ':'OK ').$r->v11_code.' -> '.$r->legacy_code.' ('.$r->id.')'); }
                $this->info('Links: '.$rows->count().' invalid: '.$bad);
                return $bad===0?self::SUCCESS:self::FAILURE;
            }
            $vcode=trim((string)$this->option('v11-code'));
            $lcode=trim((string)$this->option('legacy-code'));
            if ($vcode===''||$lcode==='') throw new \RuntimeException('Both --v11-code and --legacy-code are required.');
            if ($vcode!==$lcode) throw new \RuntimeException('Code mismatch blocked: no automatic account reclassification is allowed in I10.');
            $v=DB::table('finance_v11_company_coas')->where('company_code',$company)->where('code',$vcode)
                ->where('is_active',true)->where('is_postable',true)->where('is_header',false)->first();
            $l=DB::table('finance_chart_of_accounts')->where('code',$lcode)->where('is_active',true)->where('is_postable',true)->first();
            if (!$v||!$l) throw new \RuntimeException('CoA missing, inactive, header, or non-postable. Complete I08 import first.');
            $this->line("PT {$company}: V11 {$v->code} {$v->name} -> GL {$l->code} {$l->name}");
            if (mb_strtolower(trim((string)$v->name))!==mb_strtolower(trim((string)$l->name))) {
                $this->warn('Account names differ. Have Finance review the economic meaning before approving.');
            }
            $collision=DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code',$company)
                ->where(function($q)use($v,$l){$q->where('v11_coa_id',$v->id)->orWhere('legacy_coa_id',$l->id);})->first();
            if ($collision && ((string)$collision->v11_coa_id!==(string)$v->id || (string)$collision->legacy_coa_id!==(string)$l->id)) {
                throw new \RuntimeException('Conflicting bridge already approved; do not silently reassign accounts.');
            }
            if (!$this->option('apply')) { $this->info('DRY-RUN: no data changed. Use --apply --reason="..." only after Finance approval.');return self::SUCCESS; }
            $reason=trim((string)$this->option('reason'));
            if (mb_strlen($reason)<10) throw new \RuntimeException('--reason must contain at least 10 characters.');
            DB::transaction(function()use($company,$v,$l,$reason):void{
                $current=DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code',$company)
                    ->where('v11_coa_id',$v->id)->lockForUpdate()->first();
                $other=DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code',$company)
                    ->where('legacy_coa_id',$l->id)->lockForUpdate()->first();
                if ($other && (!$current || $other->id!==$current->id)) throw new \RuntimeException('GL account already linked to another V11 account.');
                if ($current && (string)$current->legacy_coa_id!==(string)$l->id) throw new \RuntimeException('Existing crosswalk cannot be silently changed.');
                if ($current && $current->is_active) { $this->info('UNCHANGED: active bridge already exists.'); return; }
                $id=$current?(string)$current->id:(string)Str::ulid();
                $record=['company_code'=>$company,'v11_coa_id'=>(string)$v->id,'legacy_coa_id'=>(string)$l->id,'is_active'=>true,'approval_reason'=>$reason,'updated_at'=>now()];
                if ($current)DB::table('finance_v11_i10_coa_gl_bridges')->where('id',$id)->update($record);
                else DB::table('finance_v11_i10_coa_gl_bridges')->insert($record+['id'=>$id,'approved_by_user_id'=>null,'created_at'=>now()]);
                DB::table('finance_v11_i10_bridge_audits')->insert(['id'=>(string)Str::ulid(),'bridge_id'=>$id,
                    'action'=>$current?'REACTIVATED':'APPROVED','before_value'=>$current?json_encode((array)$current):null,
                    'after_value'=>json_encode($record),'actor_user_id'=>null,'created_at'=>now()]);
                $this->info('APPROVED: '.$id);
            },3);
            return self::SUCCESS;
        } catch (Throwable $e) { $this->error($e->getMessage());return self::FAILURE; }
    }
}
