<?php

namespace App\Services\Backoffice;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class V17ExecutiveHierarchyService
{
    private const CHAMBERS = ['OPERASIONAL','HUMAN_RESOURCE','FINANCE','GENERAL_AFFAIR','PURCHASING','BRAND','EXECUTIVE'];

    private function ready(): void
    {
        foreach (['v17_company_ceos','v17_company_chamber_executives','v17_executive_hierarchy_audits',
            'v17_user_company_memberships','v17_user_company_chambers'] as $table) {
            if (!Schema::hasTable($table)) { throw new \RuntimeException("V17-I03 schema belum tersedia: {$table}"); }
        }
    }

    public function canManage(User $actor): bool
    {
        return $actor->can('user_management.edit') &&
            ($actor->can('admin.access') || $actor->can('v17.executive_hierarchy.manage'));
    }

    private function requireManage(User $actor): void
    {
        if (!$this->canManage($actor)) {
            throw new AccessDeniedHttpException('Pengelolaan hierarki Executive memerlukan user_management.edit dan hak manage hierarki.');
        }
    }

    private function assertCompany(string $companyCode): void
    {
        if (!in_array($companyCode, ['BKJB','MDMF'], true)
            || !DB::table('finance_companies')->where('code',$companyCode)->where('is_active',true)->exists()
            || !DB::table('v17_business_group_companies')->where('company_code',$companyCode)->where('group_code','TKJ')->exists()) {
            throw ValidationException::withMessages(['company_code'=>['Hierarki Chamber V17 hanya untuk PT TKJ BKJB/MDMF yang aktif. APB menggunakan jalur Warehouse.']]);
        }
    }

    public function overview(User $actor): array
    {
        $this->ready();
        if (!$actor->can('user_management.view') ||
            (!$actor->can('admin.access') && !$actor->can('v17.executive_hierarchy.view'))) {
            throw new AccessDeniedHttpException('Akses katalog Executive Hierarchy belum diberikan di Access Matrix.');
        }
        $companies = DB::table('finance_companies as f')
            ->join('v17_business_group_companies as bg', 'bg.company_code','=','f.code')
            ->where('bg.group_code','TKJ')->whereIn('f.code',['BKJB','MDMF'])->where('f.is_active',true)
            ->orderBy('f.code')->get(['f.code','f.name']);
        $chambers = DB::table('v17_chambers')->whereIn('code',self::CHAMBERS)
            ->where('is_active',true)->orderBy('sort_order')->get(['code','name']);
        $ceos = DB::table('v17_company_ceos as c')->leftJoin('users as u','u.id','=','c.user_id')
            ->get(['c.company_code','c.user_id','c.is_active','u.name as user_name']);
        $executives = DB::table('v17_company_chamber_executives as e')
            ->leftJoin('users as u','u.id','=','e.user_id')
            ->get(['e.company_code','e.chamber_code','e.user_id','e.is_active','u.name as user_name']);
        return [
            'contract'=>'v17.i03', 'can_manage'=>$this->canManage($actor),
            'companies'=>$companies, 'chambers'=>$chambers,
            'ceos'=>$ceos, 'executives'=>$executives,
            'notice'=>'Satu CEO aktif per PT dan satu Executive aktif per Chamber/PT. Slot kosong atau assignment kedaluwarsa tidak dapat melakukan approval.',
        ];
    }

    public function eligibleUsers(User $actor, string $companyCode, string $chamberCode, string $search): array
    {
        $this->ready();
        if (!$actor->can('user_management.view') ||
            (!$actor->can('admin.access') && !$actor->can('v17.executive_hierarchy.view'))) {
            throw new AccessDeniedHttpException('Tidak memiliki hak melihat calon Executive.');
        }
        $this->assertCompany($companyCode);
        if (!in_array($chamberCode,self::CHAMBERS,true)) { throw ValidationException::withMessages(['chamber_code'=>['Chamber tidak dikenal.']]); }
        $today=now('Asia/Makassar')->toDateString();
        $search=trim($search);
        if (mb_strlen($search)<2) { return []; }
        return DB::table('v17_user_company_memberships as m')
            ->join('users as u','u.id','=','m.user_id')
            ->join('v17_user_company_chambers as c','c.membership_id','=','m.id')
            ->join('access_roles as r','r.id','=','c.access_role_id')
            ->join('access_levels as l','l.id','=','c.access_level_id')
            ->where('m.company_code',$companyCode)->where('m.is_active',true)->where('c.is_active',true)
            ->where('r.code',$chamberCode)->where('c.chamber_code',$chamberCode)->where('l.code','EXECUTIVE')
            ->where('u.is_active',true)
            ->where(fn($q)=>$q->whereNull('m.effective_from')->orWhereDate('m.effective_from','<=',$today))
            ->where(fn($q)=>$q->whereNull('m.effective_to')->orWhereDate('m.effective_to','>=',$today))
            ->where(fn($q)=>$q->where('u.name','like','%'.$search.'%')
                ->orWhere('u.username','like','%'.$search.'%')
                ->orWhere('u.nisj','like','%'.$search.'%'))
            ->orderBy('u.name')->limit(30)->distinct()->get(['u.id','u.name','u.username','u.nisj'])->all();
    }

