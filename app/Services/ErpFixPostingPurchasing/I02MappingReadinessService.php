<?php

declare(strict_types=1);

namespace App\Services\ErpFixPostingPurchasing;

use App\Services\ErpRaV1\I12I13R02UniversalTemplateService;
use App\Services\ErpRaV1\I18CTreasuryBankService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * I02: read-only readiness of the existing SINGLE /finance/mapping-coa store.
 * Reuses real R02 resolver and I18-C treasury identity gate. Never modifies
 * template, GP, GL, master, permission, or business source records.
 */
final class I02MappingReadinessService
{
    public const CONTRACT = 'ERP-FIX-POSTING-PURCHASING-I02';
    public const COMPANIES = ['BKJB', 'MDMF'];
    private const CATEGORIES = ['PURCHASE','ASSET','SERVICE','TRANSPORT_ACCOMMODATION','RESEARCH_TRAINING'];
    private const PROCESSES = [
        'PURCHASE_ORDER' => [
            'required' => [
                'AP_PO' => ['LIABILITY'],
                'PO_PREPAYMENT' => ['ASSET'],
                'PO_COST_OR_ASSET' => ['ASSET','EXPENSE','OTHER_EXPENSE','COGS'],
            ],
            'conditional' => [
                'PUR_TAX_INPUT' => ['ASSET','TAX'],
                'PUR_TAX_WITHHELD' => ['LIABILITY','TAX'],
                'PUR_DISCOUNT' => ['EXPENSE','OTHER_EXPENSE','REVENUE','OTHER_INCOME','ASSET'],
            ],
            'bank_role' => 'BANK_CASH',
        ],
        'REIMBURSE' => [
            'required' => [
                'RB_AP' => ['LIABILITY'],
                'RB_EXPENSE' => ['ASSET','EXPENSE','OTHER_EXPENSE','COGS'],
            ],
            'conditional' => [
                'RB_TAX' => ['ASSET','LIABILITY','TAX'],
                'RB_DISCOUNT' => ['EXPENSE','OTHER_EXPENSE','REVENUE'],
            ],
            'bank_role' => 'RB_BANK',
        ],
    ];
    private const REQUIRED_TABLES = [
        'finance_companies','finance_v11_company_coas','finance_v11_i10_coa_gl_bridges',
        'finance_chart_of_accounts','finance_pd_v2_policy_b_maps',
        'finance_treasury_accounts','finance_general_postings','finance_outlet_company_mappings',
        'outlets','payment_methods','outlet_payment_method',
        'pur_v2_requests','finance_v11_i14_events',
    ];

    public function __construct(
        private readonly I12I13R02UniversalTemplateService $templates,
        private readonly I18CTreasuryBankService $treasury,
    ) {}

    public function inspect(string $selected = 'ALL'): array
    {
        $companies = $selected === 'ALL' ? self::COMPANIES : [$selected];
        $missing = array_values(array_filter(self::REQUIRED_TABLES,
            static fn(string $table):bool=>!Schema::hasTable($table)));
        $report = [
            'contract'=>self::CONTRACT,'mode'=>'READ_ONLY','database_writes'=>0,
            'scope'=>'PURCHASING_V2_MAPPING','database'=>(string)DB::connection()->getDatabaseName(),
            'environment'=>(string)app()->environment(),
            'companies'=>[],'required_tables_missing'=>$missing,
            'mapping_gaps'=>[],'warnings'=>[],
            'gl_posted'=>false,'gp_drafts_created'=>0,
        ];
        if (DB::getDriverName()!=='mysql' || $missing) {
            $report['status']='SAFE_STOP_SCHEMA';
            if (DB::getDriverName()!=='mysql') $report['warnings'][]='MYSQL_MARIADB_ONLY';
            return $report;
        }
        foreach ($companies as $company) {
            $report['companies'][$company] = $this->companyAudit($company,$report);
        }
        $report['gap_count']=count($report['mapping_gaps']);
        $report['warning_count']=count($report['warnings']);
        $report['status'] = $report['gap_count'] ? 'NEEDS_MAPPING' : 'MAPPING_READY_FOR_I03';
        $report['next_step'] = $report['gap_count']
            ? 'Lengkapi akun di /finance/mapping-coa dan rekening pada Treasury Bank Management; rerun I02.'
            : 'Mapping dan bank inti siap; I03 hook PO/Fund Released masih perlu UAT terpisah.';
        return $report;
    }

