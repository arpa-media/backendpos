<?php

namespace App\Services\Finance;

use App\Support\Finance\FinanceScopeResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final class FinanceGeneralPostingService
{
    private const RESERVED_SOURCE_CODES = [
        'COGS','PURCHASING','PAYROLL','RECONCILIATION','SETTLEMENT','MANUAL','MANUAL_JOURNAL',
    ];

    private const DRAFT_ONLY_SOURCE_CODES = [
        'PUR_REALIZATION',
    ];

    private const AUTO_TEMPLATE_CODE = 'SYS-GENERAL-AUTO-SNAPSHOT';
    private const AUTO_TEMPLATE_KEY = 'GENERAL_AUTO_SNAPSHOT';

    public function __construct(
        private readonly FinancePostingTemplateEngine $templateEngine,
        private readonly FinanceJournalService $journalService,
        private readonly FinanceScopeResolver $scopeResolver,
    ) {}

    public function options(array $allowedOutletIds, bool $canCorporate): array
    {
        $ids=$this->normalizeIds($allowedOutletIds);
        $outlets=DB::table('outlets as o')
            ->leftJoin('finance_outlet_company_mappings as m',function($j):void{$j->on('m.outlet_id','=','o.id')->where('m.is_active',true);})
            ->when($ids,fn($q)=>$q->whereIn('o.id',$ids),fn($q)=>$q->whereRaw('1=0'))
            ->where('o.is_active',true)->orderBy('o.name')
            ->get(['o.id','o.code','o.name','m.company_code'])
            ->map(fn($r)=>['id'=>(string)$r->id,'code'=>(string)($r->code??''),'name'=>(string)$r->name,'company_code'=>$r->company_code?(string)$r->company_code:null])->all();

        $templates=DB::table('finance_posting_templates as t')
            ->leftJoin('outlets as o','o.id','=','t.outlet_id')
            ->where('t.source_type','GENERAL')->where('t.is_active',true)->whereNull('t.deleted_at')
            ->when(DB::getSchemaBuilder()->hasColumn('finance_posting_templates','manual_selectable'),fn($q)=>$q->where('t.manual_selectable',true))
            ->where(function($q)use($ids,$canCorporate):void{
                if($ids)$q->whereIn('t.outlet_id',$ids)->orWhereNull('t.outlet_id');
                elseif($canCorporate)$q->whereNull('t.outlet_id');
                else $q->whereRaw('1=0');
            })
            ->orderBy('t.code')->get(['t.id','t.code','t.name','t.company_code','t.outlet_id','t.marking','o.name as outlet_name'])
            ->map(fn($r)=>(array)$r)->all();

        return [
            'companies'=>$this->scopeResolver->companies(),
            'outlets'=>$outlets,
            'markings'=>FinanceScopeResolver::MARKINGS,
            'templates'=>$templates,
            'can_corporate'=>$canCorporate,
            'reserved_source_codes'=>self::RESERVED_SOURCE_CODES,
            'context_tokens'=>['amount','subtotal','tax','discount','rounding','mdr','admin_fee','payable'],
        ];
    }

    public function paginate(array $filters,array $allowedOutletIds,bool $canCorporate): array
    {
        $ids=$this->normalizeIds($allowedOutletIds);
        $q=DB::table('finance_general_postings as g')
            ->leftJoin('outlets as o','o.id','=','g.outlet_id')
            ->leftJoin('finance_posting_templates as t','t.id','=','g.template_id')
            ->where(function($x)use($ids,$canCorporate):void{
                if($ids)$x->whereIn('g.outlet_id',$ids);
                if($canCorporate){
                    if($ids)$x->orWhereNull('g.outlet_id'); else $x->whereNull('g.outlet_id');
                }elseif(!$ids)$x->whereRaw('1=0');
            })
            ->when($filters['date_from']??null,fn($q,$v)=>$q->where('g.business_date','>=',$v))
            ->when($filters['date_to']??null,fn($q,$v)=>$q->where('g.business_date','<=',$v))
            ->when($filters['company_code']??null,fn($q,$v)=>$q->where('g.company_code',$v))
            ->when($filters['outlet_id']??null,fn($q,$v)=>$q->where('g.outlet_id',$v))
            ->when($filters['status']??null,fn($q,$v)=>$q->where('g.status',$v))
            ->when($filters['source_code']??null,fn($q,$v)=>$q->where('g.source_code',strtoupper((string)$v)))
            ->when(trim((string)($filters['q']??''))!=='',function($q)use($filters):void{
                $s=trim((string)$filters['q']);$q->where(fn($w)=>$w->where('g.posting_no','like',"%{$s}%")->orWhere('g.reference_no','like',"%{$s}%")->orWhere('g.source_code','like',"%{$s}%")->orWhere('g.description','like',"%{$s}%"));
            })
            ->orderByRaw("CASE g.status WHEN 'DRAFT' THEN 0 WHEN 'POSTED' THEN 1 ELSE 2 END")->orderByDesc('g.business_date')->orderByDesc('g.created_at')
            ->select(['g.*','o.code as outlet_code','o.name as outlet_name','t.code as template_code','t.name as template_name']);
        $p=$q->paginate(min(100,max(10,(int)($filters['per_page']??30))));
        return [
            'items'=>collect($p->items())->map(fn($r)=>$this->decorate((array)$r))->all(),
            'pagination'=>['current_page'=>$p->currentPage(),'last_page'=>$p->lastPage(),'per_page'=>$p->perPage(),'total'=>$p->total()],
        ];
    }

    public function controlSummary(array $allowedOutletIds, bool $canCorporate): array
    {
        $ids = $this->normalizeIds($allowedOutletIds);
        $scope = function ($q, string $alias) use ($ids, $canCorporate): void {
            $q->where(function ($w) use ($ids, $canCorporate, $alias): void {
                if ($ids) $w->whereIn($alias.'.outlet_id', $ids);
                if ($canCorporate) {
                    if ($ids) $w->orWhereNull($alias.'.outlet_id'); else $w->whereNull($alias.'.outlet_id');
                } elseif (! $ids) $w->whereRaw('1=0');
            });
        };

        $base = DB::table('finance_general_postings as g');
        $scope($base, 'g');

        $sources = (clone $base)->select('g.source_code', DB::raw('COUNT(*) as total'))
            ->groupBy('g.source_code')->orderByDesc('total')->get()
            ->map(fn ($r) => ['source_code' => (string) $r->source_code, 'total' => (int) $r->total])->all();

        $orphanJournals = 0;
        $orphanOriginals = 0;
        $unlinkedReversals = 0;
        $orphanSample = [];
        $reportEligibleJournals = 0;
        if (DB::getSchemaBuilder()->hasTable('finance_journal_entries') && DB::getSchemaBuilder()->hasTable('finance_general_posting_journals')) {
            $orphanBase = DB::table('finance_journal_entries as j')
                ->leftJoin('finance_general_posting_journals as l', 'l.journal_entry_id', '=', 'j.id')
                ->whereIn('j.status', ['POSTED', 'REVERSED'])
                ->whereNull('j.reversal_of_journal_id')
                ->whereNull('l.id');
            $scope($orphanBase, 'j');
            $orphanOriginals = (int) (clone $orphanBase)->count();
            $orphanSample = (clone $orphanBase)
                ->orderBy('j.journal_date')->orderBy('j.journal_no')->limit(10)
                ->get(['j.id','j.journal_no','j.journal_date','j.business_date','j.status','j.source_type','j.reference_no'])
                ->map(fn ($r) => ['detach_type'=>'ORIGINAL'] + (array) $r)->all();

            $reversalBase = DB::table('finance_journal_entries as r')
                ->join('finance_journal_entries as o', 'o.id', '=', 'r.reversal_of_journal_id')
                ->join('finance_general_posting_journals as gl', 'gl.journal_entry_id', '=', 'o.id')
                ->leftJoin('finance_general_posting_journals as rl', 'rl.reversal_journal_id', '=', 'r.id')
                ->where('r.status', 'POSTED')
                ->whereNotNull('r.reversal_of_journal_id')
                ->whereNull('rl.id');
            $scope($reversalBase, 'r');
            $unlinkedReversals = (int) (clone $reversalBase)->distinct()->count('r.id');
            if (count($orphanSample) < 10 && $unlinkedReversals > 0) {
                $remaining = 10 - count($orphanSample);
                $reversalSample = (clone $reversalBase)
                    ->orderBy('r.journal_date')->orderBy('r.journal_no')->limit($remaining)
                    ->get(['r.id','r.journal_no','r.journal_date','r.business_date','r.status','r.source_type','r.reference_no'])
                    ->map(fn ($r) => ['detach_type'=>'REVERSAL_LINK'] + (array) $r)->all();
                $orphanSample = array_merge($orphanSample, $reversalSample);
            }
            $orphanJournals = $orphanOriginals + $unlinkedReversals;

            $eligible = DB::table('finance_journal_entries as j')
                ->join('finance_general_posting_journals as l', 'l.journal_entry_id', '=', 'j.id')
                ->join('finance_general_postings as g', 'g.id', '=', 'l.general_posting_id')
                ->where('j.status', 'POSTED')
                ->whereNull('j.reversal_of_journal_id')
                ->whereNull('j.reversal_journal_id')
                ->where('g.status', 'POSTED')
                ->whereColumn('l.posting_version', 'g.posting_version')
                ->whereNull('l.reversal_journal_id');
            $scope($eligible, 'j');
            $reportEligibleJournals = (int) $eligible->distinct()->count('j.id');
        }

        return [
            'total' => (int) (clone $base)->count(),
            'draft' => (int) (clone $base)->where('g.status', 'DRAFT')->count(),
            'posted' => (int) (clone $base)->where('g.status', 'POSTED')->count(),
            'orphan_gl_journals' => $orphanJournals,
            'orphan_original_journals' => $orphanOriginals,
            'unlinked_reversal_journals' => $unlinkedReversals,
            'orphan_gl_sample' => $orphanSample,
            'report_eligible_journals' => $reportEligibleJournals,
            'single_source_enforced' => true,
            'reconcile_needed' => $orphanJournals > 0,
            'sources' => $sources,
            'reconcile_command' => 'php artisan erp-v5:finance-unified-posting-f04-reconcile',
        ];
    }

    public function correctDraft(string $id, array $data, ?string $userId): void
    {
        DB::transaction(function () use ($id, $data, $userId): void {
            $g = $this->posting($id, true);
            if ((string) $g->status !== 'DRAFT') throw new InvalidArgumentException('Unpost General Posting terlebih dahulu sebelum koreksi.');
            if (($this->decode($g->metadata)['posting_mode'] ?? '') === 'V11_NATIVE_SNAPSHOT') {
                throw new InvalidArgumentException('HF03-A: koreksi baris V11 melalui Finance ditahan sampai editor V11 HF03-B siap.');
            }
            // I10: ALL drafts (template or snapshot, even before first post) can be corrected.
            if (!empty($data['expected_fingerprint']) && !hash_equals((string)$g->source_fingerprint,(string)$data['expected_fingerprint'])) {
                throw new InvalidArgumentException('Draft berubah sejak dibuka. Muat ulang detail sebelum mengedit.');
            }
            $lines = $this->snapshotLines((array) ($data['lines'] ?? []));
            $meta = $this->decode($g->metadata);
            if (isset($meta['v11_i10'])) {
                $meta['v11_i10']['v11_lines'] = app(\App\Services\ErpV11\I10GeneralPostingBridgeService::class)
                    ->v11LinesFromLegacy((string)$g->company_code,$lines);
            }
            // Freeze template as an explicit snapshot when edited. No silent re-evaluation.
            $meta['posting_mode'] = 'SNAPSHOT';
            $history = is_array($meta['corrections'] ?? null) ? $meta['corrections'] : [];
            $history[] = [
                'reason' => trim((string) ($data['reason'] ?? '')),
                'user_id' => $userId,
                'at' => now()->toIso8601String(),
                'previous_fingerprint' => (string) $g->source_fingerprint,
            ];
            $meta['snapshot_lines'] = $lines;
            $meta['manual_correction'] = true;
            $meta['corrections'] = array_slice($history, -50);

            $businessDate = (string) ($data['business_date'] ?? $g->business_date);
            $journalDate = (string) ($data['journal_date'] ?? $g->journal_date);
            $description = trim((string) ($data['description'] ?? $g->description));
            $reference = $this->nullable($data['reference_no'] ?? $g->reference_no);
            $amount = round((float) collect($lines)->sum('debit'), 2);

            DB::table('finance_general_postings')->where('id', $id)->update([
                'business_date' => $businessDate,
                'journal_date' => $journalDate,
                'description' => $description !== '' ? $description : (string) $g->description,
                'reference_no' => $reference,
                'amount' => $amount,
                'subtotal' => $amount,
                'payable' => $amount,
                'metadata' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_by_user_id' => $userId,
                'updated_at' => now(),
            ]);
            $fresh = $this->posting($id);
            $template = $this->generalTemplate((string) $fresh->template_id, (string) $fresh->company_code, $fresh->outlet_id ? (string) $fresh->outlet_id : null, (string) $fresh->marking);
            DB::table('finance_general_postings')->where('id', $id)->update([
                'source_fingerprint' => $this->fingerprint($fresh, $template),
                'updated_at' => now(),
            ]);
        }, 3);
    }

    public function save(array $data,?string $userId,?string $id=null): string
    {
        return DB::transaction(function()use($data,$userId,$id):string{
            $existing=$id?$this->posting($id,true):null;
            if($existing&&$existing->status!=='DRAFT')throw new InvalidArgumentException('Hanya General Posting DRAFT yang dapat diedit.');
            if($existing&&$this->isSnapshot($existing))throw new InvalidArgumentException('General Posting AUTO tidak dapat diedit manual. Unpost lalu hapus draft, atau jalankan ulang transaksi sumber.');

            $company=strtoupper(trim((string)($data['company_code']??'')));
            $outlet=$this->nullable($data['outlet_id']??null);
            $scope=$this->scopeResolver->resolve($company?:null,$outlet);
            $marking=$this->marking($data['marking']??null);
            $sourceCode=$this->sourceCode($data['source_code']??null);
            $template=$this->generalTemplate((string)$data['template_id'],$scope['company_code'],$outlet,$marking);
            $sourceKey=$this->nullable($data['source_key']??null);
            if(!$sourceKey)$sourceKey='GEN-'.strtoupper((string)Str::ulid());
            if(strlen($sourceKey)>150)throw new InvalidArgumentException('Source key maksimal 150 karakter.');
            if($existing&&DB::table('finance_general_posting_journals')->where('general_posting_id',$existing->id)->exists()&&(string)$existing->source_key!==$sourceKey)throw new InvalidArgumentException('Source key tidak dapat diubah setelah General Posting pernah mempunyai journal history.');
            $duplicate=DB::table('finance_general_postings')->where('source_key',$sourceKey)->when($id,fn($q)=>$q->where('id','<>',$id))->exists();
            if($duplicate)throw new InvalidArgumentException('Source key General Posting sudah digunakan.');

            $context=$this->context($data);
            $description=trim((string)($data['description']??''));if($description==='')throw new InvalidArgumentException('Deskripsi wajib diisi.');
            $businessDate=(string)$data['business_date'];$journalDate=(string)($data['journal_date']??$businessDate);
            $rowId=(string)($existing->id??Str::ulid());
            $metadata=(array)($data['metadata']??[]);
            $metadata['posting_origin']='MANUAL';$metadata['posting_mode']='TEMPLATE';
            $payload=[
                'source_key'=>$sourceKey,'source_code'=>$sourceCode,'reference_no'=>$this->nullable($data['reference_no']??null),
                'company_code'=>$scope['company_code'],'outlet_id'=>$outlet,'marking'=>$marking,'template_id'=>$template->id,
                'business_date'=>$businessDate,'journal_date'=>$journalDate,'description'=>$description,
                'amount'=>$context['amount'],'subtotal'=>$context['subtotal'],'tax'=>$context['tax'],'discount'=>$context['discount'],
                'rounding'=>$context['rounding'],'mdr'=>$context['mdr'],'admin_fee'=>$context['admin_fee'],'payable'=>$context['payable'],
                'metadata'=>json_encode($metadata,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
                'updated_by_user_id'=>$userId,'updated_at'=>now(),
            ];
            if($existing)DB::table('finance_general_postings')->where('id',$rowId)->update($payload);
            else DB::table('finance_general_postings')->insert($payload+[
                'id'=>$rowId,'posting_no'=>$this->postingNo($businessDate,$rowId),'status'=>'DRAFT','posting_version'=>0,'source_fingerprint'=>'PENDING',
                'created_by_user_id'=>$userId,'created_at'=>now(),
            ]);
            $current=DB::table('finance_general_postings')->where('id',$rowId)->first();
            DB::table('finance_general_postings')->where('id',$rowId)->update(['source_fingerprint'=>$this->fingerprint($current,$template),'updated_at'=>now()]);
            return $rowId;
        });
    }

    /**
     * Universal AUTO posting envelope. All auto modules must stage here first and only
     * FinanceGeneralPostingService may create the GL journal for that staged document.
     */
    public function stageSystem(array $data,array $lines,?string $userId,bool $autoPost=true): array
    {
        // F12-D: legacy caller-requested AUTO POST cannot bypass the certified
        // PT V11 single-writer gate. Reject BEFORE creating even a GP header.
        // Explicit legacy DRAFT-only callers remain unchanged for historical
        // compatibility; do not interpret those drafts as posted PT ledger.
        if ($autoPost) {
            throw new InvalidArgumentException('F12-D SAFE STOP: legacy auto-post Finance dinonaktifkan. Gunakan GP native CoA V11 DRAFT dan tunggu cutover resmi.');
        }
        $id=DB::transaction(function()use($data,$lines,$userId):string{
            $sourceKey=trim((string)($data['source_key']??''));
            if($sourceKey===''||strlen($sourceKey)>150)throw new InvalidArgumentException('AUTO General Posting membutuhkan source_key maksimal 150 karakter.');
            $existing=DB::table('finance_general_postings')->where('source_key',$sourceKey)->lockForUpdate()->first();
            if($existing&&$existing->status==='POSTED')return (string)$existing->id;

            $company=strtoupper(trim((string)($data['company_code']??'')));
            $outlet=$this->nullable($data['outlet_id']??null);
            $scope=$this->scopeResolver->resolve($company?:null,$outlet);
            $marking=$this->marking($data['marking']??'MARKING');
            $sourceCode=$this->systemSourceCode($data['source_code']??null);
            $template=$this->systemTemplate();
            $normalizedLines=$this->snapshotLines($lines);
            $amount=round((float)collect($normalizedLines)->sum('debit'),2);
            if($amount<=0)throw new InvalidArgumentException('AUTO General Posting harus mempunyai total debit lebih besar dari 0.');

            $description=trim((string)($data['description']??''));if($description==='')throw new InvalidArgumentException('Deskripsi AUTO General Posting wajib diisi.');
            $businessDate=(string)($data['business_date']??now('Asia/Jakarta')->toDateString());
            $journalDate=(string)($data['journal_date']??$businessDate);
            $metadata=(array)($data['metadata']??[]);
            $metadata['posting_origin']='AUTO';
            $metadata['posting_mode']='SNAPSHOT';
            $metadata['source_module']=strtoupper(trim((string)($data['source_module']??$sourceCode)));
            $metadata['source_identity']=$this->nullable($data['source_identity']??null);
            $metadata['snapshot_lines']=$normalizedLines;
            $metadata['unified_posting_version']='F01';

            $rowId=(string)($existing->id??Str::ulid());
            $payload=[
                'source_key'=>$sourceKey,'source_code'=>$sourceCode,'reference_no'=>$this->nullable($data['reference_no']??null),
                'company_code'=>$scope['company_code'],'outlet_id'=>$outlet,'marking'=>$marking,'template_id'=>$template->id,
                'business_date'=>$businessDate,'journal_date'=>$journalDate,'description'=>$description,
                'amount'=>$amount,'subtotal'=>round((float)($data['subtotal']??$amount),2),'tax'=>round((float)($data['tax']??0),2),
                'discount'=>round((float)($data['discount']??0),2),'rounding'=>round((float)($data['rounding']??0),2),
                'mdr'=>round((float)($data['mdr']??0),2),'admin_fee'=>round((float)($data['admin_fee']??0),2),'payable'=>round((float)($data['payable']??$amount),2),
                'metadata'=>json_encode($metadata,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
                'updated_by_user_id'=>$userId,'updated_at'=>now(),
            ];
            if($existing){
                if($existing->status!=='DRAFT')throw new InvalidArgumentException('AUTO General Posting existing tidak berada pada status DRAFT/POSTED.');
                // I10: a human-corrected draft must never be overwritten by automatic restaging.
                if (!empty($this->decode($existing->metadata)['manual_correction'])) {
                    throw new InvalidArgumentException('Draft memiliki manual override. Perubahan sumber tidak boleh menimpa koreksi Finance.');
                }
                DB::table('finance_general_postings')->where('id',$rowId)->update($payload);
            }else{
                DB::table('finance_general_postings')->insert($payload+[
                    'id'=>$rowId,'posting_no'=>$this->postingNo($businessDate,$rowId),'status'=>'DRAFT','posting_version'=>0,'source_fingerprint'=>'PENDING',
                    'created_by_user_id'=>$userId,'created_at'=>now(),
                ]);
            }
            $current=DB::table('finance_general_postings')->where('id',$rowId)->first();
            DB::table('finance_general_postings')->where('id',$rowId)->update(['source_fingerprint'=>$this->fingerprint($current,$template),'updated_at'=>now()]);
            return $rowId;
        },3);

        return ['general_posting_id'=>$id,'status'=>(string)DB::table('finance_general_postings')->where('id',$id)->value('status')];
    }

    /**
     * DRAFT-only PT V11 snapshot, without legacy CoA resolution or GL writes.
     * Source identity is restricted to Purchasing I20-B/C/D, F06 Sales Recon,
     * F07 Settlement, F10 HPP, F11 Shopping, F12-B Treasury/Petty,
     * or F12-C manually reviewed journal DRAFT.
     * Never an active PT/GL writer.
     */
    public function stageNativeV11System(array $data, array $lines, ?string $userId): array
    {
        return DB::transaction(function () use ($data, $lines, $userId): array {
            $key = trim((string) ($data['source_key'] ?? ''));
            $identity = trim((string) ($data['source_identity'] ?? ''));
            $isPurchasing = (bool) preg_match('/^ERP_RA_I20[B-D]:[A-Z_]+:/', $identity);
            $isSalesF06 = (bool) preg_match('/^ERP_F06_I11:RECON:[0-9A-HJKMNP-TV-Z]{26}:(MARKING|UNMARKING)$/D', $identity);
            $isSettlementF07 = (bool) preg_match('/^ERP_F07_I12:SETTLEMENT:[0-9A-HJKMNP-TV-Z]{26}$/D', $identity);
            $isHppF10 = (bool) preg_match('/^ERP_F10_I17:(COGS|VARIANCE|SPOIL):[0-9A-HJKMNP-TV-Z]{26}$/D', $identity);
            $isShoppingF11 = (bool) preg_match('/^ERP_F11_I16:GR_ACCRUAL:[0-9A-HJKMNP-TV-Z]{26}$/D', $identity);
            $isTreasuryF12B = (bool) preg_match('/^ERP_F12B_TREASURY:[0-9A-HJKMNP-TV-Z]{26}$/D', $identity);
            $isPettyF12B = (bool) preg_match('/^ERP_F12B_PETTY:(TOPUP|EXPENSE):[0-9A-HJKMNP-TV-Z]{26}$/D', $identity);
            $isManualF12C = (bool) preg_match('/^ERP_F12C_MANUAL:(MANUAL|TAX|OPERATIONAL):[0-9a-f]{64}$/D', $identity);
            $isPayrollHf03 = (bool) preg_match('/^ERP_F15A_HF03_I13:(ACCRUAL|PAYMENT):[0-9A-HJKMNP-TV-Z]{26}$/D', $identity);
            $isFundHf03 = (bool) preg_match('/^ERP_F15A_HF03_I14:(ADVANCE|SHORTFALL_ADVANCE|SURPLUS_REFUND|REALIZATION|REIMBURSE_AP|REIMBURSE_PAY):[0-9A-HJKMNP-TV-Z]{26}$/D', $identity);
            if (($isPayrollHf03 || $isFundHf03) && !app(FinanceF15ALocalGpWriterService::class)->laneStatus()['payroll_purchasing_domain_enabled']) {
                throw new InvalidArgumentException('Native I13/I14 HF03 hanya boleh dibuat melalui opt-in lokal terpisah.');
            }
            if (!str_starts_with($key, 'ERP11:') || strlen($key) > 150 || (!$isPurchasing && !$isSalesF06 && !$isSettlementF07 && !$isHppF10 && !$isShoppingF11 && !$isTreasuryF12B && !$isPettyF12B && !$isManualF12C && !$isPayrollHf03 && !$isFundHf03)) {
                throw new InvalidArgumentException('Identitas source native V11 tidak diizinkan.');
            }
            $company = strtoupper(trim((string) ($data['company_code'] ?? '')));
            if (!in_array($company, ['BKJB', 'MDMF'], true)) {
                throw new InvalidArgumentException('HF03-A hanya untuk BKJB/MDMF.');
            }
            $outlet = $this->nullable($data['outlet_id'] ?? null);
            $scope = $this->scopeResolver->resolve($company, $outlet);
            $normalized = $this->nativeV11Lines($scope['company_code'], $lines);
            // F03: one ACID transaction freezes real V11 account identity and
            // every debit/credit line before the GP header is committed.
            // The PHP service deliberately does not expose a POST writer.
            $f03 = app(FinanceF03V11GpDraftSnapshotService::class);
            // nativeV11Lines validates exact money, but returns float for older
            // previews. Preserve the ORIGINAL decimal source for the accounting
            // snapshot and GP amount: never reconstruct cents from a float.
            $precise = array_map(static fn (array $line, int $index): array => array_replace($line, [
                'debit' => (string) ($lines[$index]['debit'] ?? '0'),
                'credit' => (string) ($lines[$index]['credit'] ?? '0'),
            ]), $normalized, array_keys($normalized));
            $prepared = $f03->prepare($scope['company_code'], $precise);
            $amount = $prepared['total_debit'];
            if ($amount === '0.00') throw new InvalidArgumentException('Total debit V11 harus positif.');
            $template = $this->systemTemplate();
            $marking = $this->marking($data['marking'] ?? 'UNMARKING');
            $sourceCode = $this->systemSourceCode($data['source_code'] ?? '');
            if ($isSalesF06 && ($sourceCode !== 'ERP11_PENJUALAN'
                || strtoupper((string) ($data['source_module'] ?? '')) !== 'PENJUALAN'
                || $key !== 'ERP11:'.$company.':'.($outlet ?: 'PT').':PENJUALAN:'.hash('sha256', $identity))) {
                throw new InvalidArgumentException('Source F06 tidak cocok dengan identitas Reconciliation.');
            }
            if ($isSettlementF07 && ($sourceCode !== 'ERP11_SETTLEMENT'
                || strtoupper((string) ($data['source_module'] ?? '')) !== 'SETTLEMENT'
                || $key !== 'ERP11:'.$company.':'.($outlet ?: 'PT').':SETTLEMENT:'.hash('sha256', $identity))) {
                throw new InvalidArgumentException('Source F07 tidak cocok dengan identitas Bank Settlement.');
            }
            if ($isHppF10 && ($sourceCode !== 'ERP11_HPP' || !$outlet
                || strtoupper((string) ($data['source_module'] ?? '')) !== 'HPP'
                || $key !== 'ERP11:'.$company.':'.$outlet.':HPP:'.hash('sha256', $identity))) {
                throw new InvalidArgumentException('Source F10 tidak cocok dengan identitas HPP tervalidasi.');
            }
            if ($isShoppingF11 && ($sourceCode !== 'ERP11_OUTLET_SHOP' || !$outlet
                || strtoupper((string) ($data['source_module'] ?? '')) !== 'OUTLET_SHOPPING'
                || $key !== 'ERP11:'.$company.':'.$outlet.':OUTLET_SHOPPING:'.hash('sha256', $identity))) {
                throw new InvalidArgumentException('Source F11 tidak cocok dengan bukti GR Outlet Shopping.');
            }
            if ($isTreasuryF12B && ($sourceCode !== 'ERP11_TREASURY' || $outlet !== null
                || strtoupper((string) ($data['source_module'] ?? '')) !== 'TREASURY'
                || $key !== 'ERP11:'.$company.':PT:TREASURY:'.hash('sha256', $identity))) {
                throw new InvalidArgumentException('Source F12-B Treasury tidak cocok dengan dokumen PT.');
            }
            if ($isPettyF12B && ($sourceCode !== 'ERP11_PETTY_CASH' || !$outlet
                || strtoupper((string) ($data['source_module'] ?? '')) !== 'PETTY_CASH'
                || $key !== 'ERP11:'.$company.':'.$outlet.':PETTY_CASH:'.hash('sha256', $identity))) {
                throw new InvalidArgumentException('Source F12-B Petty Cash tidak cocok dengan Expense Report outlet.');
            }
            if ($isManualF12C && ($sourceCode !== 'ERP11_MANUAL'
                || strtoupper((string) ($data['source_module'] ?? '')) !== 'MANUAL_JOURNAL'
                || $key !== 'ERP11:'.$company.':'.($outlet ?: 'PT').':MANUAL:'.hash('sha256', $identity)
                || ($data['metadata']['purpose'] ?? '') !== explode(':', $identity)[1])) {
                throw new InvalidArgumentException('Source F12-C Manual/Tax/Operational tidak sesuai identitas jurnal.');
            }
            if (($isPayrollHf03 || $isFundHf03) && (
                $sourceCode !== ($isPayrollHf03 ? 'ERP11_PAYROLL' : 'ERP11_BIAYA')
                || strtoupper((string) ($data['source_module'] ?? '')) !== ($isPayrollHf03 ? 'PAYROLL' : 'BIAYA')
                || $key !== 'ERP11:'.$company.':'.($outlet ?: 'PT').':'.($isPayrollHf03 ? 'PAYROLL' : 'BIAYA').':'.hash('sha256', $identity)
                || (string) ($data['metadata']['f15a_hf03']['source_identity'] ?? '') !== $identity
            )) {
                throw new InvalidArgumentException('Source HF03 harus berasal dari event I13/I14 dengan identitas dan PT yang identik.');
            }
            $description = trim((string) ($data['description'] ?? ''));
            if ($description === '') throw new InvalidArgumentException('Deskripsi Purchasing wajib diisi.');
            $date = (string) ($data['business_date'] ?? '');
            $journalDate = (string) ($data['journal_date'] ?? $date);
            foreach ([$date, $journalDate] as $value) {
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
                    throw new InvalidArgumentException('Tanggal GP V11 tidak valid.');
                }
            }
            $meta = (array) ($data['metadata'] ?? []);
            $meta['posting_origin'] = 'AUTO';
            $meta['posting_mode'] = 'V11_NATIVE_SNAPSHOT';
            $meta['source_module'] = strtoupper((string) ($data['source_module'] ?? ''));
            $meta['source_identity'] = $identity;
            $meta['snapshot_lines'] = $normalized;
            $meta['v11_native'] = 'HF03A_DRAFT_ONLY';
            $meta['f03_snapshot_sha256'] = $prepared['snapshot_sha256'];

            // Retrying the same event cannot duplicate a GP. An exact replay
            // returns the existing DRAFT; changed evidence fails closed.
            $existing = DB::table('finance_general_postings')
                ->where('source_key', $key)->lockForUpdate()->first();
            if ($existing) {
                $sameContext = (string) $existing->company_code === $scope['company_code']
                    && (string) ($existing->outlet_id ?? '') === (string) ($outlet ?? '')
                    && (string) $existing->source_code === $sourceCode
                    && (string) $existing->template_id === (string) $template->id
                    && (string) $existing->marking === $marking
                    && (string) $existing->business_date === $date
                    && (string) $existing->journal_date === $journalDate
                    && (string) $existing->description === $description
                    && (string) ($existing->reference_no ?? '') === (string) ($this->nullable($data['reference_no'] ?? null) ?? '')
                    && (string) $existing->amount === $prepared['total_debit']
                    && hash_equals((string) $existing->source_fingerprint, $this->fingerprint($existing, $template));
                if (!$sameContext || !$f03->isExactReplay($existing, $key, $identity, $prepared)) {
                    throw new InvalidArgumentException('F03: source_key pernah dipakai dengan isi/status berbeda; tidak boleh ditimpa.');
                }
                return ['general_posting_id' => (string) $existing->id, 'status' => 'DRAFT', 'idempotent' => true];
            }
            $id = (string) Str::ulid();
            DB::table('finance_general_postings')->insert([
                'id' => $id, 'posting_no' => $this->postingNo($date, $id),
                'source_key' => $key, 'source_code' => $sourceCode,
                'reference_no' => $this->nullable($data['reference_no'] ?? null),
                'company_code' => $scope['company_code'], 'outlet_id' => $outlet,
                'marking' => $marking, 'template_id' => $template->id,
                'business_date' => $date, 'journal_date' => $journalDate,
                'description' => $description, 'amount' => $amount, 'subtotal' => $amount,
                'tax' => 0, 'discount' => 0, 'rounding' => 0, 'mdr' => 0,
                'admin_fee' => 0, 'payable' => $amount,
                'metadata' => json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'source_fingerprint' => 'PENDING', 'status' => 'DRAFT',
                'posting_version' => 0, 'created_by_user_id' => $userId,
                'updated_by_user_id' => $userId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $record = $this->posting($id);
            $fingerprint = $this->fingerprint($record, $template);
            DB::table('finance_general_postings')->where('id', $id)->update([
                'source_fingerprint' => $fingerprint,
                'updated_at' => now(),
            ]);
            // Failure here rolls back BOTH the GP header and all F03 lines.
            $f03->record($id, $key, $identity, $fingerprint, $prepared);
            return ['general_posting_id' => $id, 'status' => 'DRAFT', 'idempotent' => false];
        }, 3);
    }

    /** Adopt a legacy direct-to-GL journal without creating a duplicate GL entry. */
    public function adoptExistingJournal(string $journalId,?string $userId=null): array
    {
        return DB::transaction(function()use($journalId,$userId):array{
            $already=DB::table('finance_general_posting_journals')->where('journal_entry_id',$journalId)->first();
            if($already)return ['general_posting_id'=>(string)$already->general_posting_id,'journal_entry_id'=>$journalId,'idempotent'=>true];
            $j=DB::table('finance_journal_entries')->where('id',$journalId)->lockForUpdate()->first();
            if(!$j)throw new InvalidArgumentException('Journal legacy tidak ditemukan.');
            if((string)$j->status!=='POSTED')throw new InvalidArgumentException('Hanya journal legacy POSTED yang dapat diadopsi.');
            if($j->reversal_of_journal_id)throw new InvalidArgumentException('Journal reversal tidak diadopsi sebagai General Posting utama.');

            $lines=DB::table('finance_journal_entry_lines')->where('journal_entry_id',$journalId)->orderBy('line_no')->get(['account_id','debit','credit','description'])->map(fn($r)=>(array)$r)->all();
            $normalized=$this->snapshotLines($lines);
            $template=$this->systemTemplate();
            $sourceCode=$this->systemSourceCode((string)($j->source_type?:'LEGACY'));
            $sourceKey='LEGACY-JOURNAL:'.$journalId;
            $metadata=[
                'posting_origin'=>'AUTO','posting_mode'=>'SNAPSHOT','source_module'=>$sourceCode,'source_identity'=>(string)($j->source_id??''),
                'snapshot_lines'=>$normalized,'unified_posting_version'=>'F01','legacy_adopted'=>true,
                'legacy_source_type'=>(string)$j->source_type,'legacy_source_key'=>(string)($j->source_key??''),'legacy_source_meta'=>$this->decode($j->source_meta),
            ];
            $id=(string)Str::ulid();$amount=round((float)$j->total_debit,2);$date=(string)$j->business_date;
            DB::table('finance_general_postings')->insert([
                'id'=>$id,'posting_no'=>$this->postingNo($date,$id),'source_key'=>$sourceKey,'source_code'=>$sourceCode,
                'reference_no'=>$j->reference_no,'company_code'=>$j->company_code,'outlet_id'=>$j->outlet_id,'marking'=>$j->marking,'template_id'=>$template->id,
                'business_date'=>$date,'journal_date'=>(string)$j->journal_date,'description'=>(string)($j->description?:'Legacy '.$j->journal_no),
                'amount'=>$amount,'subtotal'=>$amount,'tax'=>0,'discount'=>0,'rounding'=>0,'mdr'=>0,'admin_fee'=>0,'payable'=>$amount,
                'metadata'=>json_encode($metadata,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),'source_fingerprint'=>'PENDING','status'=>'POSTED','posting_version'=>1,
                'posted_at'=>$j->posted_at ?: now(),'posted_by_user_id'=>$j->posted_by_user_id ?: $userId,
                'created_by_user_id'=>$userId,'updated_by_user_id'=>$userId,'created_at'=>now(),'updated_at'=>now(),
            ]);
            $g=DB::table('finance_general_postings')->where('id',$id)->first();
            DB::table('finance_general_postings')->where('id',$id)->update(['source_fingerprint'=>$this->fingerprint($g,$template),'updated_at'=>now()]);
            DB::table('finance_general_posting_journals')->insert([
                'id'=>(string)Str::ulid(),'general_posting_id'=>$id,'posting_version'=>1,'journal_entry_id'=>$journalId,'journal_no'=>(string)$j->journal_no,
                'posted_at'=>$j->posted_at ?: now(),'created_at'=>now(),'updated_at'=>now(),
            ]);
            return ['general_posting_id'=>$id,'journal_entry_id'=>$journalId,'journal_no'=>(string)$j->journal_no,'idempotent'=>false];
        },3);
    }

    public function show(string $id): array
    {
        $g=DB::table('finance_general_postings as g')->leftJoin('outlets as o','o.id','=','g.outlet_id')->leftJoin('finance_posting_templates as t','t.id','=','g.template_id')
            ->where('g.id',$id)->first(['g.*','o.code as outlet_code','o.name as outlet_name','t.code as template_code','t.name as template_name']);
        if(!$g)throw new InvalidArgumentException('General Posting tidak ditemukan.');
        $result=$this->decorate((array)$g);$result['preview']=null;$result['preview_error']=null;
        try{$result['preview']=$this->previewOne($id);}catch(Throwable $e){$result['preview_error']=$e->getMessage();}
        $history=DB::table('finance_general_posting_journals')->where('general_posting_id',$id)
            ->get()->map(fn($r)=>(array)$r+['ledger_system'=>'LEGACY'])->all();
        if (Schema::hasTable('finance_pt_general_posting_links')) {
            $ptHistory=DB::table('finance_pt_general_posting_links as l')
                ->join('finance_pt_journal_entries as j',function($join):void {
                    $join->on('j.company_code','=','l.company_code')
                        ->on('j.id','=','l.journal_entry_id');
                })
                ->leftJoin('finance_pt_journal_entries as r',function($join):void {
                    $join->on('r.company_code','=','j.company_code')
                        ->on('r.id','=','j.reversal_journal_id');
                })->where('l.general_posting_id',$id)->where('l.company_code',$g->company_code)
                ->get(['l.id','l.posting_version','l.journal_entry_id','j.journal_no',
                    'j.reversal_journal_id','r.journal_no as reversal_journal_no','j.posted_at']);
            foreach($ptHistory as $row) $history[]=(array)$row+['ledger_system'=>'PT_V11'];
        }
        usort($history,static fn(array $a,array $b):int=>(int)$b['posting_version']<=>(int)$a['posting_version']);
        $result['journals']=$history;
        return $result;
    }

    public function refresh(string $id,?string $userId): void
    {
        DB::transaction(function()use($id,$userId):void{
            $g=$this->posting($id,true);if($g->status!=='DRAFT')throw new InvalidArgumentException('Hanya DRAFT yang dapat direfresh.');
            $template=$this->generalTemplate((string)$g->template_id,(string)$g->company_code,$g->outlet_id?(string)$g->outlet_id:null,(string)$g->marking);
            DB::table('finance_general_postings')->where('id',$id)->update(['source_fingerprint'=>$this->fingerprint($g,$template),'updated_by_user_id'=>$userId,'updated_at'=>now()]);
        });
    }

    public function previewOne(string $id): array
    {
        $g=$this->posting($id);$template=$this->generalTemplate((string)$g->template_id,(string)$g->company_code,$g->outlet_id?(string)$g->outlet_id:null,(string)$g->marking);
        if (($this->decode($g->metadata)['posting_mode'] ?? '') === 'V11_NATIVE_SNAPSHOT') {
            $lines = $this->nativeV11Preview((string) $g->company_code,
                (array) ($this->decode($g->metadata)['snapshot_lines'] ?? []));
            $debit = round((float) collect($lines)->sum('debit'), 2);
            $credit = round((float) collect($lines)->sum('credit'), 2);
            return ['id' => (string) $g->id, 'posting_no' => (string) $g->posting_no,
                'source_key' => (string) $g->source_key, 'source_code' => (string) $g->source_code,
                'business_date' => (string) $g->business_date, 'journal_date' => (string) $g->journal_date,
                'company_code' => (string) $g->company_code,
                'outlet_id' => $g->outlet_id ? (string) $g->outlet_id : null,
                'marking' => (string) $g->marking,
                'template' => ['id' => (string) $template->id, 'code' => (string) $template->code,
                    'name' => (string) $template->name],
                'lines' => $lines, 'total_debit' => $debit, 'total_credit' => $credit,
                'balanced' => abs($debit - $credit) < 0.005,
                'posting_origin' => 'AUTO', 'posting_mode' => 'V11_NATIVE_SNAPSHOT',
                'posting_hold' => 'HF03A_V11_DRAFT_ONLY'];
        }
        if($this->isSnapshot($g)){
            $lines=$this->snapshotPreview($this->decode($g->metadata)['snapshot_lines']??[]);
            $debit=round((float)collect($lines)->sum('debit'),2);$credit=round((float)collect($lines)->sum('credit'),2);
            return ['id'=>(string)$g->id,'posting_no'=>(string)$g->posting_no,'source_key'=>(string)$g->source_key,'source_code'=>(string)$g->source_code,
                'business_date'=>(string)$g->business_date,'journal_date'=>(string)$g->journal_date,'company_code'=>(string)$g->company_code,
                'outlet_id'=>$g->outlet_id?(string)$g->outlet_id:null,'marking'=>(string)$g->marking,'template'=>['id'=>(string)$template->id,'code'=>(string)$template->code,'name'=>(string)$template->name],
                'lines'=>$lines,'total_debit'=>$debit,'total_credit'=>$credit,'balanced'=>abs($debit-$credit)<=0.01,'posting_origin'=>'AUTO','posting_mode'=>'SNAPSHOT'];
        }
        $preview=$this->templateEngine->preview((string)$template->id,'GENERAL',$this->templateContext($g));
        return [
            'id'=>(string)$g->id,'posting_no'=>(string)$g->posting_no,'source_key'=>(string)$g->source_key,'source_code'=>(string)$g->source_code,
            'business_date'=>(string)$g->business_date,'journal_date'=>(string)$g->journal_date,'company_code'=>(string)$g->company_code,
            'outlet_id'=>$g->outlet_id?(string)$g->outlet_id:null,'marking'=>(string)$g->marking,'template'=>$preview['template'],
            'lines'=>$preview['lines'],'total_debit'=>$preview['total_debit'],'total_credit'=>$preview['total_credit'],'balanced'=>$preview['balanced'],'posting_origin'=>'MANUAL','posting_mode'=>'TEMPLATE',
        ];
    }

    public function bulkPreview(array $ids): array
    {
        $result=[];foreach($this->limitedIds($ids) as $id){try{$result[]=['id'=>$id,'ok'=>true,'preview'=>$this->previewOne($id),'error'=>null];}catch(Throwable $e){$result[]=['id'=>$id,'ok'=>false,'preview'=>null,'error'=>$e->getMessage()];}}
        return ['items'=>$result,'success_count'=>collect($result)->where('ok',true)->count(),'failed_count'=>collect($result)->where('ok',false)->count()];
    }

    public function postOne(string $id,?string $userId,?string $expectedFingerprint=null): array
    {
        // F15-A local opt-in is an EXCLUSIVE V11 pilot: no legacy fallback for GP.
        // Production and all environments without the explicit flag stay unchanged.
        $f15 = app(FinanceF15ALocalGpWriterService::class);
        // ERP-FZ06:F15-POST-HOLD — also protects the explicit F15 local pilot entrypoint.
        if ($f15->isActive()) {
            $fz06 = $this->posting($id);
            $identity = (string)($this->decode($fz06->metadata)['v11_i10']['source_identity'] ?? '');
            if (str_starts_with($identity, 'ERP_FZ06:')
                || (Schema::hasTable('finance_fz06_lifecycle_links')
                    && DB::table('finance_fz06_lifecycle_links')->where('general_posting_id',$id)
                        ->where('stage','!=','BUYER_PAYMENT_TREASURY')->exists())) {
                throw new InvalidArgumentException('FZ06 HOLD: jurnal antar-PT menunggu sertifikasi kedua PT; POST GL ditolak.');
            }
            return $f15->postOne($id,$userId,$expectedFingerprint);
        }
        return DB::transaction(function()use($id,$userId,$expectedFingerprint):array{
            $g=$this->posting($id,true);
            if (($this->decode($g->metadata)['posting_mode'] ?? '') === 'V11_NATIVE_SNAPSHOT') {
                throw new InvalidArgumentException('HF03-A: V11 native GP hanya DRAFT; POST GL menunggu cutover single-writer HF03-B.');
            }
            if ($expectedFingerprint!==null && !hash_equals((string)$g->source_fingerprint,$expectedFingerprint)) {
                throw new InvalidArgumentException('Versi draft berubah. Refresh halaman sebelum POST.');
            }
            if($g->status==='POSTED'){
                $link=DB::table('finance_general_posting_journals')->where('general_posting_id',$id)->where('posting_version',$g->posting_version)->first();
                return ['id'=>$id,'status'=>'POSTED','posting_version'=>(int)$g->posting_version,'journal_entry_id'=>$link?->journal_entry_id,'journal_no'=>$link?->journal_no,'idempotent'=>true];
            }
            if($g->status!=='DRAFT')throw new InvalidArgumentException('Hanya General Posting DRAFT yang dapat diposting.');
            // ERP-FZ06:STAGE-POST-HOLD — never turn an uncertified cross-PT draft into GL.
            $fz06Identity = (string)($this->decode($g->metadata)['v11_i10']['source_identity'] ?? '');
            if (str_starts_with($fz06Identity,'ERP_FZ06:')
                || (Schema::hasTable('finance_fz06_lifecycle_links')
                    && DB::table('finance_fz06_lifecycle_links')->where('general_posting_id',$id)
                        ->where('stage','!=','BUYER_PAYMENT_TREASURY')->exists())) {
                throw new InvalidArgumentException('FZ06 HOLD: jurnal antar-PT menunggu sertifikasi kedua PT; POST GL ditolak.');
            }
            // ERP-FZ05:PO-POST-HOLD — an approved PO is only an estimate, not GR evidence.
            $fz05Identity = (string) ($this->decode($g->metadata)['v11_i10']['source_identity'] ?? '');
            if (str_starts_with($fz05Identity, 'ERP_FZ05:STOCK_REQUEST_PO_ACCRUAL:')
                || (Schema::hasTable('finance_fz05_purchasing_po_links')
                    && DB::table('finance_fz05_purchasing_po_links')
                        ->where('general_posting_id', $id)->where('source_type','STOCK_REQUEST')->exists())) {
                throw new InvalidArgumentException('FZ05 HOLD: PO accrual masih estimasi; GL POST menunggu rekonsiliasi dispatch, GR dan sertifikasi FZ06.');
            }
            // ERP_RA_V1_I20E: cancelled source-linked GP cannot bypass control via General Posting.
            if (Schema::hasTable('erp_ra_i20e_gp_controls')
                && DB::table('erp_ra_i20e_gp_controls')->where('general_posting_id', $id)
                    ->where('control_status', 'CANCELLED')->exists()) {
                throw new InvalidArgumentException('Draft dibatalkan di Purchasing Posting. Pulihkan sebelum POST.');
            }
            // ERP-RA HF05: all Policy B drafts are non-postable pending separate HF06 signoff.
            // Covers standard, V11 and bulk General Posting POST entrypoints.
            $hf05Identity = (string) ($this->decode($g->metadata)['v11_i10']['source_identity'] ?? '');
            if (str_starts_with($hf05Identity, 'ERP_RA_HF05:POLICY_B:')
                || (Schema::hasTable('erp_ra_i11_hf05_gp_links')
                    && DB::table('erp_ra_i11_hf05_gp_links')->where('general_posting_id', $id)->exists())) {
                \App\Services\ErpRaV1\ErpRaV1I11Hf06bControlledPostingService::assertBatchAuthorization($g, $userId);
            }
                        // ERP_RA_V1_I20D: accrual adjustment, tax, clearing, shortfall/surplus and reimburse.
            $i20dIdentity = (string) ($this->decode($g->metadata)['v11_i10']['source_identity'] ?? '');
            if (str_starts_with($i20dIdentity, 'ERP_RA_I20D:')
                || (Schema::hasTable('erp_ra_i20d_gp_links')
                    && DB::table('erp_ra_i20d_gp_links')->where('general_posting_id', $id)->exists())) {
                \App\Services\ErpRaV1\ErpRaV1I20fControlledPostingService::assertContext($g, $userId); // ERP_RA_V1_I20F gate 3
            }
            // ERP_RA_V1_I20C: payment is a DRAFT pending independent bank/period/GL gate.
            $i20cIdentity = (string) ($this->decode($g->metadata)['v11_i10']['source_identity'] ?? '');
            if (str_starts_with($i20cIdentity, 'ERP_RA_I20C:')
                || (Schema::hasTable('erp_ra_i20c_transfer_gp_links')
                    && DB::table('erp_ra_i20c_transfer_gp_links')->where('general_posting_id', $id)->exists())) {
                \App\Services\ErpRaV1\ErpRaV1I20fControlledPostingService::assertContext($g, $userId); // ERP_RA_V1_I20F gate 2
            }
            // ERP_RA_V1_I20B: PO issuance creates an estimate DRAFT, not earned cost.
            $i20bIdentity = (string) ($this->decode($g->metadata)['v11_i10']['source_identity'] ?? '');
            if (str_starts_with($i20bIdentity, 'ERP_RA_I20B:PO_ACCRUAL:')
                || (Schema::hasTable('erp_ra_i20b_po_accrual_links')
                    && DB::table('erp_ra_i20b_po_accrual_links')->where('general_posting_id', $id)->exists())) {
                \App\Services\ErpRaV1\ErpRaV1I20fControlledPostingService::assertContext($g, $userId); // ERP_RA_V1_I20F gate 1
            }
            if(in_array(strtoupper((string)$g->source_code),self::DRAFT_ONLY_SOURCE_CODES,true))throw new InvalidArgumentException('General Posting realisasi Purchasing adalah draft mapping/preview dan tidak boleh dipost manual. Posting liability dilakukan melalui flow Invoice/AP.');
            $template=$this->generalTemplate((string)$g->template_id,(string)$g->company_code,$g->outlet_id?(string)$g->outlet_id:null,(string)$g->marking);
            if(!hash_equals((string)$g->source_fingerprint,$this->fingerprint($g,$template)))throw new InvalidArgumentException('Source/Template General Posting berubah. Klik Refresh sebelum POST.');
            $preview=$this->previewOne($id);
            if(empty($preview['balanced']))throw new InvalidArgumentException('General Posting tidak balance.');
            // I10: no PT CoA bridge drift or legacy-account substitution may reach the GL.
            if (isset($this->decode($g->metadata)['v11_i10'])) {
                app(\App\Services\ErpV11\I10GeneralPostingBridgeService::class)->assertPersisted($g,$preview['lines']);
            }
            // C03: legacy GP must also be backed by current POS evidence.
            app(FinancePosFreshnessC03::class)->assertLegacyGp($g);
            // I11: never create a second sales journal for the same recon/marking.
            app(\App\Services\ErpV11\I11SalesReconciliationService::class)->beforeGeneralPost($g);
            app(\App\Services\ErpV11\I12SettlementService::class)->beforeGeneralPost($g);
            // ERP V11 I13: source-backed payroll obligations must match HR snapshot.
            app(\App\Services\ErpV11\I13PayrollAccrualService::class)->beforeGeneralPost($g);
            // ERP V11 I14: PRv2/reimburse lifecycle and anti-double-post guard.
            app(\App\Services\ErpV11\I14FundExpensePostingService::class)->beforeGeneralPost($g);
            // ERP V11 I15: intercompany Stock Request lifecycle guard and audit.
            app(\App\Services\ErpV11\I15StockRequestIntercompanyService::class)->beforeGeneralPost($g);
            app(\App\Services\ErpV11\I16OutletShoppingPostingService::class)->beforeGeneralPost($g);
            app(\App\Services\ErpV11\I17HppCategoryPostingService::class)->beforeGeneralPost($g);
            app(\App\Services\ErpV11\I18PettyCashPostingService::class)->beforeGeneralPost($g);
            $version=(int)$g->posting_version+1;$journalKey='GENERAL:'.$g->source_key.':V'.$version;if(strlen($journalKey)>191)throw new InvalidArgumentException('Journal source key terlalu panjang.');
            $journalId=$this->journalService->createDraft([
                'journal_date'=>(string)$g->journal_date,'business_date'=>(string)$g->business_date,'company_code'=>(string)$g->company_code,
                'outlet_id'=>$g->outlet_id?(string)$g->outlet_id:null,'marking'=>(string)$g->marking,'source_type'=>'GENERAL','source_id'=>(string)$g->id,
                'source_key'=>$journalKey,'reference_no'=>$g->reference_no?(string)$g->reference_no:(string)$g->posting_no,'description'=>(string)$g->description,
                'source_meta'=>['general_posting_id'=>(string)$g->id,'posting_no'=>(string)$g->posting_no,'source_key'=>(string)$g->source_key,'source_code'=>(string)$g->source_code,
                    'template_id'=>(string)$template->id,'template_code'=>(string)$template->code,'posting_version'=>$version,'metadata'=>$this->decode($g->metadata)],
            ],$preview['lines'],$userId);
            $this->journalService->post($journalId,$userId);$journalNo=(string)DB::table('finance_journal_entries')->where('id',$journalId)->value('journal_no');
            DB::table('finance_general_posting_journals')->insert(['id'=>(string)Str::ulid(),'general_posting_id'=>$id,'posting_version'=>$version,'journal_entry_id'=>$journalId,'journal_no'=>$journalNo,'posted_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
            DB::table('finance_general_postings')->where('id',$id)->update(['status'=>'POSTED','posting_version'=>$version,'posted_at'=>now(),'posted_by_user_id'=>$userId,'updated_by_user_id'=>$userId,'updated_at'=>now()]);
            // I11: update reconciliation history inside this GL transaction, never asynchronously.
            app(\App\Services\ErpV11\I11SalesReconciliationService::class)->afterGeneralPost($g,$journalId,$journalNo,$userId);
            app(\App\Services\ErpV11\I12SettlementService::class)->afterGeneralPost($g,$journalId,$userId);
            // ERP V11 I13: payroll GL posting finalized atomically.
            app(\App\Services\ErpV11\I13PayrollAccrualService::class)->afterGeneralPost($g,$journalId,$userId);
            // ERP V11 I14: PRv2/reimburse lifecycle and anti-double-post guard.
            app(\App\Services\ErpV11\I14FundExpensePostingService::class)->afterGeneralPost($g,$journalId,$userId);
            // ERP V11 I15: intercompany Stock Request lifecycle guard and audit.
            app(\App\Services\ErpV11\I15StockRequestIntercompanyService::class)->afterGeneralPost($g,$journalId,$userId);
            app(\App\Services\ErpV11\I16OutletShoppingPostingService::class)->afterGeneralPost($g,$journalId,$userId);
            app(\App\Services\ErpV11\I17HppCategoryPostingService::class)->afterGeneralPost($g,$journalId,$userId);
            app(\App\Services\ErpV11\I18PettyCashPostingService::class)->afterGeneralPost($g,$journalId,$userId);
            return ['id'=>$id,'status'=>'POSTED','posting_version'=>$version,'journal_entry_id'=>$journalId,'journal_no'=>$journalNo,'idempotent'=>false];
        },3);
    }

    public function bulkPost(array $ids,?string $userId): array
    {
        $result=[];foreach($this->limitedIds($ids) as $id){try{$result[]=['id'=>$id,'ok'=>true,'result'=>$this->postOne($id,$userId),'error'=>null];}catch(Throwable $e){$result[]=['id'=>$id,'ok'=>false,'result'=>null,'error'=>$e->getMessage()];}}
        return ['items'=>$result,'success_count'=>collect($result)->where('ok',true)->count(),'failed_count'=>collect($result)->where('ok',false)->count()];
    }

    public function reopen(string $id,string $reason,?string $userId,?string $localReversalDate=null): void
    {
        $f15 = app(FinanceF15ALocalGpWriterService::class);
        if ($f15->isActive()) {
            // Local pilot requires an explicitly selected reversal date. A caller
            // that omits it is blocked; do not infer a possibly locked period.
            $f15->reopen($id,$reason,$userId,(string)$localReversalDate);
            return;
        }
        DB::transaction(function()use($id,$reason,$userId):void{
            $g=$this->posting($id,true);\App\Services\ErpRaV1\ErpRaV1I11Hf06bControlledPostingService::assertNoSingleLegReopen($id);
            \App\Services\ErpRaV1\ErpRaV1I20fControlledPostingService::assertNoSingleLegReopen($id); // ERP_RA_V1_I20F batch reversal
            if($g->status!=='POSTED')throw new InvalidArgumentException('Hanya General Posting POSTED yang dapat di-unpost.');
            $link=DB::table('finance_general_posting_journals')->where('general_posting_id',$id)->where('posting_version',$g->posting_version)->lockForUpdate()->first();if(!$link)throw new InvalidArgumentException('Journal history General Posting tidak ditemukan.');
            if($link->reversal_journal_id){DB::table('finance_general_postings')->where('id',$id)->update(['status'=>'DRAFT','posted_at'=>null,'posted_by_user_id'=>null,'updated_at'=>now()]);return;}
            $this->assertReconciliationSettlementReversalAllowed((string)$link->journal_entry_id);
            app(\App\Services\ErpV11\I11SalesReconciliationService::class)->beforeGeneralReopen($g,(string)$link->journal_entry_id);
            app(\App\Services\ErpV11\I12SettlementService::class)->assertReconciliationReopenAllowed($g);
            // ERP V11 I13: reverse payments before salary accrual.
            app(\App\Services\ErpV11\I13PayrollAccrualService::class)->beforeGeneralReopen($g);
            // ERP V11 I14: PRv2/reimburse lifecycle and anti-double-post guard.
            app(\App\Services\ErpV11\I14FundExpensePostingService::class)->beforeGeneralReopen($g);
            // ERP V11 I15: intercompany Stock Request lifecycle guard and audit.
            app(\App\Services\ErpV11\I15StockRequestIntercompanyService::class)->beforeGeneralReopen($g);
            app(\App\Services\ErpV11\I16OutletShoppingPostingService::class)->beforeGeneralReopen($g);
            app(\App\Services\ErpV11\I17HppCategoryPostingService::class)->beforeGeneralReopen($g);
            app(\App\Services\ErpV11\I18PettyCashPostingService::class)->beforeGeneralReopen($g);
            $originalDate=(string)(DB::table('finance_journal_entries')->where('id',$link->journal_entry_id)->value('journal_date')?:$g->journal_date);
            $reversalId=$this->journalService->reverse((string)$link->journal_entry_id,$originalDate,$reason,$userId);$reversalNo=(string)DB::table('finance_journal_entries')->where('id',$reversalId)->value('journal_no');
            DB::table('finance_general_posting_journals')->where('id',$link->id)->update(['reversal_journal_id'=>$reversalId,'reversal_journal_no'=>$reversalNo,'reversed_at'=>now(),'updated_at'=>now()]);
            DB::table('finance_general_postings')->where('id',$id)->update(['status'=>'DRAFT','posted_at'=>null,'posted_by_user_id'=>null,'reopened_at'=>now(),'reopened_by_user_id'=>$userId,'reopen_reason'=>$reason,'updated_by_user_id'=>$userId,'updated_at'=>now()]);
            app(\App\Services\ErpV11\I11SalesReconciliationService::class)->afterGeneralReopen($g,(string)$link->journal_entry_id,$reversalId,$reversalNo);
            app(\App\Services\ErpV11\I12SettlementService::class)->afterGeneralReopen($g,$reversalId,$userId);
            // ERP V11 I13: reconstruct outstanding after reversal.
            app(\App\Services\ErpV11\I13PayrollAccrualService::class)->afterGeneralReopen($g,$reversalId,$userId);
            // ERP V11 I14: PRv2/reimburse lifecycle and anti-double-post guard.
            app(\App\Services\ErpV11\I14FundExpensePostingService::class)->afterGeneralReopen($g,$reversalId,$userId);
            // ERP V11 I15: intercompany Stock Request lifecycle guard and audit.
            app(\App\Services\ErpV11\I15StockRequestIntercompanyService::class)->afterGeneralReopen($g,$reversalId,$userId);
            app(\App\Services\ErpV11\I16OutletShoppingPostingService::class)->afterGeneralReopen($g,$reversalId,$userId);
            app(\App\Services\ErpV11\I17HppCategoryPostingService::class)->afterGeneralReopen($g,$reversalId,$userId);
            app(\App\Services\ErpV11\I18PettyCashPostingService::class)->afterGeneralReopen($g,$reversalId,$userId);
        },3);
    }

    private function assertReconciliationSettlementReversalAllowed(string $journalId): void
    {
        if (! Schema::hasTable('finance_journal_entries')
            || ! Schema::hasTable('finance_settlement_sources')
            || ! Schema::hasTable('finance_settlements')) {
            return;
        }

        $sourceType = strtoupper((string) DB::table('finance_journal_entries')->where('id', $journalId)->value('source_type'));
        if ($sourceType !== 'RECONCILIATION') {
            return;
        }

        $blocked = DB::table('finance_settlement_sources as s')
            ->join('finance_settlements as t', 't.settlement_source_id', '=', 's.id')
            ->where('s.source_journal_entry_id', $journalId)
            ->whereIn('t.status', ['DRAFT', 'POSTED'])
            ->exists();

        if ($blocked) {
            throw new InvalidArgumentException('Reconciliation sudah memiliki Settlement DRAFT/POSTED. Hapus/reversal Settlement terlebih dahulu.');
        }
    }

    public function destroyDraft(string $id): void
    {
        DB::transaction(function()use($id):void{
            $g=$this->posting($id,true);
            if($g->status!=='DRAFT')throw new InvalidArgumentException('Hanya DRAFT yang dapat dihapus. Unpost terlebih dahulu bila masih POSTED.');
            $hasHistory=DB::table('finance_general_posting_journals')->where('general_posting_id',$id)->exists();
            if($hasHistory || (int)$g->posting_version > 0){
                throw new InvalidArgumentException('General Posting yang sudah memiliki histori GL tidak boleh dihapus karena akan memutus lineage accounting. Biarkan sebagai DRAFT setelah Unpost.');
            }
            // ERP-FZ06:STAGE-DELETE-HOLD — source lineage cannot be physically deleted.
            if (Schema::hasTable('finance_fz06_lifecycle_links')
                && DB::table('finance_fz06_lifecycle_links')->where('general_posting_id',$id)
                    ->where('stage','!=','BUYER_PAYMENT_TREASURY')->exists()) {
                throw new InvalidArgumentException('FZ06 GP sumber terkunci: audit/reconcile dulu, jangan hapus fisik.');
            }
            // ERP-FZ05:PO-DELETE-HOLD — preserve source lineage and draft hold across retries.
            if (Schema::hasTable('finance_fz05_purchasing_po_links')
                && DB::table('finance_fz05_purchasing_po_links')
                    ->where('general_posting_id', $id)->exists()) {
                throw new InvalidArgumentException('GP accrual PO FZ05 terkait sumber Stock Request; hapus/cancel hanya melalui rekonsiliasi FZ06.');
            }
            // ERP_RA_V1_I20E: physical deletion would orphan immutable Purchasing GP links.
            foreach (['erp_ra_i20b_po_accrual_links','erp_ra_i20c_transfer_gp_links','erp_ra_i20d_gp_links'] as $t) {
                if (Schema::hasTable($t) && DB::table($t)->where('general_posting_id', $id)->exists()) {
                    throw new InvalidArgumentException('GP Purchasing terhubung ke dokumen sumber. Gunakan Batalkan Draft di Purchasing Posting, bukan Hapus.');
                }
            }
            // I11 linkage is restrictive; only never-posted draft can release reconciliation.
            app(FinanceF07SettlementDraftService::class)->beforeGeneralDelete($g);
            app(\App\Services\ErpV11\I11SalesReconciliationService::class)->beforeGeneralDelete($g);
            app(\App\Services\ErpV11\I12SettlementService::class)->beforeGeneralDelete($g);
            // ERP V11 I13: release never-posted payroll reservations.
            app(\App\Services\ErpV11\I13PayrollAccrualService::class)->beforeGeneralDelete($g);
            // ERP V11 I14: PRv2/reimburse lifecycle and anti-double-post guard.
            app(\App\Services\ErpV11\I14FundExpensePostingService::class)->beforeGeneralDelete($g);
            // ERP V11 I15: intercompany Stock Request lifecycle guard and audit.
            app(\App\Services\ErpV11\I15StockRequestIntercompanyService::class)->beforeGeneralDelete($g);
            app(\App\Services\ErpV11\I16OutletShoppingPostingService::class)->beforeGeneralDelete($g);
            app(\App\Services\ErpV11\I17HppCategoryPostingService::class)->beforeGeneralDelete($g);
            app(\App\Services\ErpV11\I18PettyCashPostingService::class)->beforeGeneralDelete($g);
            DB::table('finance_general_postings')->where('id',$id)->delete();
        },3);
    }

    public function generalPostingByJournal(string $journalId): ?object
    {
        return DB::table('finance_general_posting_journals as l')->join('finance_general_postings as g','g.id','=','l.general_posting_id')->where('l.journal_entry_id',$journalId)->first(['g.*','l.id as link_id']);
    }

    private function generalTemplate(string $id,string $company,?string $outlet,string $marking): object
    {
        $t=DB::table('finance_posting_templates')->where('id',$id)->where('source_type','GENERAL')->where('is_active',true)->whereNull('deleted_at')->first();if(!$t)throw new InvalidArgumentException('Jurnal Template GENERAL tidak ditemukan/aktif.');
        if($t->company_code&&strtoupper((string)$t->company_code)!==$company)throw new InvalidArgumentException('Template GENERAL tidak sesuai PT.');if($t->outlet_id&&(string)$t->outlet_id!==(string)$outlet)throw new InvalidArgumentException('Template GENERAL tidak sesuai outlet.');if($t->marking&&strtoupper((string)$t->marking)!==$marking)throw new InvalidArgumentException('Template GENERAL tidak sesuai marking.');return $t;
    }

    private function systemTemplate(): object
    {
        $q=DB::table('finance_posting_templates')->where('source_type','GENERAL')->where('is_active',true)->whereNull('deleted_at');
        if(DB::getSchemaBuilder()->hasColumn('finance_posting_templates','system_key'))$q->where(fn($x)=>$x->where('system_key',self::AUTO_TEMPLATE_KEY)->orWhere('code',self::AUTO_TEMPLATE_CODE));else $q->where('code',self::AUTO_TEMPLATE_CODE);
        $t=$q->first();if(!$t)throw new InvalidArgumentException('System template General Posting AUTO belum tersedia. Jalankan migration Finance Unified Posting F01.');return $t;
    }

    private function fingerprint(object $g,object $template): string
    {
        $meta=$this->decode($g->metadata);
        $lines=$this->isSnapshot($g)?($meta['snapshot_lines']??[]):DB::table('finance_posting_template_lines')->where('template_id',$template->id)->orderBy('sort_order')->get(['account_id','side','amount_formula','memo_template','updated_at'])->map(fn($r)=>(array)$r)->all();
        return hash('sha256',json_encode(['source_key'=>$g->source_key,'source_code'=>$g->source_code,'reference_no'=>$g->reference_no,'company_code'=>$g->company_code,'outlet_id'=>$g->outlet_id,'marking'=>$g->marking,
            'business_date'=>$g->business_date,'journal_date'=>$g->journal_date,'description'=>$g->description,'amount'=>$g->amount,'subtotal'=>$g->subtotal,'tax'=>$g->tax,'discount'=>$g->discount,'rounding'=>$g->rounding,'mdr'=>$g->mdr,'admin_fee'=>$g->admin_fee,'payable'=>$g->payable,'metadata'=>$g->metadata,
            'template_id'=>$template->id,'template_updated_at'=>$template->updated_at,'posting_lines'=>$lines],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }

    private function snapshotLines(array $lines): array
    {
        $result=[];$debit=0.0;$credit=0.0;
        foreach(array_values($lines) as $index=>$line){$account=trim((string)($line['account_id']??''));if($account==='')throw new InvalidArgumentException('AUTO General Posting memiliki baris tanpa account_id.');$coa=DB::table('finance_chart_of_accounts')->where('id',$account)->where('is_active',true)->where('is_postable',true)->first(['id']);if(!$coa)throw new InvalidArgumentException('COA AUTO General Posting tidak aktif/postable.');$d=round((float)($line['debit']??0),2);$c=round((float)($line['credit']??0),2);if(($d>0&&$c>0)||($d<=0&&$c<=0))throw new InvalidArgumentException('Setiap baris AUTO General Posting harus tepat salah satu DEBIT/CREDIT.');$result[]=['account_id'=>$account,'debit'=>$d,'credit'=>$c,'description'=>trim((string)($line['description']??''))?:('Auto posting line '.($index+1))];$debit+=$d;$credit+=$c;}
        if(count($result)<2)throw new InvalidArgumentException('AUTO General Posting minimal mempunyai 2 baris.');$debit=round($debit,2);$credit=round($credit,2);if(abs($debit-$credit)>0.01)throw new InvalidArgumentException("AUTO General Posting tidak balance. Debit {$debit}, Credit {$credit}.");return $result;
    }

    private function snapshotPreview(array $lines): array
    {
        $normalized=$this->snapshotLines($lines);$accounts=DB::table('finance_chart_of_accounts')->whereIn('id',collect($normalized)->pluck('account_id'))->get(['id','code','name'])->keyBy('id');
        return collect($normalized)->map(function($l)use($accounts){$a=$accounts->get($l['account_id']);return $l+['account_code'=>(string)($a->code??''),'account_name'=>(string)($a->name??'')];})->all();
    }

    /** No finance_chart_of_accounts access on the native V11 line path. */
    private function nativeV11Lines(string $company, array $lines): array
    {
        if (!in_array($company, ['BKJB', 'MDMF'], true) || count($lines) < 2 || count($lines) > 100) {
            throw new InvalidArgumentException('GP V11 membutuhkan 2–100 baris untuk PT BKJB/MDMF.');
        }
        $result = []; $totalDebit = 0; $totalCredit = 0;
        foreach (array_values($lines) as $i => $line) {
            if (!is_array($line)) throw new InvalidArgumentException('Baris V11 harus array.');
            $id = trim((string) ($line['v11_coa_id'] ?? ''));
            $exists = DB::table('finance_v11_company_coas')
                ->where('id', $id)->where('company_code', $company)
                ->where('is_active', true)->where('is_postable', true)
                ->where('is_header', false)->exists();
            if (!$exists) throw new InvalidArgumentException('Baris '.($i + 1).': COA V11 tidak valid/aktif dalam PT.');
            $money = function (mixed $value): int {
                $text = trim((string) $value);
                if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $text)) {
                    throw new InvalidArgumentException('Nominal V11 harus tepat dua desimal dan non-negatif.');
                }
                [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '');
                return ((int) $whole) * 100 + (int) str_pad($fraction, 2, '0');
            };
            $d = $money($line['debit'] ?? '0');
            $c = $money($line['credit'] ?? '0');
            if (($d > 0 && $c > 0) || ($d === 0 && $c === 0)) {
                throw new InvalidArgumentException('Baris V11 wajib satu sisi debit atau credit.');
            }
            $result[] = ['v11_coa_id' => $id, 'debit' => round($d / 100, 2),
                'credit' => round($c / 100, 2),
                'description' => trim((string) ($line['description'] ?? '')) ?: 'Draft V11 '.($i + 1)];
            $totalDebit += $d; $totalCredit += $c;
        }
        if ($totalDebit <= 0 || $totalDebit !== $totalCredit) {
            throw new InvalidArgumentException('GP V11 tidak balance tepat hingga sen.');
        }
        return $result;
    }

    private function nativeV11Preview(string $company, array $lines): array
    {
        $normalized = $this->nativeV11Lines($company, $lines);
        $ids = array_column($normalized, 'v11_coa_id');
        $accounts = DB::table('finance_v11_company_coas')
            ->where('company_code', $company)->whereIn('id', $ids)
            ->get(['id', 'code', 'name', 'account_type', 'normal_balance'])->keyBy('id');
        return array_map(static function (array $line) use ($accounts): array {
            $account = $accounts->get($line['v11_coa_id']);
            return $line + [
                // For display compatibility only. Never send to legacy journal writer.
                'account_id' => $line['v11_coa_id'],
                'account_code' => (string) $account->code,
                'account_name' => (string) $account->name,
                'account_type' => (string) $account->account_type,
                'normal_balance' => (string) $account->normal_balance,
                'coa_system' => 'V11',
            ];
        }, $normalized);
    }

    private function isSnapshot(object $g): bool{return in_array(strtoupper((string)($this->decode($g->metadata)['posting_mode']??'')),['SNAPSHOT','V11_NATIVE_SNAPSHOT'],true);}
    private function decorate(array $row): array{$m=$this->decode($row['metadata']??null);$row['posting_origin']=strtoupper((string)($m['posting_origin']??'MANUAL'));$row['posting_mode']=strtoupper((string)($m['posting_mode']??'TEMPLATE'));$row['source_module']=$m['source_module']??$row['source_code']??null;$row['source_identity']=$m['source_identity']??null;$row['is_auto']=$row['posting_origin']==='AUTO';$row['is_snapshot']=in_array($row['posting_mode'],['SNAPSHOT','V11_NATIVE_SNAPSHOT'],true);$row['can_correct_snapshot']=($row['status']??null)==='DRAFT'&&$row['posting_mode']!=='V11_NATIVE_SNAPSHOT';$row['can_edit_lines']=$row['can_correct_snapshot'];$row['posting_category']=$m['posting_category']??($m['v11_i10']['category']??'OTHER');$row['can_delete_draft']=($row['status']??null)==='DRAFT'&&(int)($row['posting_version']??0)===0;$row['corrections']=$m['corrections']??[];return $row;}
    private function templateContext(object $g): array{return ['amount'=>(float)$g->amount,'subtotal'=>(float)$g->subtotal,'tax'=>(float)$g->tax,'discount'=>(float)$g->discount,'rounding'=>(float)$g->rounding,'mdr'=>(float)$g->mdr,'admin_fee'=>(float)$g->admin_fee,'payable'=>(float)$g->payable,'cogs'=>0,'payroll'=>0,'description'=>(string)$g->description,'reference_no'=>(string)($g->reference_no??''),'source_code'=>(string)$g->source_code,'company_code'=>(string)$g->company_code,'outlet_id'=>$g->outlet_id?(string)$g->outlet_id:null,'marking'=>(string)$g->marking];}
    private function context(array $data): array{$amount=round((float)($data['amount']??0),2);if($amount<=0)throw new InvalidArgumentException('Amount harus lebih besar dari 0.');$result=['amount'=>$amount];foreach(['subtotal','tax','discount','rounding','mdr','admin_fee','payable'] as $k)$result[$k]=round((float)($data[$k]??($k==='subtotal'||$k==='payable'?$amount:0)),2);return $result;}
    private function posting(string $id,bool $lock=false):object{$q=DB::table('finance_general_postings')->where('id',$id);if($lock)$q->lockForUpdate();$g=$q->first();if(!$g)throw new InvalidArgumentException('General Posting tidak ditemukan.');return $g;}
    private function postingNo(string $date,string $id):string{return 'GEN-'.str_replace('-','',$date).'-'.strtoupper(substr($id,-8));}
    private function sourceCode(mixed $v):string{$v=$this->systemSourceCode($v);if(in_array($v,self::RESERVED_SOURCE_CODES,true))throw new InvalidArgumentException("Source code {$v} adalah source khusus dan tidak dapat dibuat manual. Auto-generated source tetap akan tampil di General Posting.");return $v;}
    private function systemSourceCode(mixed $v):string{$v=strtoupper(trim((string)$v));if($v===''||!preg_match('/^[A-Z0-9][A-Z0-9_-]{1,39}$/',$v))throw new InvalidArgumentException('Source code wajib 2-40 karakter A-Z/0-9/_/-.');return $v;}
    private function marking(mixed $v):string{$v=strtoupper(trim((string)$v));if(!in_array($v,FinanceScopeResolver::MARKINGS,true))throw new InvalidArgumentException('Marking harus MARKING atau UNMARKING.');return $v;}
    private function nullable(mixed $v):?string{$v=trim((string)($v??''));return $v===''?null:$v;}
    private function normalizeIds(array $ids):array{return array_values(array_unique(array_filter(array_map(fn($v)=>trim((string)$v),$ids))));}
    private function limitedIds(array $ids):array{$ids=$this->normalizeIds($ids);if(!$ids)throw new InvalidArgumentException('Pilih minimal satu General Posting.');if(count($ids)>100)throw new InvalidArgumentException('Bulk maksimal 100 dokumen sekali proses.');return $ids;}
    private function decode(mixed $v):array{if(is_array($v))return $v;if(!is_string($v)||trim($v)==='')return [];$d=json_decode($v,true);return is_array($d)?$d:[];}
}
