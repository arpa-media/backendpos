<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Optional, outlet-specific V11 bank/MDR/fee preferences. Never writes journals. */
final class Fz08BankSettlementRuleService
{
    public const TABLE = 'finance_fz08_settlement_rules';

    public function assertReady(): void
    {
        foreach ([self::TABLE, 'finance_fz08_settlement_bank_evidence', 'finance_v11_company_coas',
            'finance_outlet_company_mappings', 'payment_methods'] as $table) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException("FZ08 membutuhkan {$table}. Jalankan migration FZ08.");
        }
    }

    /** CoA V11 of a bank, not the old legacy chart; explicit selector is restricted to likely bank accounts. */
    public function assertBank(string $company, string $id): object
    {
        $coa = DB::table('finance_v11_company_coas')->where('id', $id)
            ->where('company_code', $company)->where('is_active', true)
            ->where('is_header', false)->where('is_postable', true)
            ->first(['id','code','name','account_type','normal_balance','account_group']);
        if (!$coa || !$this->isBankAccount($coa)) {
            throw new InvalidArgumentException('Pilih akun BANK/KAS V11 yang aktif, detail, ASSET/DEBIT, dan sesuai PT.');
        }
        return $coa;
    }

    private function isBankAccount(object $coa): bool
    {
        return (string)$coa->normal_balance === 'DEBIT'
            && FinanceF02MappingAccountRules::allows('PAYMENT_BANK', (string)$coa->account_type, (string)$coa->name)
            && (bool)preg_match('/BANK|BCA|BRI|BNI|MANDIRI|CIMB|PERMATA|QRIS|KAS|CASH/iu',
                implode(' ', [(string)$coa->code,(string)$coa->name,(string)$coa->account_group]));
    }

    /** Per PT options; no legacy COA, no guessed account ID. */
    public function bankOptions(string $company): array
    {
        $rows = DB::table('finance_v11_company_coas')->where('company_code', $company)
            ->where('is_active', true)->where('is_header', false)->where('is_postable', true)
            ->where('account_type', 'ASSET')->where('normal_balance', 'DEBIT')
            ->orderBy('code')->limit(500)->get(['id','code','name','account_type','normal_balance','account_group']);
        return $rows->filter(fn ($r): bool => $this->isBankAccount($r))
            ->map(fn ($r): array => ['id' => (string)$r->id, 'code' => (string)$r->code,
            'name' => (string)$r->name])->values()->all();
    }

    public function find(string $company,string $outlet,string $payment,string $marking): ?object
    {
        $this->assertReady();
        $rows = DB::table(self::TABLE)->where('company_code', $company)
            ->where('outlet_id', $outlet)->where('payment_method_id', $payment)
            ->where('is_active', true)->whereIn('marking', [$marking,'ALL'])->get();
        return $rows->first(fn ($r) => $r->marking === $marking)
            ?? $rows->first(fn ($r) => $r->marking === 'ALL');
    }

    public function options(array $outlets): array
    {
        $this->assertReady();
        if (!$outlets) return ['outlets'=>[],'payment_methods'=>[],'banks'=>[]];
        $mapped = DB::table('finance_outlet_company_mappings as m')->join('outlets as o','o.id','=','m.outlet_id')
            ->whereIn('m.outlet_id',$outlets)->where('m.is_active',true)->orderBy('o.name')
            ->get(['o.id','o.name','m.company_code']);
        $payments = DB::table('payment_methods')->whereIn('outlet_id',$outlets)
            ->where('is_active',true)->whereNull('deleted_at')->orderBy('name')
            ->get(['id','outlet_id','name','type']);
        $banks = [];
        foreach ($mapped->pluck('company_code')->unique() as $company) {
            if (in_array((string)$company, ['BKJB','MDMF'],true)) $banks[(string)$company] = $this->bankOptions((string)$company);
        }
        return ['outlets'=>$mapped->map(fn ($r)=>(array)$r)->all(),
            'payment_methods'=>$payments->map(fn ($r)=>(array)$r)->all(),'banks'=>$banks];
    }

    public function rows(array $outlets): array
    {
        $this->assertReady();
        return DB::table(self::TABLE.' as r')->join('payment_methods as p','p.id','=','r.payment_method_id')
            ->join('outlets as o','o.id','=','r.outlet_id')
            ->join('finance_v11_company_coas as c','c.id','=','r.bank_coa_id')
            ->whereIn('r.outlet_id',$outlets?:['__none__'])->orderBy('r.company_code')
            ->orderBy('o.name')->orderBy('p.name')->limit(500)
            ->get(['r.*','p.name as payment_name','o.name as outlet_name','c.code as bank_code','c.name as bank_name'])
            ->map(fn ($r)=>(array)$r)->all();
    }

    public function save(array $data,array $outlets,?string $id = null): array
    {
        $this->assertReady();
        $company = (string)$data['company_code']; $outlet = (string)$data['outlet_id'];
        $payment = (string)$data['payment_method_id'];$marking = (string)($data['marking'] ?? 'ALL');
        if (!in_array($company,['BKJB','MDMF'],true) || !in_array($outlet,$outlets,true))
            throw new InvalidArgumentException('PT/outlet di luar cakupan mapping Finance.');
        $mapped = DB::table('finance_outlet_company_mappings')->where('outlet_id',$outlet)
            ->where('is_active',true)->value('company_code');
        if ((string)$mapped !== $company) throw new InvalidArgumentException('PT mapping outlet tidak cocok.');
        $method = DB::table('payment_methods')->where('id',$payment)->where('outlet_id',$outlet)
            ->where('is_active',true)->whereNull('deleted_at')->exists();
        if (!$method) throw new InvalidArgumentException('Payment method tidak aktif pada outlet ini.');
        $this->assertBank($company,(string)$data['bank_coa_id']);
        $same = DB::table(self::TABLE)->where('company_code',$company)->where('outlet_id',$outlet)
            ->where('payment_method_id',$payment)->where('marking',$marking)->first();
        if ($same && (!$id || (string)$same->id !== $id)) throw new InvalidArgumentException('Mapping sudah ada untuk PT/outlet/metode/marking ini. Edit mapping yang ada.');
        if ($id && !DB::table(self::TABLE)->where('id',$id)->whereIn('outlet_id',$outlets)->exists())
            throw new InvalidArgumentException('Mapping tidak ditemukan atau di luar scope.');
        $payload = [
            'company_code'=>$company,'outlet_id'=>$outlet,'payment_method_id'=>$payment,
            'marking'=>$marking,'bank_coa_id'=>(string)$data['bank_coa_id'],
            'settlement_days'=>(int)$data['settlement_days'],
            'mdr_rate'=>$data['mdr_rate'],'mdr_fixed'=>$data['mdr_fixed'],
            'admin_rate'=>$data['admin_rate'],'admin_fixed'=>$data['admin_fixed'],
            'is_active'=>(bool)($data['is_active']??true),'updated_at'=>now(),
        ];
        $key = $id ?: (string)Str::ulid();
        if ($id) DB::table(self::TABLE)->where('id',$id)->update($payload);
        else DB::table(self::TABLE)->insert($payload+['id'=>$key,'created_at'=>now()]);
        return ['id'=>$key,'status'=>'SAVED'];
    }
}
