<?php

declare(strict_types=1);
namespace App\Services\PurchasingV2;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

/** ERP V4 I01-HF01: EXECUTIVE/<level> -> exact PRv2 source chamber. No grants. */
final class FundRequestV2V4I01Hf01Scope
{
    private const DEPARTMENTS = [
        'OPERASIONAL' => ['OPERASIONAL','OPERATIONAL','OPERATIONS'],
        'HUMAN_RESOURCE' => ['HR','HRD','HUMAN_RESOURCE','HUMAN_RESOURCES'],
        'GENERAL_AFFAIR' => ['GENERAL_AFFAIR','GA'],
        'FINANCE' => ['FINANCE'],
        'PURCHASING' => ['PURCHASING','PURCHASING_PROCUREMENT','FNB_PURCHASING','FNB_PURCHASING_PROCUREMENT','FNB_PURCHASING_AND_PROCUREMENT'],
        'BRAND' => ['BRAND'],
        'EXECUTIVE' => ['EXECUTIVE'],
        'WAREHOUSE' => ['WAREHOUSE','GUDANG'],
    ];
    private static function norm(string $value): string
    {
        return trim((string) preg_replace('/[^A-Z0-9]+/', '_', strtoupper(trim($value))), '_');
    }
    public static function matches(string $role, string $level, string $origin): bool
    {
        return self::norm($role) === 'EXECUTIVE'
            && in_array(self::norm($level), self::DEPARTMENTS[self::norm($origin)] ?? [], true);
    }
    /** @return array{role:string,level:string} */
    public function identity(User $actor): array
    {
        $row = DB::table('user_access_assignments as a')
            ->join('access_roles as r', 'r.id','=','a.access_role_id')
            ->join('access_levels as l', 'l.id','=','a.access_level_id')
            ->where('a.user_id', $actor->getKey())
            ->where('r.is_active', true)->where('l.is_active',true)
            ->first(['r.code as role_code','l.code as level_code']);
        return ['role'=>(string)($row?->role_code ?? ''), 'level'=>(string)($row?->level_code ?? '')];
    }
    /** @return Collection<int,object> */
    public function pairs(User $actor): Collection
    {
        if (!$actor->is_active) return collect();
        $identity = $this->identity($actor);
        if (self::norm($identity['role']) !== 'EXECUTIVE') return collect();
        $today = now('Asia/Makassar')->toDateString();
        $rows = DB::table('v17_user_company_memberships as m')
            ->join('finance_companies as fc','fc.code','=','m.company_code')
            ->join('v17_user_company_chambers as c','c.membership_id','=','m.id')
            ->join('access_roles as r','r.id','=','c.access_role_id')
            ->where('m.user_id',$actor->getKey())
            ->where('m.is_active',true)->where('fc.is_active',true)
            ->where('c.is_active',true)->where('r.is_active',true)
            ->whereIn('m.company_code',['BKJB','MDMF','APB'])
            ->whereColumn('r.code','c.chamber_code')
            ->where(static fn($q) => $q->whereNull('m.effective_from')->orWhereDate('m.effective_from','<=',$today))
            ->where(static fn($q) => $q->whereNull('m.effective_to')->orWhereDate('m.effective_to','>=',$today))
            ->distinct()->get(['m.company_code','c.chamber_code']);
        $result = collect();
        foreach ($rows as $row) {
            foreach (array_keys(self::DEPARTMENTS) as $origin) {
                if (!self::matches($identity['role'],$identity['level'],$origin)) continue;
                if ($origin === 'WAREHOUSE' && $row->company_code !== 'APB') continue;
                if ($row->chamber_code !== $origin && $row->chamber_code !== 'EXECUTIVE') continue;
                $result->push((object)['company_code'=>$row->company_code,'chamber_code'=>$origin]);
            }
        }
        // WAREHOUSE is APB-only and is not a V17 TKJ chamber FK entry.
        // An active APB company membership is the warehouse scope anchor.
        if (self::matches($identity['role'], $identity['level'], 'WAREHOUSE')) {
            $apb = DB::table('v17_user_company_memberships as m')
                ->join('finance_companies as fc','fc.code','=','m.company_code')
                ->where('m.user_id',$actor->getKey())->where('m.company_code','APB')
                ->where('m.is_active',true)->where('fc.is_active',true)
                ->where(static fn($q) => $q->whereNull('m.effective_from')->orWhereDate('m.effective_from','<=',$today))
                ->where(static fn($q) => $q->whereNull('m.effective_to')->orWhereDate('m.effective_to','>=',$today))
                ->exists();
            if ($apb) $result->push((object)['company_code'=>'APB','chamber_code'=>'WAREHOUSE']);
        }
        return $result->unique(static fn($p) => $p->company_code.':'.$p->chamber_code)->values();
    }
}
