<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Services\ErpRaV1\I12I13FinanceAuthority;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** FZ02: additive V11-only create; never inserts legacy CoA, GP or GL. */
final class FinanceFz02CoaCreateService
{
    private const MASTER = 'finance_v11_company_coas';
    private const BATCH = 'finance_v11_coa_import_batches';
    private const AUDIT = 'finance_fz02_coa_create_events';
    private const TYPES = ['ASSET','LIABILITY','EQUITY','REVENUE','COGS','EXPENSE','OTHER_INCOME','OTHER_EXPENSE','TAX'];

    public function __construct(private readonly I12I13FinanceAuthority $rights) {}

    public function options(Request $request, string $company): array
    {
        $this->rights->actor($request, false);
        $this->assertReady();
        $this->assertCompanyScope($request, $company);
        $parents = DB::table(self::MASTER)->where('company_code', $company)
            ->where('is_active',true)->where('is_header',true)
            ->orderBy('code')->get(['id','code','name','account_type','level_no']);
        return [
            'company_code' => $company, 'account_types' => self::TYPES,
            'normal_balances' => ['DEBIT','CREDIT'],
            'parents' => $parents->all(), 'parent_count' => $parents->count(),
            'writer' => 'FINANCE_V11_COMPANY_COAS_ONLY', 'database_writes' => 0,
        ];
    }

