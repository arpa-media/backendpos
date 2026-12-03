<?php

declare(strict_types=1);

namespace App\Services\ErpPdFixV1;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Read-only, company-scoped direct CoA picklist. All writes remain in HF04. */
final class ErpPdFlowV2I12Hf04Hf02CoaOptionsService
{
    public const CONTRACT = 'ERP-PD-FLOW-V2-I12-HF04-HF02';

    public function __construct(private readonly ErpPdFlowV2I12Hf04CrossCodeApprovalService $approvals) {}

    public function list(Request $request,string $company,string $id,string $role,string $side,
        string $search='',?string $accountType=null):array
    {
        if (!in_array($role,['AP_PO','PO_COST_OR_ASSET','BANK_CASH'],true)
            || !in_array($side,['V11','LEGACY'],true)) {
            throw new InvalidArgumentException('Role / sumber CoA tidak valid.');
        }
        $search=trim($search);
        if (mb_strlen($search)>80) throw new InvalidArgumentException('Cari CoA maksimal 80 karakter.');
        $types=match($role) {
            'AP_PO'=>['LIABILITY'],
            'BANK_CASH'=>['ASSET'],
            default=>['ASSET','EXPENSE','OTHER_EXPENSE'],
        };
        if ($accountType!==null && !in_array($accountType,$types,true)) {
            throw new InvalidArgumentException('Tipe akun tidak sesuai jenis mapping.');
        }

        // Same I25/Matrix/Sanctum/account state/token scope used by write endpoints.
        $overview=$this->approvals->listing($request,$company,$id);
        $query=$side==='V11'
            ?DB::table('finance_v11_company_coas')->where('company_code',$company)
                ->where('is_header',false)
            :DB::table('finance_chart_of_accounts');
        $query->where('is_active',true)->where('is_postable',true)
            ->whereIn('account_type',$accountType?[$accountType]:$types);

        if ($role==='BANK_CASH' && $side==='LEGACY') {
            // Exactly the legacy GL account from this request's released-bank treasury.
            $disbursements=DB::table('pur_v2_disbursements')
                ->where('company_code',$company)->where('request_id',$id)->limit(2)->get();
            if ($disbursements->count()!==1 || !$disbursements->first()?->funding_treasury_account_id) {
                throw new InvalidArgumentException('Bank Treasury awal belum unik/terhubung.');
            }
            $treasury=DB::table('finance_treasury_accounts')
                ->where('id',$disbursements->first()->funding_treasury_account_id)
                ->where('company_code',$company)->where('is_active',true)->where('account_type','BANK')
                ->first(['finance_coa_id']);
            if (!$treasury) throw new InvalidArgumentException('Rekening Treasury BANK tidak ditemukan.');
            $query->where('id',$treasury->finance_coa_id);
        }
        if ($role==='BANK_CASH' && $side==='V11') {
            $query->where(static function($q):void {
                foreach (['bank','bca','bri','bni','mandiri','cimb','permat','danamon','ocbc','maybank','btn'] as $keyword) {
                    $q->orWhere('name','like','%'.$keyword.'%');
                }
            })->where('name','not like','%ayat silang%')
                ->where('name','not like','%clearing%')
                ->where('name','not like','%transit%');
        }
        if ($search!=='') {
            $query->where(static function($q) use($search):void {
                $escaped=addcslashes($search,'%_\\');
                $q->where('code','like','%'.$escaped.'%')->orWhere('name','like','%'.$escaped.'%');
            });
        }
        $rows=$query->orderBy('code')->limit(61)->get(['id','code','name','account_type']);
        return ['contract'=>self::CONTRACT,'mode'=>'DIRECT_COA_READ_ONLY','company_code'=>$company,
            'request_id'=>$id,'role'=>$role,'side'=>$side,'search'=>$search,
            'items'=>$rows->take(60)->map(static function($row):array {
                return ['id'=>(string)$row->id,'code'=>(string)$row->code,
                    'name'=>preg_replace('/\d{7,}/u','[nomor disamarkan]',(string)$row->name),
                    'account_type'=>(string)$row->account_type];
            })->values()->all(),'has_more'=>$rows->count()>60,
            'v11_imported_postable'=>(int)$overview['v11_imported_postable'],
            'i10_bridge_writes'=>0,'database_writes'=>0,'gp_drafts_created'=>0,'gl_writes'=>0,
            'note'=>'Daftar langsung master CoA. Pemilihan bukan persetujuan akuntansi; endpoint propose HF04 memvalidasi ulang.' ];
    }
}
