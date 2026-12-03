<?php

namespace App\Services\Backoffice;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * I02 assignments are separate from global UserAccessAssignment/Spatie pivots.
 * They are not effective backend authorizations until I03/I04 guards are deployed.
 */
final class V17ChamberAccessService
{
    private const CODES = ['OPERASIONAL','HUMAN_RESOURCE','FINANCE','GENERAL_AFFAIR','PURCHASING','BRAND','EXECUTIVE'];

    private function assertReady(): void
    {
        foreach (['v17_business_group_companies','v17_user_company_memberships',
            'v17_user_company_chambers','v17_company_chamber_assignment_audits'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new \RuntimeException("V17-I02 schema belum siap: {$table}. Jalankan migrate.");
            }
        }
    }

    private function assertManage(User $actor): void
    {
        if (!$actor->can('user_management.edit') ||
            (!$actor->can('admin.access') && !$actor->can('v17.chamber_assignment.update'))) {
            throw new AccessDeniedHttpException('Penugasan lintas PT memerlukan user_management.edit dan izin admin/V17 assignment.');
        }
    }

    public function catalog(User $actor): array
    {
        $this->assertReady();
        $companies = DB::table('finance_companies as f')
            ->join('v17_business_group_companies as bgc','bgc.company_code','=','f.code')
            ->whereIn('f.code',['BKJB','MDMF','APB'])->where('f.is_active',true)
            ->orderBy('f.code')->get(['f.code','f.name','bgc.group_code']);
        $chambers = DB::table('v17_chambers')->where('is_active',true)
            ->orderBy('sort_order')->get(['code','name','sort_order']);
        $roles = DB::table('access_roles')->whereIn('code',self::CODES)->where('is_active',true)
            ->get(['id','code','name','spatie_role_name']);
        $levels = DB::table('access_levels')->where('is_active',true)
            ->get(['id','code','name']);
        // Explicit owner mapping by legacy portal; REPORT stays shared until I07.
        $portalOwners = [
            'OPERASIONAL'=>['sales','pos','spv','inventory','stock-inventory','operational','warehouse'],
            'HUMAN_RESOURCE'=>['human-resource'],
            'FINANCE'=>['finance','bank'],
            'GENERAL_AFFAIR'=>['general-affair','general_affair'],
            'PURCHASING'=>['purchasing'],
            'BRAND'=>['brand','customer'],
            'EXECUTIVE'=>['executive','owner-overview','owner'],
        ];
        $matrixMenus = DB::table('access_menus as am')
            ->join('access_portals as ap','ap.id','=','am.portal_id')
            ->where('am.is_active',true)->where('ap.is_active',true)
            ->orderBy('ap.sort_order')->orderBy('am.sort_order')
            ->get(['am.id','am.code','am.name','am.path','am.permission_view',
                'am.permission_create','am.permission_update','am.permission_delete','ap.code as portal_code']);
        $groups = [];
        foreach ($portalOwners as $chamber => $portals) {
            $groups[] = [
                'chamber_code'=>$chamber,
                'menus'=>$matrixMenus->filter(fn($menu)=>in_array($menu->portal_code,$portals,true))->values()->all(),
            ];
        }
        $mapped = array_merge(...array_values($portalOwners));
        $groups[] = [
            'chamber_code'=>'SHARED_LEGACY',
            'menus'=>$matrixMenus->reject(fn($menu)=>in_array($menu->portal_code,$mapped,true))->values()->all(),
        ];
        return [
            'contract'=>'v17.i02','assignment_is_authorization'=>false,
            'can_manage'=>$actor->can('user_management.edit') && ($actor->can('admin.access') || $actor->can('v17.chamber_assignment.update')),
            'companies'=>$companies,'chambers'=>$chambers,'roles'=>$roles,'levels'=>$levels,
            'matrix_groups'=>$groups,
            'note'=>'Access Matrix effective rights remain per access role + level. I02 company membership does not grant module/approval access.',
        ];
    }

    public function searchUsers(User $actor,string $query): array
    {
        $this->assertReady();
        $search = trim($query);
        return User::query()
            ->where(function($builder) use ($search): void {
                $builder->where('name','like','%'.$search.'%')
                    ->orWhere('username','like','%'.$search.'%')
                    ->orWhere('nisj','like','%'.$search.'%');
            })->orderBy('name')->limit(25)
            ->get(['id','name','username','nisj'])->all();
    }