    public function create(Request $request, array $input): array
    {
        $actor = $this->rights->actor($request, false);
        $this->assertCanCreate($actor);
        $this->assertReady();
        $company = (string) $input['company_code'];
        $this->assertCompanyScope($request, $company);
        $code = strtoupper(trim((string) $input['code']));
        $name = trim((string) $input['name']);
        $type = (string) $input['account_type'];
        $header = (bool) ($input['is_header'] ?? false);
        $normal = $header ? null : ($input['normal_balance'] ?? null);
        $parentId = trim((string) ($input['parent_account_id'] ?? '')) ?: null;
        if (!$header && !in_array($normal, ['DEBIT','CREDIT'], true)) {
            throw ValidationException::withMessages(['normal_balance'=>['Akun transaksi wajib Debit/Kredit.']]);
        }
        if (!in_array($type,self::TYPES,true)) {
            throw ValidationException::withMessages(['account_type'=>['Kategori akun tidak didukung.']]);
        }

        return DB::transaction(function () use ($company,$code,$name,$type,$normal,$header,$parentId,$actor): array {
            // Serialize FZ02 requests per PT; unique(company_code,code/source_row)
            // remains the final database-level concurrency guard.
            $pt = DB::table('finance_companies')->where('code',$company)
                ->where('is_active',true)->lockForUpdate()->first(['code']);
            if (!$pt) throw ValidationException::withMessages(['company_code'=>['Perusahaan tidak aktif.']]);
            if (DB::table(self::MASTER)->where('company_code',$company)->where('code',$code)->exists()) {
                throw ValidationException::withMessages(['code'=>['Kode CoA sudah dipakai pada PT ini.']]);
            }

            $parent = null;
            if ($parentId !== null) {
                $parent = DB::table(self::MASTER)->where('id',$parentId)->where('company_code',$company)
                    ->where('is_active',true)->where('is_header',true)->lockForUpdate()->first();
                if (!$parent) throw ValidationException::withMessages(['parent_account_id'=>['Parent CoA wajib header aktif pada PT yang sama.']]);
                if ((string) $parent->account_type !== $type) {
                    throw ValidationException::withMessages(['account_type'=>['Kategori wajib sama dengan induk akun.']]);
                }
            }
            $level = $parent ? ((int) $parent->level_no + 1) : 1;
            if ($level > 9) throw ValidationException::withMessages(['parent_account_id'=>['Hierarki CoA maksimal 9 tingkat.']]);
            $maxSource = (int) DB::table(self::MASTER)->where('company_code',$company)->max('source_row');
            if ($maxSource >= 4294967294) throw ValidationException::withMessages(['source_row'=>['Nomor sumber CoA PT sudah penuh.']]);
            $sourceRow = $maxSource + 1;

            $id = (string) Str::ulid();
            $batchId = (string) Str::ulid();
            $actorId = (string) $actor->getKey();
            $sha = hash('sha256', 'ERP-FZ02-COA-CREATE:'.$company.':'.$code.':'.$id);
            $now = now();
            DB::table(self::BATCH)->insert([
                'id'=>$batchId,'company_code'=>$company,'workbook_sha256'=>$sha,
                'resolution_sha256'=>null,'name_policy'=>'FZ02_MANUAL',
                'operator'=>$actorId,'account_count'=>1,'status'=>'COMMITTED',
                'created_at'=>$now,'updated_at'=>$now,
            ]);
            $master = [
                'id'=>$id,'company_code'=>$company,'code'=>$code,'name'=>$name,
                'account_type'=>$type,'normal_balance'=>$normal,'parent_account_id'=>$parentId,
                'level_no'=>$level,'is_header'=>$header,'is_postable'=>!$header,'is_active'=>true,
                'account_group'=>$parent->account_group ?? null,
                'sub_group'=>$parent->sub_group ?? null,
                'cash_flow_category'=>$parent->cash_flow_category ?? null,
                'detail_account'=>$header ? null : $name,
                'section'=>$parent->section ?? null,
                'source_row'=>$sourceRow,'workbook_sha256'=>$sha,'import_batch_id'=>$batchId,
                'created_at'=>$now,'updated_at'=>$now,
            ];
            DB::table(self::MASTER)->insert($master);
            DB::table(self::AUDIT)->insert([
                'id'=>(string) Str::ulid(), 'company_code'=>$company,
                'company_coa_id'=>$id,'actor_user_id'=>$actorId,
                'account_code'=>$code,'parent_account_id'=>$parentId,
                'payload_snapshot'=>json_encode($master, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
                'created_at'=>$now,
            ]);
            return ['status'=>'CREATED','company_code'=>$company,'id'=>$id,'code'=>$code,
                'name'=>$name,'is_header'=>$header,'is_postable'=>!$header,
                'audit_event'=>true,'database_writes'=>3,'gl_posted'=>false];
        }, 3);
    }

    private function assertReady(): void
    {
        foreach (['finance_companies',self::MASTER,self::BATCH,self::AUDIT] as $table) {
            if (!Schema::hasTable($table)) {
                throw ValidationException::withMessages(['setup'=>['FZ02 belum siap: tabel '.$table.' tidak tersedia. Jalankan migration.']]);
            }
        }
    }

    /** Existing Access Matrix CoA CREATE, independently from UPDATE; no role bypass. */
    private function assertCanCreate(\App\Models\User $actor): void
    {
        if (!$actor->hasPermissionTo('finance.coa.create', 'web')) abort(403, 'Izin Spatie Add CoA diperlukan.');
        $assigned = DB::table('user_access_assignments')->where('user_id', $actor->getKey())
            ->limit(2)->get(['access_role_id','access_level_id']);
        if ($assigned->count() !== 1) abort(403, 'Penugasan Access Matrix tidak tunggal.');
        $level = $assigned->first()->access_level_id;
        $role = (string) $assigned->first()->access_role_id;
        $menu = DB::table('access_menus as m')->join('access_portals as p','p.id','=','m.portal_id')
            ->where('p.code','finance')->where('p.is_active',true)
            ->where('m.code','finance-chart-of-accounts')->where('m.is_active',true)
            ->where('m.permission_create','finance.coa.create')->first(['m.id']);
        if (!$menu) abort(403, 'Menu Add CoA belum terdaftar pada Access Matrix.');
        $grants = DB::table('access_role_menu_permissions')->where('access_role_id',$role)
            ->where('menu_id',$menu->id)->where(function ($q) use ($level): void {
                $q->whereNull('access_level_id');
                if ($level !== null) $q->orWhere('access_level_id',$level);
            })->limit(4)->get(['access_level_id','can_view','can_create']);
        if ($grants->count() >= 4) abort(403, 'Grant Add CoA tidak valid.');
        $exact = $level === null ? collect() : $grants->filter(fn ($row) => (string) $row->access_level_id === (string) $level);
        if ($exact->count() > 1) abort(403, 'Duplikasi grant Add CoA.');
        $fallback = $grants->filter(fn ($row) => $row->access_level_id === null);
        $grant = $exact->count() === 1 ? $exact->first() : ($fallback->count() === 1 ? $fallback->first() : null);
        if (!$grant || !$grant->can_view || !$grant->can_create) abort(403, 'Izin Create CoA ditolak Access Matrix.');
    }

    private function assertCompanyScope(Request $request, string $company): void
    {
        if (!in_array($company,['BKJB','MDMF','APB'],true)
            || !DB::table('finance_companies')->where('code',$company)->where('is_active',true)->exists()) {
            throw ValidationException::withMessages(['company_code'=>['PT tidak aktif/valid.']]);
        }
        $scope = BackofficeOutletScope::resolve($request,FinanceOutletFilter::FILTER_ALL,false);
        $corporate = (bool) $request->attributes->get('outlet_scope_can_adjust',false)
            && !OutletScope::isLocked($request);
        if ($corporate) return;
        $outletIds = array_values(array_filter(array_map('strval',$scope['outlet_ids'] ?? [])));
        if (!$outletIds || !Schema::hasTable('finance_outlet_company_mappings')
            || !DB::table('finance_outlet_company_mappings')->where('company_code',$company)
                ->where('is_active',true)->whereIn('outlet_id',$outletIds)->exists()) {
            abort(403,'PT di luar scope Access Matrix pengguna.');
        }
    }
}