    /** Internal arrays are returned by reference only; no write query. */
    private function companyAudit(string $company,array &$report): array
    {
        $active = DB::table('finance_companies')->where('code',$company)->where('is_active',true)->exists();
        $summary = [
            'company_code'=>$company,'active'=>$active,
            'canonical_active_postable'=>DB::table('finance_v11_company_coas')
                ->where('company_code',$company)->where('is_active',true)
                ->where('is_header',false)->where('is_postable',true)->count(),
            'template_active'=>DB::table('finance_pd_v2_policy_b_maps')
                ->where('company_code',$company)->where('is_active',true)->count(),
            'invalid_active_template_rows'=>0,
            'process_categories'=>[],'active_bank_count'=>0,'bank_ready_count'=>0,'bank_accounts'=>[],
        ];
        if (!$active) {
            $this->gap($report,$company,'COMPANY','ALL','COMPANY','PT_NOT_ACTIVE');
            return $summary;
        }

        $invalid=DB::table('finance_pd_v2_policy_b_maps as m')
            ->leftJoin('finance_v11_company_coas as c',static function ($join):void {
                $join->on('c.id','=','m.v11_coa_id')->on('c.company_code','=','m.company_code');
            })->where('m.company_code',$company)->where('m.is_active',true)
            ->where(static function ($query):void {
                $query->whereNull('c.id')->orWhere('c.is_active',false)
                    ->orWhere('c.is_postable',false)->orWhere('c.is_header',true);
            })->count();
        $summary['invalid_active_template_rows']=$invalid;
        if ($invalid>0) $this->gap($report,$company,'MAPPING','ALL','MASTER',
            'INVALID_ACTIVE_TEMPLATE_ROWS_'.$invalid);

        foreach (self::PROCESSES as $process=>$spec) {
            foreach (self::CATEGORIES as $category) {
                $item = ['required_ready'=>0,'required_total'=>count($spec['required']),
                    'conditional_unmapped'=>[],'roles'=>[]];
                try {
                    $resolved = $this->templates->resolveForPostingSystem($company,$process,$category);
                    $roles = $resolved['resolved_roles'];
                } catch (Throwable $error) {
                    $this->gap($report,$company,$process,$category,'TEMPLATE','RESOLVER_ERROR_'.class_basename($error));
                    $summary['process_categories'][$process][$category]=$item;
                    continue;
                }
                foreach ($spec['required'] as $role=>$types) {
                    $id = (string)($roles[$role]['company_coa_id']??'');
                    $state = $this->accountState($company,$id,$types);
                    $item['roles'][$role]=$state;
                    if ($state['status']==='READY') $item['required_ready']++;
                    else $this->gap($report,$company,$process,$category,$role,$state['status']);
                }
                foreach ($spec['conditional'] as $role=>$types) {
                    $id=(string)($roles[$role]['company_coa_id']??'');
                    if ($id==='') { $item['conditional_unmapped'][]=$role; continue; }
                    $state=$this->accountState($company,$id,$types);
                    if ($state['status']!=='READY') {
                        $this->gap($report,$company,$process,$category,$role,$state['status']);
                    }
                }
                if ($process==='PURCHASE_ORDER'
                    && ($item['roles']['AP_PO']['coa_id']??null)!==null
                    && ($item['roles']['AP_PO']['coa_id']??null)===($item['roles']['PO_COST_OR_ASSET']['coa_id']??null)) {
                    $this->gap($report,$company,$process,$category,'AP_PO','AP_AND_COST_SAME_ACCOUNT');
                }
                $summary['process_categories'][$process][$category]=$item;
            }
        }

        $banks=DB::table('finance_treasury_accounts')->where('company_code',$company)
            ->where('account_type','BANK')->where('is_active',true)
            ->orderBy('code')->limit(151)->get(['id','code']);
        $summary['active_bank_count']=$banks->count();
        if ($banks->count()===0) $this->gap($report,$company,'TREASURY','ALL','BANK','NO_ACTIVE_TREASURY_BANK');
        if ($banks->count()>150) $this->gap($report,$company,'TREASURY','ALL','BANK','TOO_MANY_BANKS_FOR_ONE_AUDIT');
        foreach ($banks->take(150) as $bank) {
            $row=['treasury_account_id'=>(string)$bank->id,'code'=>(string)$bank->code,
                'status'=>'NEEDS_MAPPING','canonical_coa_id'=>null];
            try {
                $canonical=$this->treasury->assertReady($company,(string)$bank->id);
                $row['canonical_coa_id']=(string)$canonical['v11_coa_id'];
                $row['status']='READY';
                $summary['bank_ready_count']++;
                // The I20B/C/D services use this canonical BANK, regardless of
                // the generic bank template. Warn when optional template drifts.
                foreach (self::PROCESSES as $process=>$spec) {
                    try {
                        $template=$this->templates->resolveForPostingSystem(
                            $company,$process,'PURCHASE',(string)$bank->id);
                        $id=(string)($template['resolved_roles'][$spec['bank_role']]['company_coa_id']??'');
                        if ($id==='') {
                            $report['warnings'][]=['company_code'=>$company,'treasury_code'=>(string)$bank->code,
                                'process'=>$process,'issue'=>'BANK_TEMPLATE_UNMAPPED_CANONICAL_STILL_REQUIRED'];
                        }
                        if ($id!=='' && $id!==$row['canonical_coa_id']) {
                            $report['warnings'][]=['company_code'=>$company,'treasury_code'=>(string)$bank->code,
                                'process'=>$process,'issue'=>'BANK_TEMPLATE_DIFFERENT_FROM_CANONICAL'];
                        }
                    } catch (Throwable $error) {
                        $report['warnings'][]=['company_code'=>$company,'treasury_code'=>(string)$bank->code,
                            'process'=>$process,'issue'=>'BANK_TEMPLATE_RESOLVE_ERROR'];
                    }
                }
            } catch (Throwable $error) {
                $this->gap($report,$company,'TREASURY','ALL',(string)$bank->code,
                    'BANK_IDENTITY_OR_BRIDGE_NOT_READY');
            }
            $summary['bank_accounts'][]=$row;
        }
        $summary['request_count_v2']=DB::table('pur_v2_requests')->where('company_code',$company)
            ->whereIn('mode',['PENGAJUAN','REIMBURSE'])->count();
        $summary['v11_i14_events']=DB::table('finance_v11_i14_events')
            ->where('company_code',$company)->count();
        return $summary;
    }