    public function userCompanies(User $actor,User $subject): array
    {
        $this->assertReady();
        $membershipRows = DB::table('v17_user_company_memberships')
            ->where('user_id',$subject->id)->orderBy('company_code')->get();
        $assignments = DB::table('v17_user_company_chambers as uc')
            ->join('v17_chambers as c','c.code','=','uc.chamber_code')
            ->leftJoin('access_levels as l','l.id','=','uc.access_level_id')
            ->whereIn('uc.membership_id',$membershipRows->pluck('id')->all())
            ->orderBy('c.sort_order')
            ->get(['uc.membership_id','uc.chamber_code as code','uc.is_active','l.code as access_level_code']);
        return ['user'=>['id'=>$subject->id,'name'=>$subject->name,'username'=>$subject->username],
            'companies'=>$membershipRows->map(fn($row)=>[
                'company_code'=>$row->company_code,'is_active'=>(bool)$row->is_active,
                'effective_from'=>$row->effective_from,'effective_to'=>$row->effective_to,
                'chambers'=>$assignments->where('membership_id',$row->id)->map(fn($c)=>[
                    'code'=>$c->code,'is_active'=>(bool)$c->is_active,
                    'access_level_code'=>$c->access_level_code,
                ])->values()->all(),
            ])->values()->all()];
    }

