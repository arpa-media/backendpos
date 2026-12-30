<?php

namespace App\Services\HumanResource;

use App\Services\UserManagementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class HrRegionService
{
    public const TABLE = 'hr_regions';
    public const MENU = 'hr-master-region';
    public const PATH = '/human-resource/data-master/wilayah';
    public const UNASSIGNED = 'Belum Ditentukan';
    public const PERMISSIONS = [
        'permission_view'=>'hr.region.view',
        'permission_create'=>'hr.region.create',
        'permission_update'=>'hr.region.update',
        'permission_delete'=>'hr.region.delete',
    ];

    public static function nameKey(string $name): string
    {
        return mb_strtolower(trim($name), 'UTF-8');
    }

    public function ready(): bool
    {
        return Schema::hasTable(self::TABLE) && Schema::hasColumns(self::TABLE, ['id','name','name_key','is_active','created_at','updated_at'])
            && Schema::hasColumn('outlets','region_id');
    }

    /** Matrix is authoritative for the new menu; stale direct Spatie grants
     * cannot override a revoked or absent exact role/level menu row. */
    public function authorize(Request $request, string $action): void
    {
        $access=app(UserManagementService::class)->buildSessionAccess($request->user(),null,true);
        $matches=collect($access['menus']??[])->filter(fn($m)=>($m['code']??null)===self::MENU
            && ($m['path']??null)===self::PATH && ($m['portal_code']??null)==='human-resource');
        $menu=$matches->first();
        $flag=['view'=>'can_view','create'=>'can_create','update'=>'can_edit','delete'=>'can_delete'][$action]??null;
        abort_unless($matches->count()===1 && $flag && ($menu['can_view']??false)===true
            && ($menu[$flag]??false)===true,403,'Akses Data Wilayah tidak diizinkan oleh Access Matrix.');
    }

    /** Minimal lookup for existing Outlet form, not permission to edit regions. */
    public function authorizeLookup(Request $request): void
    {
        $access=app(UserManagementService::class)->buildSessionAccess($request->user(),null,true);
        foreach($access['menus']??[] as $menu){
            if (($menu['portal_code']??null)!=='human-resource') continue;
            if (($menu['code']??null)===self::MENU && ($menu['path']??null)===self::PATH && ($menu['can_view']??false)) return;
            if (($menu['code']??null)==='hr-master-outlet' && ($menu['path']??null)==='/human-resource/data-master/outlet'
                && (($menu['can_view']??false)||($menu['can_create']??false)||($menu['can_edit']??false))) return;
        }
        abort(403,'Akses lookup Wilayah memerlukan akses Data Outlet atau Data Wilayah.');
    }

    public function authorizeDashboard(Request $request): void
    {
        $access = app(UserManagementService::class)->buildSessionAccess($request->user());
        $menu = collect($access['menus'] ?? [])->first(fn($m) =>
            ($m['code'] ?? null) === 'hr-dashboard'
            && ($m['path'] ?? null) === '/portal/human-resource/dashboard'
            && ($m['portal_code'] ?? null) === 'human-resource');
        abort_unless((bool)($menu['can_view'] ?? false), 403, 'Akses Dashboard HR tidak diizinkan oleh Access Matrix.');
    }

    public function scopedOutletIds(Request $request): array
    {
        // Reuse the existing HR authorization resolver; never accept client IDs.
        $mode=(string)$request->attributes->get('outlet_scope_mode','NONE');
        if(!in_array($mode,['ONE','ALL'],true) || !Schema::hasTable('outlets')) return [];
        $ids=app(HrAttendanceBackofficeScopeService::class)->allowedOutletIds($request);
        if($mode==='ONE' && count($ids)!==1) return [];
        return $ids;
    }

    public function lookup(): array
    {
        if (!$this->ready()) return [];
        return DB::table(self::TABLE)->where('is_active',true)->orderBy('name')->get(['id','name'])
            ->map(fn($r)=>['id'=>(string)$r->id,'name'=>(string)$r->name])->all();
    }

    public function list(Request $request, string $search=''): array
    {
        $ids=$this->scopedOutletIds($request);
        $counts=DB::table('outlets')->whereIn('id',$ids)->whereNotNull('region_id')
            ->groupBy('region_id')->selectRaw('region_id, COUNT(*) as total')->pluck('total','region_id');
        return DB::table(self::TABLE)->when($search!=='',fn($q)=>$q->where('name_key','like','%'.self::nameKey($search).'%'))
            ->orderBy('name')->orderBy('id')->get()->map(fn($r)=>[
                'id'=>(string)$r->id,'name'=>(string)$r->name,'is_active'=>(bool)$r->is_active,
                'outlet_count'=>(int)($counts[$r->id]??0),
            ])->values()->all();
    }

    private function cleanName(mixed $value): array
    {
        if(!is_string($value)) throw ValidationException::withMessages(['name'=>'Nama wilayah wajib diisi.']);
        $name=trim($value);
        $key=self::nameKey($name);
        if($name==='' || mb_strlen($name)>120 || mb_strlen($key)>120 || $key===self::nameKey(self::UNASSIGNED))
            throw ValidationException::withMessages(['name'=>'Nama wilayah tidak valid (maksimal 120 karakter; Belum Ditentukan adalah label sistem).']);
        return [$name,$key];
    }

    public function save(array $payload, ?string $id=null): array
    {
        [$name,$key]=$this->cleanName($payload['name']??null);
        try {
            return DB::transaction(function()use($name,$key,$payload,$id):array{
                $row=$id===null?null:DB::table(self::TABLE)->where('id',$id)->lockForUpdate()->first();
                if($id!==null && (!$row || (string)$row->id!==$id)) abort(404,'Wilayah tidak ditemukan.');
                if(DB::table(self::TABLE)->where('name_key',$key)->when($id!==null,fn($q)=>$q->where('id','<>',$id))->exists())
                    throw ValidationException::withMessages(['name'=>'Nama wilayah sudah digunakan.']);
                $newId=$id??(string)Str::ulid();
                $active=array_key_exists('is_active',$payload)?(bool)$payload['is_active']:(bool)($row->is_active??true);
                // Deactivation is the separate DELETE permission. UPDATE may
                // rename or reactivate but may not deactivate via PUT.
                if(!$active && ($row->is_active??true)) throw ValidationException::withMessages(['is_active'=>'Gunakan aksi Nonaktifkan untuk menonaktifkan wilayah.']);
                $values=['name'=>$name,'name_key'=>$key,'is_active'=>$active,'updated_at'=>now()];
                if($row) DB::table(self::TABLE)->where('id',$newId)->update($values);
                else DB::table(self::TABLE)->insert($values+['id'=>$newId,'created_at'=>now()]);
                return ['id'=>$newId,'name'=>$name,'is_active'=>$active];
            },3);
        } catch (\Illuminate\Database\QueryException $e) {
            // Unique key is the race-safe authority. Other SQL failures are
            // not disguised as validation errors.
            if(DB::table(self::TABLE)->where('name_key',$key)->when($id!==null,fn($q)=>$q->where('id','<>',$id))->exists())
                throw ValidationException::withMessages(['name'=>'Nama wilayah sudah digunakan.']);
            throw $e;
        }
    }

    public function deactivate(string $id): array
    {
        return DB::transaction(function()use($id):array{
            $row=DB::table(self::TABLE)->where('id',$id)->lockForUpdate()->first();
            if(!$row || (string)$row->id!==$id) abort(404,'Wilayah tidak ditemukan.');
            if($row->is_active) DB::table(self::TABLE)->where('id',$id)->update(['is_active'=>false,'updated_at'=>now()]);
            return ['id'=>$id,'name'=>(string)$row->name,'is_active'=>false];
        },3);
    }

    /** Invoked by the region-only middleware inside the scoped write transaction.
     * An inactive current assignment may be retained, never assigned anew. */
    public function validateOutletAssignment(string $regionId, ?string $existingOutletId): ?string
    {
        if(!$this->ready()) return 'Master Wilayah belum dimigrasikan.';
        $region=DB::table(self::TABLE)->where('id',$regionId)->lockForUpdate()->first(['id','is_active']);
        if(!$region || (string)$region->id!==$regionId) return 'Wilayah tidak ditemukan.';
        if($region->is_active) return null;
        $existing=$existingOutletId===null?null:DB::table('outlets')->where('id',$existingOutletId)->lockForUpdate()->value('region_id');
        return (string)$existing===$regionId?null:'Wilayah nonaktif tidak dapat digunakan untuk penempatan baru.';
    }

    /** No N+1: one join for explicitly supplied outlet IDs only. */
    public function labelsForOutletIds(array $ids): array
    {
        if(!$this->ready()||$ids===[]) return [];
        return DB::table('outlets as o')->leftJoin(self::TABLE.' as r','r.id','=','o.region_id')
            ->whereIn('o.id',$ids)->get(['o.id as outlet_id','r.id as region_id','r.name as region_name','r.is_active as region_is_active'])
            ->mapWithKeys(fn($r)=>[(string)$r->outlet_id=>[
                'region_id'=>$r->region_id===null?null:(string)$r->region_id,
                'region_name'=>$r->region_name===null?null:(string)$r->region_name,
                'region_is_active'=>$r->region_id===null?null:(bool)$r->region_is_active,
            ]])->all();
    }

    public function dashboard(Request $request): array
    {
        $ids=$this->scopedOutletIds($request);
        $totals=['outlet'=>0,'warehouse'=>0,'headquarter'=>0,'total'=>0];
        $groups=[];
        if($ids!==[]){
            $labels=$this->labelsForOutletIds($ids);
            foreach(DB::table('outlets')->whereIn('id',$ids)->get(['id','type']) as $o){
                $type=strtolower((string)($o->type??'outlet'));
                if(!in_array($type,['outlet','warehouse','headquarter'],true))continue;
                $label=$labels[(string)$o->id]??[];
                $rid=$label['region_id']??null;
                $key=$rid??'__unassigned__';
                $groups[$key]??=['region_id'=>$rid,'name'=>$label['region_name']??self::UNASSIGNED,
                    'is_active'=>$label['region_is_active']??null,'outlet'=>0,'warehouse'=>0,'headquarter'=>0,'total'=>0];
                $groups[$key][$type]++;$groups[$key]['total']++;$totals[$type]++;$totals['total']++;
            }
        }
        $rows=array_values($groups);
        usort($rows,fn($a,$b)=>($a['region_id']===null)<=>($b['region_id']===null) ?: strcasecmp($a['name'],$b['name']));
        return ['schema_ready'=>$this->ready(),'totals'=>$totals,'items'=>$rows];
    }

    /** Recruitment retains the string region filter/export contract, with the
     * same canonical labels, including inactive assigned regions. */
    public function recruitmentReferences(Request $request, array $rowLabels): array
    {
        $ids=$this->scopedOutletIds($request);
        $labels=$this->labelsForOutletIds($ids);
        $names=$rowLabels;
        foreach($ids as $id)$names[]=$labels[$id]['region_name']??self::UNASSIGNED;
        if($request->attributes->get('outlet_scope_mode')==='ALL'){
            foreach($this->lookup() as $region)$names[]=$region['name'];
        }
        return collect($names)->filter()->unique(fn($name)=>self::nameKey((string)$name))->sort(SORT_NATURAL|SORT_FLAG_CASE)->values()->all();
    }
}