    private function eligible(string $userId, string $companyCode, string $chamberCode): bool
    {
        $today=now('Asia/Makassar')->toDateString();
        return DB::table('v17_user_company_memberships as m')
            ->join('users as u','u.id','=','m.user_id')
            ->join('v17_user_company_chambers as c','c.membership_id','=','m.id')
            ->join('access_roles as r','r.id','=','c.access_role_id')
            ->join('access_levels as l','l.id','=','c.access_level_id')
            ->where('m.user_id',$userId)->where('m.company_code',$companyCode)
            ->where('m.is_active',true)->where('c.is_active',true)->where('u.is_active',true)
            ->where('c.chamber_code',$chamberCode)->where('r.code',$chamberCode)->where('l.code','EXECUTIVE')
            ->where(fn($q)=>$q->whereNull('m.effective_from')->orWhereDate('m.effective_from','<=',$today))
            ->where(fn($q)=>$q->whereNull('m.effective_to')->orWhereDate('m.effective_to','>=',$today))
            ->exists();
    }

    public function assign(User $actor, string $companyCode, ?string $chamberCode, ?string $userId): array
    {
        $this->ready(); $this->requireManage($actor); $this->assertCompany($companyCode);
        if ($chamberCode !== null && !in_array($chamberCode,self::CHAMBERS,true)) {
            throw ValidationException::withMessages(['chamber_code'=>['Chamber tidak dikenal.']]);
        }
        return DB::transaction(function () use ($actor,$companyCode,$chamberCode,$userId): array {
            // Serializes concurrent CEO/Chamber role assignments within the same PT.
            DB::table('finance_companies')->where('code',$companyCode)->lockForUpdate()->first();
            if ($userId !== null && !$this->eligible($userId, $companyCode, $chamberCode ?? 'EXECUTIVE')) {
                throw ValidationException::withMessages(['user_id'=>['User harus punya membership PT aktif, role Chamber cocok dan level EXECUTIVE. CEO harus ditugaskan pada Chamber EXECUTIVE.']]);
            }
            $table=$chamberCode===null?'v17_company_ceos':'v17_company_chamber_executives';
            $where=['company_code'=>$companyCode];
            if ($chamberCode!==null) { $where['chamber_code']=$chamberCode; }
            $old=DB::table($table)->where($where)->lockForUpdate()->first();
            $before=$old?['user_id'=>$old->user_id,'is_active'=>(bool)$old->is_active]:null;
            $after=['user_id'=>$userId,'is_active'=>$userId!==null];
            if ($before!==$after) {
                $now=now();
                if ($old) {
                    DB::table($table)->where($where)->update($after+['assigned_by_user_id'=>$actor->id,'updated_at'=>$now]);
                } else {
                    $payload=$where+$after+['assigned_by_user_id'=>$actor->id,'created_at'=>$now,'updated_at'=>$now];
                    if ($chamberCode!==null) { $payload['id']=(string)Str::ulid(); }
                    DB::table($table)->insert($payload);
                }
                DB::table('v17_executive_hierarchy_audits')->insert([
                    'id'=>(string)Str::ulid(),'company_code'=>$companyCode,
                    'position_type'=>$chamberCode===null?'CEO':'CHAMBER','chamber_code'=>$chamberCode,
                    'actor_user_id'=>$actor->id,'old_user_id'=>$before['user_id']??null,'new_user_id'=>$userId,
                    'before_state'=>json_encode($before),'after_state'=>json_encode($after),'created_at'=>$now,
                ]);
            }
            return ['company_code'=>$companyCode,'chamber_code'=>$chamberCode,
                'position_type'=>$chamberCode===null?'CEO':'CHAMBER','state'=>$after,'changed'=>$before!==$after];
        },3);
    }
}