    private function accountState(string $company,string $coaId,array $allowed): array
    {
        if ($coaId==='') return ['status'=>'UNMAPPED','coa_id'=>null];
        $coa=DB::table('finance_v11_company_coas')->where('id',$coaId)
            ->where('company_code',$company)->first(['id','code','account_type',
                'normal_balance','is_active','is_header','is_postable']);
        if (!$coa || !$coa->is_active || $coa->is_header || !$coa->is_postable
            || !in_array((string)$coa->account_type,$allowed,true)
            || trim((string)$coa->normal_balance)==='') {
            return ['status'=>'INVALID_PT_COA_OR_TYPE','coa_id'=>$coaId];
        }
        $links=DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code',$company)
            ->where('v11_coa_id',$coaId)->where('is_active',true)
            ->limit(2)->get(['legacy_coa_id']);
        if ($links->count()!==1) return ['status'=>'BRIDGE_MISSING_OR_AMBIGUOUS',
            'coa_id'=>$coaId,'coa_code'=>(string)$coa->code];
        $legacy=DB::table('finance_chart_of_accounts')->where('id',$links->first()->legacy_coa_id)
            ->where('is_active',true)->where('is_postable',true)
            ->where('is_header',false)->exists();
        return ['status'=>$legacy?'READY':'LEGACY_GL_TARGET_NOT_POSTABLE',
            'coa_id'=>$coaId,'coa_code'=>(string)$coa->code];
    }

    private function gap(array &$report,string $company,string $process,string $category,
        string $role,string $reason): void
    {
        $report['mapping_gaps'][]=['company_code'=>$company,'process_code'=>$process,
            'category_code'=>$category,'role'=>$role,'reason'=>$reason];
    }
}