    public function saveCompany(User $actor,User $subject,string $companyCode,array $payload): array
    {
        $this->assertReady();
        $this->assertManage($actor);
        $roleCode = strtoupper((string)($subject->accessAssignment?->role?->code ?? ''));
        if ($roleCode === '') {
            $subject->loadMissing('accessAssignment.role');
            $roleCode = strtoupper((string)($subject->accessAssignment?->role?->code ?? ''));
        }
        if (in_array($roleCode,['STAKEHOLDER','OBSERVER','CASHIER','SQUAD_DEFAULT'],true)
            || $subject->hasAnyRole(['stakeholder','observer','cashier'])) {
            throw ValidationException::withMessages(['user_id'=>['Role khusus/POS dikecualikan dari migrasi assignment V17.']]);
        }
        $company = DB::table('finance_companies as f')
            ->join('v17_business_group_companies as b','b.company_code','=','f.code')
            ->where('f.code',$companyCode)->where('f.is_active',true)
            ->first(['f.code','b.group_code']);
        if (!$company || !in_array($companyCode,['BKJB','MDMF','APB'],true)) {
            throw ValidationException::withMessages(['company_code'=>['PT tidak aktif atau belum terdaftar pada V17.']]);
        }
        $chamberEntries = collect($payload['chambers'])->keyBy('code');
        if ($company->group_code === 'WAREHOUSE' && $chamberEntries->isNotEmpty()) {
            throw ValidationException::withMessages(['chambers'=>['Warehouse APB tidak memakai Chamber TKJ.']]);
        }
        if ($company->group_code === 'TKJ' && $chamberEntries->contains(fn($chamber)=>!in_array($chamber['code'],self::CODES,true))) {
            throw ValidationException::withMessages(['chambers'=>['Kode Chamber TKJ tidak valid.']]);
        }
        $roles = DB::table('access_roles')->whereIn('code',self::CODES)->where('is_active',true)->pluck('id','code');
        $levelCodes = $chamberEntries->pluck('access_level_code')->filter()->unique()->values()->all();
        $levelIds = DB::table('access_levels')->whereIn('code',$levelCodes)->where('is_active',true)->pluck('id','code');
        foreach ($chamberEntries as $code=>$row) {
            if (!$roles->has($code)) {
                throw ValidationException::withMessages(['chambers'=>["Access Role {$code} tidak tersedia/aktif."]]);
            }
            if (!empty($row['access_level_code']) && !$levelIds->has($row['access_level_code'])) {
                throw ValidationException::withMessages(['chambers'=>['Access Level tidak ditemukan/aktif.']]);
            }
        }
        // Date ordering must still be checked when effective_from is missing.
        $from = $payload['effective_from'] ?? null;
        $to = $payload['effective_to'] ?? null;
        if ($from && $to && $from > $to) {
            throw ValidationException::withMessages(['effective_to'=>['Tanggal akhir harus >= tanggal mulai.']]);
        }
        return DB::transaction(function() use ($actor,$subject,$companyCode,$payload,$chamberEntries,$roles,$levelIds) {
            // Serialize concurrent edits for the same user before checking the unique membership.
            DB::table('users')->where('id', $subject->id)->lockForUpdate()->value('id');
            $existing = DB::table('v17_user_company_memberships')
                ->where('user_id',$subject->id)->where('company_code',$companyCode)
                ->lockForUpdate()->first();
            $before = $this->readSnapshot($existing);
            $now = now();
            $membershipId = $existing?->id ?? (string)Str::ulid();
            $values = [
                'is_active'=>(bool)$payload['is_active'],
                'effective_from'=>$payload['effective_from'] ?? null,
                'effective_to'=>$payload['effective_to'] ?? null,
                'assigned_by_user_id'=>$actor->id,
                'updated_at'=>$now,
            ];
            if ($existing) {
                DB::table('v17_user_company_memberships')->where('id',$membershipId)->update($values);
            } else {
                DB::table('v17_user_company_memberships')->insert($values+[
                    'id'=>$membershipId,'user_id'=>$subject->id,'company_code'=>$companyCode,'created_at'=>$now,
                ]);
            }
            $existingChambers = DB::table('v17_user_company_chambers')
                ->where('membership_id',$membershipId)->get()->keyBy('chamber_code');
            foreach ($existingChambers as $code=>$row) {
                if (!$chamberEntries->has($code) && $row->is_active) {
                    DB::table('v17_user_company_chambers')->where('id',$row->id)->update(['is_active'=>false,'updated_at'=>$now]);
                }
            }
            foreach ($chamberEntries as $code=>$row) {
                $values = [
                    'access_role_id'=>$roles->get($code),
                    'access_level_id'=>!empty($row['access_level_code']) ? $levelIds->get($row['access_level_code']) : null,
                    'is_active'=>true,'updated_at'=>$now,
                ];
                $previous = $existingChambers->get($code);
                if ($previous) {
                    DB::table('v17_user_company_chambers')->where('id',$previous->id)->update($values);
                } else {
                    DB::table('v17_user_company_chambers')->insert($values+[
                        'id'=>(string)Str::ulid(),'membership_id'=>$membershipId,
                        'chamber_code'=>$code,'created_at'=>$now,
                    ]);
                }
            }
            $after = $this->readSnapshot(DB::table('v17_user_company_memberships')->where('id',$membershipId)->first());
            if (json_encode($before) !== json_encode($after)) {
                DB::table('v17_company_chamber_assignment_audits')->insert([
                    'id'=>(string)Str::ulid(),'actor_user_id'=>$actor->id,
                    'target_user_id'=>$subject->id,'company_code'=>$companyCode,
                    'before_state'=>json_encode($before),'after_state'=>json_encode($after),'created_at'=>$now,
                ]);
            }
            return ['company_code'=>$companyCode,'state'=>$after,'changed'=>json_encode($before)!==json_encode($after),
                'global_access_unchanged'=>true];
        },3);
    }

    private function readSnapshot(?object $membership): ?array
    {
        if (!$membership) return null;
        return [
            'company_code'=>$membership->company_code,'is_active'=>(bool)$membership->is_active,
            'effective_from'=>$membership->effective_from,'effective_to'=>$membership->effective_to,
            'chambers'=>DB::table('v17_user_company_chambers as c')
                ->leftJoin('access_roles as r','r.id','=','c.access_role_id')
                ->leftJoin('access_levels as l','l.id','=','c.access_level_id')
                ->where('c.membership_id',$membership->id)->orderBy('c.chamber_code')
                ->get(['c.chamber_code','c.is_active','r.code as role_code','l.code as level_code'])
                ->map(fn($c)=>['code'=>$c->chamber_code,'is_active'=>(bool)$c->is_active,
                    'role_code'=>$c->role_code,'level_code'=>$c->level_code])->all(),
        ];
    }
}
