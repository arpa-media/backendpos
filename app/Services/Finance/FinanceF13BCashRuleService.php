<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Explicit V11 account classification. Never seeded by account name or code. */
final class FinanceF13BCashRuleService
{
    public const SECTIONS=['OPERATING','INVESTING','FINANCING','NON_CASH'];
    public const COMPANIES=['BKJB','MDMF','APB'];

    public function assertReady(): void
    {
        foreach(['finance_f13_cash_flow_rules','finance_f13_cash_flow_rule_audits'] as $table)
            if(!Schema::hasTable($table)) throw new InvalidArgumentException('Migration F13-B belum terpasang.');
    }

    public function list(string $company,string $query=''): array
    {
        $this->assertReady();
        if(!in_array($company,self::COMPANIES,true)) throw new InvalidArgumentException('PT tidak valid.');
        $rows=DB::table('finance_v11_company_coas as c')
            ->leftJoin('finance_f13_cash_flow_rules as r',function($join):void {
                $join->on('r.company_code','=','c.company_code')->on('r.company_coa_id','=','c.id');
            })->where('c.company_code',$company)->where('c.is_active',true)
            ->where('c.is_postable',true)->where('c.is_header',false)
            ->when(trim($query)!=='',fn($q)=>$q->where(function($search)use($query):void {
                $like='%'.mb_strtolower(trim($query)).'%';
                $search->whereRaw('LOWER(c.code) LIKE ?',[$like])
                    ->orWhereRaw('LOWER(c.name) LIKE ?',[$like]);
            }))->orderBy('c.code')->limit(1000)
            ->get(['c.id as account_id','c.code','c.name','c.account_type','c.normal_balance',
                'r.id as rule_id','r.is_cash_account','r.cash_flow_section']);
        $items=$rows->map(fn($r)=>[
            'account_id'=>(string)$r->account_id,'code'=>(string)$r->code,
            'name'=>(string)$r->name,'account_type'=>(string)$r->account_type,
            'normal_balance'=>(string)$r->normal_balance,'configured'=>$r->rule_id!==null,
            'is_cash_account'=>(bool)$r->is_cash_account,
            'cash_flow_section'=>$r->cash_flow_section?(string)$r->cash_flow_section:null,
        ])->all();
        return ['company_code'=>$company,'items'=>$items,'count'=>count($items),
            'configured_count'=>count(array_filter($items,fn($r)=>$r['configured'])),
            'sections'=>self::SECTIONS,'read_scope'=>'ALL_PT','database_writes'=>0];
    }

    public function save(string $company,string $coaId,array $input,?string $actorId): array
    {
        $this->assertReady();
        if(!in_array($company,self::COMPANIES,true)) throw new InvalidArgumentException('PT tidak valid.');
        $cash=(bool)($input['is_cash_account']??false);
        $section=$cash?null:strtoupper(trim((string)($input['cash_flow_section']??'')));
        if(!$cash&&!in_array($section,self::SECTIONS,true)) {
            throw new InvalidArgumentException('Akun lawan wajib memiliki kategori arus kas.');
        }
        return DB::transaction(function()use($company,$coaId,$cash,$section,$actorId):array {
            $coa=DB::table('finance_v11_company_coas')->where('id',$coaId)
                ->where('company_code',$company)->where('is_active',true)
                ->where('is_postable',true)->where('is_header',false)
                ->first(['id','account_type','normal_balance']);
            if(!$coa) throw new InvalidArgumentException('CoA V11 aktif/transaksi pada PT tidak ditemukan.');
            if($cash && ((string)$coa->account_type!=='ASSET' || (string)$coa->normal_balance!=='DEBIT')) {
                throw new InvalidArgumentException('Akun Kas/Bank harus bertipe ASSET dan saldo normal DEBIT.');
            }
            $rule=DB::table('finance_f13_cash_flow_rules')
                ->where('company_code',$company)->where('company_coa_id',$coaId)
                ->lockForUpdate()->first();
            $before=$rule?['is_cash_account'=>(bool)$rule->is_cash_account,
                'cash_flow_section'=>$rule->cash_flow_section]:null;
            $after=['is_cash_account'=>$cash,'cash_flow_section'=>$section];
            if($before===$after) return ['status'=>'UNCHANGED','company_code'=>$company,'coa_id'=>$coaId];
            $id=$rule?(string)$rule->id:(string)Str::ulid();
            $write=$after+['updated_by_user_id'=>$actorId,'updated_at'=>now()];
            if($rule) DB::table('finance_f13_cash_flow_rules')->where('id',$id)->update($write);
            else DB::table('finance_f13_cash_flow_rules')->insert($write+[
                'id'=>$id,'company_code'=>$company,'company_coa_id'=>$coaId,'created_at'=>now()]);
            DB::table('finance_f13_cash_flow_rule_audits')->insert([
                'id'=>(string)Str::ulid(),'rule_id'=>$id,
                'before_value'=>$before===null?null:json_encode($before,JSON_THROW_ON_ERROR),
                'after_value'=>json_encode($after,JSON_THROW_ON_ERROR),
                'actor_user_id'=>$actorId,'created_at'=>now(),
            ]);
            return ['status'=>'SAVED','company_code'=>$company,'coa_id'=>$coaId,
                'classification'=>$after,'ledger_writes'=>0,'gl_posted'=>false];
        },3);
    }
}
