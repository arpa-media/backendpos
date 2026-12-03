<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\PurchasingV2\FundRequestV2;
use App\Models\PurchasingV2\FundRequestV2Event;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * I17 bounded, read-only monitor. Never aggregates before per-request Access Matrix checks.
 * Cursor marks the last scanned (not last visible) row to avoid loops over hidden rows.
 */
final class FundRequestV2MonitorService
{
    public function __construct(private readonly FundRequestV2MatrixAccessService $matrix) {}

    public function listing(User $actor, array $filter, bool $launcherAccess = false, ?array $reviewCompanies = [], ?array $v8I06ReviewPairs = null): array
    {
        $this->enabled($launcherAccess);
        $filter = $this->normalize($filter);
        $take = $filter['page_size'];
        $scanLimit = max($take, (int) config('purchasing_v2_i17.scan_limit', 160));
        $query = FundRequestV2::query()->select([
            'id', 'request_number', 'mode', 'category_code', 'source_chamber',
            'filter_chamber', 'approval_chamber', 'scope_type', 'company_code', 'outlet_id',
            'requester_user_id', 'requester_name_snapshot', 'requester_nisj_snapshot',
            'status', 'created_at', 'updated_at', 'submitted_at',
        ]);
        // List only member PT rows or the actor's OWN requests. A new user
        // with an HR PT assignment but no legacy v17 membership can still find
        // their own scoped records; the per-record matrix policy MUST pass.
        // Admin/default still requires explicit document-level View grants.
        $companies = $this->eligibleCompanies($actor);
        if ($companies !== null) {
            $userId = (string) $actor->getKey();
            $query->where(static function ($q) use ($companies, $userId): void {
                if ($companies) {
                    $q->whereIn('company_code', $companies)
                        ->orWhere('requester_user_id', $userId);
                } else {
                    $q->where('requester_user_id', $userId);
                }
            });
        }
        // Sargable DATETIME range: allows a conventional created_at index,
        // unlike WHERE DATE(created_at), without losing the final day's rows.
        $toExclusive = CarbonImmutable::createFromFormat('!Y-m-d', $filter['date_to'], 'Asia/Makassar')
            ->addDay()->toDateString();
        $query->where('created_at', '>=', $filter['date_from'] . ' 00:00:00')
            ->where('created_at', '<', $toExclusive . ' 00:00:00');
        foreach (['company_code', 'source_chamber', 'category_code', 'mode', 'status', 'scope_type'] as $key) {
            if ($filter[$key] !== '') $query->where($key, $filter[$key]);
        }
        if ($filter['outlet_id'] !== '') $query->where('outlet_id', $filter['outlet_id']);
        // ERP-FIX-PR-I10: classify by a real, issued PO row BEFORE cursor/limit.
        // Do not use only current request status: it keeps changing after PO_ISSUED.
        if (($filter['document_stage'] ?? '') !== '') {
            if (!Schema::hasTable('pur_v2_purchase_orders')) {
                throw new DomainException('I10: Tabel Purchase Order belum siap. Daftar PR/PO tidak dapat diverifikasi.');
            }
            $issuedPo = static function ($po): void {
                $po->selectRaw('1')->from('pur_v2_purchase_orders as i10_po')
                    ->whereColumn('i10_po.request_id', 'pur_v2_requests.id')
                    ->whereNotNull('i10_po.order_number')
                    ->where('i10_po.order_number', '<>', '')
                    ->whereNotNull('i10_po.issued_at')
                    ->whereColumn('i10_po.company_code', 'pur_v2_requests.company_code'); // ERP_RA_V1_I19B
            };
            if ($filter['document_stage'] === 'PRE_PO') {
                $query->whereNotExists($issuedPo);
            } elseif ($filter['document_stage'] === 'PO_ISSUED') {
                $query->whereExists($issuedPo); // existing generic PO reader preserved
            } else {
                // ERP_RA_V1_I19B: SQL partition before cursor, scan-limit and Matrix checks.
                $postRelease = \App\Domain\PurchasingV2\FundRequestV2I13EvidenceReleasePolicy::POST_RELEASE_STATES;
                $query->whereExists($issuedPo)->where('mode', 'PENGAJUAN');
                if ($filter['document_stage'] === 'POST_RELEASE') $query->whereIn('status', $postRelease);
                else $query->whereNotIn('status', $postRelease);
            }
        }
        if ($filter['mine_only']) {
            $query->where('requester_user_id', (string) $actor->getKey());
        } elseif ($v8I06ReviewPairs !== null) {
            // ERP V11 I02: only active ADMIN/DEFAULT with explicit self-approval
            // enabled may include own documents in Review Chamber. Everyone else
            // retains the no-self review prefilter, and exact Matrix pairs apply.
            if (!(app(FundRequestV2V7I03DataScopeService::class)->isAdmin($actor)
                && (bool) config('erp_v11_i02.admin_self_approval_enabled', false))) {
                $query->where('requester_user_id', '<>', (string) $actor->getKey());
            }
            if (!$v8I06ReviewPairs) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where(static function ($outer) use ($v8I06ReviewPairs): void {
                    foreach ($v8I06ReviewPairs as $pair) {
                        $outer->orWhere(static fn ($inner) => $inner
                            ->where('company_code', $pair['company_code'])
                            ->where('source_chamber', $pair['chamber_code']));
                    }
                });
            }
        } elseif ($launcherAccess) {
            // Admin can review within this chamber; Executive can review only
            // explicitly assigned company/chamber pairs. Everyone else sees
            // only their own documents. Never trust a browser mine_only flag.
            $query->where(static function ($q) use ($actor, $reviewCompanies): void {
                $q->where('requester_user_id', (string) $actor->getKey());
                if ($reviewCompanies === null) $q->orWhereNotNull('company_code');
                elseif ($reviewCompanies) $q->orWhereIn('company_code', $reviewCompanies);
            });
        }
        // ERP-FIX-PR-I10-HF01: PO-number search, never client-side page trimming.
        if (in_array(($filter['document_stage'] ?? ''), ['PO_ISSUED', 'PO_ACTIVE', 'POST_RELEASE'], true) && $filter['search'] !== '') {
            $term = $filter['search'];
            $query->where(static function ($q) use ($term): void {
                $q->where('request_number', 'like', $term . '%');
                if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $term)) {
                    $q->orWhere('id', $term);
                }
                $q->orWhereExists(static function ($po) use ($term): void {
                    $po->selectRaw('1')->from('pur_v2_purchase_orders as i10_search_po')
                        ->whereColumn('i10_search_po.request_id', 'pur_v2_requests.id')
                        ->whereNotNull('i10_search_po.issued_at')
                        ->whereNotNull('i10_search_po.order_number')
                        ->where('i10_search_po.order_number', 'like', $term . '%');
                });
            });
        } elseif ($filter['search'] !== '') {
            $term = $filter['search'];
            // I05: old numbers are retained as aliases; the normal PT/Matrix
            // prefilters AND per-record checks still run before any result is returned.
            $hasI05Aliases = Schema::hasTable('pur_v2_i05_number_migrations');
            $query->where(static function ($q) use ($term, $hasI05Aliases): void {
                if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $term)) {
                    $q->where('id', $term)->orWhere('request_number', 'like', $term . '%');
                } else {
                    $q->where('request_number', 'like', $term . '%');
                }
                if ($hasI05Aliases) {
                    $q->orWhereExists(static function ($sub) use ($term): void {
                        $sub->selectRaw('1')
                            ->from('pur_v2_i05_number_migrations as i05_alias')
                            ->whereColumn('i05_alias.document_id', 'pur_v2_requests.id')
                            ->where('i05_alias.document_type', 'PR')
                            ->where('i05_alias.status', 'APPLIED')
                            ->where('i05_alias.old_number', 'like', $term . '%');
                    });
                }
            });
        }
        $filterFingerprint = $this->fingerprint($filter, $actor);
        if ($filter['cursor'] !== '') {
            $c = $this->decodeCursor($filter['cursor'], $filterFingerprint);
            $query->where(function($q) use ($c):void {
                $q->where('created_at', '<', $c['at'])
                    ->orWhere(fn($same) => $same->where('created_at', '=', $c['at'])->where('id', '<', $c['id']));
            });
        }
        $candidates = $query->orderByDesc('created_at')->orderByDesc('id')->limit($scanLimit + 1)->get();
        // Single request-local memo: no repeated matrix / membership queries
        // for the same PT, chamber, and actor; stop as soon as page is full.
        $readMemo = [];
        $items = []; $last = null; $scanned = 0;
        foreach ($candidates as $doc) {
            if ($scanned >= $scanLimit || count($items) >= $take) break;
            $scanned++;
            $last = $doc;
            if ($launcherAccess && (string) $doc->requester_user_id !== (string) $actor->getKey()
                && $reviewCompanies !== null && !in_array((string) $doc->company_code, $reviewCompanies, true)) continue;
            if ($v8I06ReviewPairs !== null && !$filter['mine_only']) {
                $pairKey = (string) $doc->company_code . '/' . (string) $doc->source_chamber;
                if (!in_array($pairKey, array_map(static fn (array $pair): string =>
                    $pair['company_code'].'/'.$pair['chamber_code'], $v8I06ReviewPairs), true)) continue;
            }
            if (!$this->matrix->canReadInBatch($doc, $actor, $readMemo)) continue;
            $items[] = $this->summary($doc);
        }
        $ids = array_column($items, 'id');
        $this->applyAmounts($items, $ids);
        $hasMore = $candidates->count() > $scanned;
        return [
            'items' => $items,
            'stats' => $this->pageStats($items),
            'pagination' => [
                'page_size' => $take,
                'has_more' => $hasMore,
                'next_cursor' => $hasMore && $last ? $this->encodeCursor($last, $filterFingerprint) : null,
                'scope' => 'AUTHORIZED_PAGE_ONLY',
            ],
            'filters' => array_diff_key($filter, ['cursor' => true]),
        ];
    }

    /** ERP_RA_V1_I19C_R01: exact authorized attention counts, independent of paginated rows. */
    public function attention(User $actor, array $filter): array
    {
        $this->enabled(true);
        $filter = $this->normalize($filter);
        $stage = (string) ($filter['document_stage'] ?? '');
        if (!in_array($stage, ['PO_ACTIVE', 'POST_RELEASE'], true)) {
            throw new DomainException('Tahap atensi PO/GR tidak valid.');
        }
        if (!Schema::hasTable('pur_v2_purchase_orders')) {
            throw new DomainException('Data Purchase Order belum siap.');
        }
        $categories = [
            'PURCHASE' => 0, 'ASSET' => 0, 'SERVICE' => 0,
            'TRANSPORT_ACCOMMODATION' => 0, 'RESEARCH_TRAINING' => 0,
        ];
        $statuses = $stage === "PO_ACTIVE"
            ? ['PO_ISSUED', 'APPROVED_FOR_PAYMENT']
            : [
                'FUNDS_RELEASED', 'REALIZATION_SUBMITTED', 'REALIZATION_CORRECTION_REQUIRED',
                'SHORTFALL_APPROVAL', 'SHORTFALL_RELEASED', 'SURPLUS_RETURN_PENDING',
                'SURPLUS_RETURN_VERIFICATION', 'TAX_DOCUMENTS_REQUIRED',
                'FINAL_REVIEW', 'FINAL_APPROVAL',
            ];
        // Query only actionable statuses, real issued PO and matching company.
        // Count each request once, even if multiple PO/GR evidence rows exist.
        $query = FundRequestV2::query()->select([
            'id', 'mode', 'category_code', 'source_chamber', 'filter_chamber',
            'approval_chamber', 'scope_type', 'company_code', 'outlet_id',
            'requester_user_id', 'status', 'created_at',
        ])->where('mode', 'PENGAJUAN')->whereIn('status', $statuses)
            ->whereIn("category_code", array_keys($categories))
            ->whereExists(static function ($po): void {
                $po->selectRaw('1')->from('pur_v2_purchase_orders as i19c_po')
                    ->whereColumn('i19c_po.request_id', 'pur_v2_requests.id')
                    ->whereColumn('i19c_po.company_code', 'pur_v2_requests.company_code')
                    ->whereNotNull('i19c_po.issued_at')->whereNotNull('i19c_po.order_number')
                    ->where('i19c_po.order_number', '<>', '');
            });
        // Preserve the I17 HR-PT/owner prefilter; Matrix/Spatie still decides each row.
        $companies = $this->eligibleCompanies($actor);
        if ($companies !== null) {
            $actorId = (string) $actor->getKey();
            $query->where(static function ($q) use ($companies, $actorId): void {
                if ($companies) {
                    $q->whereIn('company_code', $companies)
                        ->orWhere('requester_user_id', $actorId);
                } else {
                    $q->where('requester_user_id', $actorId);
                }
            });
        }
        $toExclusive = CarbonImmutable::createFromFormat('!Y-m-d', $filter['date_to'], 'Asia/Makassar')
            ->addDay()->toDateString();
        $query->where('created_at', '>=', $filter['date_from'].' 00:00:00')
            ->where('created_at', '<', $toExclusive.' 00:00:00');
        foreach (['company_code', 'source_chamber'] as $key) {
            if ($filter[$key] !== '') $query->where($key, $filter[$key]);
        }
        if ($filter['mine_only']) $query->where('requester_user_id', (string) $actor->getKey());
        // Fail closed on unusually large candidate sets. Never show partial counts.
        $limit = 2000;
        $candidates = $query->orderBy('id')->limit($limit + 1)->get();
        if ($candidates->count() > $limit) {
            return ['status' => 'LIMIT_REACHED', 'stage' => $stage,
                'counts' => null, 'total' => null, 'scope' => 'AUTHORIZED_MATRIX_ONLY'];
        }
        $memo = [];
        foreach ($candidates as $doc) {
            if (!$this->matrix->canReadInBatch($doc, $actor, $memo)) continue;
            $category = (string) $doc->category_code;
            $categories[$category]++;
        }
        return ['status' => 'EXACT', 'stage' => $stage, 'counts' => $categories,
            'total' => array_sum($categories), 'scope' => 'AUTHORIZED_MATRIX_ONLY'];
    }
    public function detail(User $actor, string $id, bool $launcherAccess = false): array
    {
        $this->enabled($launcherAccess);
        $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->matrix->assertCanView($doc, $actor);
        $items = [$this->summary($doc)];
        $this->applyAmounts($items, [$id]);
        $events = FundRequestV2Event::query()->where('request_id', $id)
            ->orderByDesc('sequence_no')->limit(500)->get()->reverse()->values();
        $tasks = DB::table('pur_v2_approval_tasks')->where('request_id', $id)
            ->orderByDesc('created_at')->limit(100)->get([
                'step_code', 'round_no', 'status', 'decision', 'decision_reason',
                'actor_snapshot', 'decided_at', 'created_at',
            ]);
        $links = [];
        if ((string)$doc->mode === 'PENGAJUAN') {
            if ($doc->request_number && $doc->status !== 'DRAFT') {
                $links[] = ['label'=>'Purchase Request (PR)', 'path'=>'/purchasing-v2/i17/monitor/records/'.$id.'/pr.pdf'];
            }
            if (Schema::hasTable('pur_v2_purchase_orders') && DB::table('pur_v2_purchase_orders')->where('request_id', $id)->exists()) {
                $links[] = ['label'=>'Purchase Order (PO)', 'path'=>'/purchasing-v2/i17/monitor/records/'.$id.'/po.pdf'];
            }
            if (Schema::hasTable('pur_v2_goods_receipts') && DB::table('pur_v2_goods_receipts')->where('request_id', $id)->exists()) {
                $links[] = ['label'=>'Goods Receipt (GR)', 'path'=>'/purchasing-v2/i17/monitor/records/'.$id.'/gr.pdf'];
            }
        }
        return [
            'timeline_limit' => 500,
            'record' => $items[0],
            'is_owner' => (string)$doc->requester_user_id === (string)$actor->getKey(),
            'requester' => ['name'=>(string)$doc->requester_name_snapshot, 'nisj'=>(string)($doc->requester_nisj_snapshot??'')],
            'timeline' => $events->map(fn($e) => [
                'seq'=>(int)$e->sequence_no, 'action'=>(string)$e->action_code,
                'from'=>(string)$e->from_status, 'to'=>(string)$e->to_status,
                'actor'=>(array)($e->actor_snapshot??[]),
                'reason'=>(string)($e->reason??''),
                'occurred_at'=>$e->occurred_at?->toIso8601String(),
            ])->all(),
            'approval_tasks' => $tasks->map(fn($t) => [
                'step'=>(string)$t->step_code,'round'=>(int)$t->round_no,
                'status'=>(string)$t->status,'decision'=>(string)($t->decision??''),
                'reason'=>(string)($t->decision_reason??''),
                'actor'=>json_decode((string)($t->actor_snapshot??'{}'), true) ?: [],
                'decided_at'=>(string)($t->decided_at??''),
            ])->all(),
            // ERP_RA_V1_I19A: original numbers for authenticated document previews.
            'document_numbers' => ['po_number' => (string) (Schema::hasTable('pur_v2_purchase_orders')
                ? (DB::table('pur_v2_purchase_orders')->where('request_id', $id)->value('order_number') ?? '') : '')],
            'documents' => $links,
        ];
    }

    /** Fetch source document only AFTER same matrix authorization used by list/detail. */
    public function document(User $actor,string $id,string $type,bool $launcherAccess = false):object
    {
        // ERP-PD-FIX-V1-I21: private PR/PO/GR documents do not depend on the
        // optional I17 monitor toggle. Per-document Matrix gate remains mandatory.
        foreach (['pur_v2_requests','pur_v2_request_events','pur_v2_approval_tasks'] as $table)
            if (!Schema::hasTable($table)) throw new DomainException('Struktur data Pengajuan Dana belum lengkap. Hubungi administrator.');
        if(!in_array($type,['pr','po','gr'],true)) throw new DomainException('Jenis dokumen tidak valid.');
        $doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->matrix->assertCanView($doc,$actor);
        if((string)$doc->mode!=='PENGAJUAN') throw new DomainException('Dokumen ini bukan Pengajuan Dana.');
        if($type==='pr') {
            if($doc->status==='DRAFT'||!$doc->request_number) throw new DomainException('PR belum diterbitkan.');
            $doc->load(['items'=>fn($q)=>$q->orderBy('line_no')]);
            return $doc;
        }
        $table=$type==='po'?'pur_v2_purchase_orders':'pur_v2_goods_receipts';
        if(!Schema::hasTable($table)) throw new DomainException('Dokumen belum tersedia.');
        $row=DB::table($table)->where('request_id',$id)->first();
        if(!$row) throw new DomainException('Dokumen belum diterbitkan.');
        if ($type === 'po') $row->i19_signers = app(\App\Support\PurchasingV2\FundRequestV2PoSigners::class)->forOrder($row);
        return $row;
    }

    /** HR-derived company prefilter, NEVER a replacement for per-document grants. */
    private function eligibleCompanies(User $actor): ?array
    {
        $scope = app(FundRequestV2V7I03DataScopeService::class);
        if ($scope->isAdmin($actor)) return null;
        return array_values(array_unique(array_filter(array_map('strval',
            (array) ($scope->scopeForActor($actor)['company_codes'] ?? [])),
            static fn ($value): bool => in_array($value, ['BKJB','MDMF','APB'], true))));
    }

    private function normalize(array $input): array
    {
        $start = CarbonImmutable::now('Asia/Makassar');
        $from = $input['date_from'] ?? $start->subDays(29)->toDateString();
        $to = $input['date_to'] ?? $start->toDateString();
        $a = CarbonImmutable::createFromFormat('!Y-m-d', $from, 'Asia/Makassar');
        $b = CarbonImmutable::createFromFormat('!Y-m-d', $to, 'Asia/Makassar');
        if (!$a || !$b || $a->toDateString() !== $from || $b->toDateString() !== $to || $b->lessThan($a)
            || $a->diffInDays($b) > (int)config('purchasing_v2_i17.max_date_span_days', 366)) {
            throw new DomainException('Rentang tanggal tidak valid atau melebihi 366 hari.');
        }
        $result = [
            'date_from' => $from, 'date_to' => $to,
            'page_size' => max(1,min((int)config('purchasing_v2_i17.max_page_size',40),(int)($input['page_size']??20))),
            'mine_only' => filter_var($input['mine_only'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'search' => strtoupper(trim((string)($input['search']??''))),
            'cursor' => (string)($input['cursor']??''),
        ];
        foreach (['company_code','source_chamber','category_code','mode','status','scope_type','outlet_id'] as $key)
            $result[$key] = strtoupper(trim((string)($input[$key]??'')));
        // Optional filter: omitted for legacy Monitor callers to preserve their cursor fingerprints.
        $stage = strtoupper(trim((string)($input['document_stage'] ?? '')));
        if (!in_array($stage, ['', 'PRE_PO', 'PO_ISSUED', 'PO_ACTIVE', 'POST_RELEASE'], true)) {
            throw new DomainException('Tahap dokumen PR/PO tidak valid.');
        }
        if ($stage !== '') $result['document_stage'] = $stage;
        return $result;
    }

    private function summary(FundRequestV2 $doc):array
    {
        return [
            'id'=>(string)$doc->id,'request_number'=>(string)($doc->request_number??''),
            'mode'=>(string)$doc->mode,'status'=>(string)$doc->status,
            'category_code'=>(string)($doc->category_code??''),
            'source_chamber'=>(string)$doc->source_chamber,
            'company_code'=>(string)$doc->company_code,
            'scope_type'=>(string)$doc->scope_type,'outlet_id'=>(string)($doc->outlet_id??''),
            'requester_name'=>(string)$doc->requester_name_snapshot,
            'created_at'=>$doc->created_at?->toIso8601String(),
            'updated_at'=>$doc->updated_at?->toIso8601String(),
            'amount'=>null, 'amount_kind'=>null,
        ];
    }

    private function applyAmounts(array &$items,array $ids):void
    {
        if (!$ids) return;
        $lookup = [];
        foreach ([
            ['pur_v2_reimbursements','total_paid','REIMBURSE'],
            ['pur_v2_purchase_orders','estimated_total','PO_ESTIMATE'],
            ['pur_v2_realizations','actual_total','REALIZED'],
        ] as [$table,$column,$type]) {
            if (!Schema::hasTable($table)) continue;
            foreach (DB::table($table)->whereIn('request_id',$ids)->get(['request_id',$column]) as $row) {
                // Later stages override early PO estimates, but not reimburse.
                $lookup[(string)$row->request_id] = ['amount'=>(string)$row->{$column},'kind'=>$type];
            }
        }
        foreach($items as &$row) {
            $amount = $lookup[$row['id']] ?? null;
            if ($amount) { $row['amount']=$amount['amount']; $row['amount_kind']=$amount['kind']; }
        }
        unset($row);
    }

    private function pageStats(array $items):array
    {
        $status=[];$modes=[];
        foreach($items as $row){
            $status[$row['status']]=($status[$row['status']]??0)+1;
            $modes[$row['mode']]=($modes[$row['mode']]??0)+1;
        }
        return ['visible_on_page'=>count($items),'by_status'=>$status,'by_mode'=>$modes];
    }

    private function fingerprint(array $filter,User $actor):string
    {
        unset($filter['cursor']);
        return hash('sha256', json_encode([$filter,(string)$actor->getKey()],JSON_THROW_ON_ERROR));
    }

    private function encodeCursor(FundRequestV2 $doc,string $fingerprint):string
    {
        return Crypt::encryptString(json_encode([
            'at'=>$doc->created_at->format('Y-m-d H:i:s'), 'id'=>(string)$doc->id,'fp'=>$fingerprint,
        ],JSON_THROW_ON_ERROR));
    }

    private function decodeCursor(string $cursor,string $fingerprint):array
    {
        try {$c=json_decode(Crypt::decryptString($cursor),true,512,JSON_THROW_ON_ERROR);}
        catch(Throwable $e){throw new DomainException('Cursor monitoring tidak valid.',previous:$e);}
        if (!is_array($c) || ($c['fp']??'')!==$fingerprint
            || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',(string)($c['at']??''))
            || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/',(string)($c['id']??''))) {
            throw new DomainException('Cursor monitoring kedaluwarsa atau filter berubah.');
        }
        return $c;
    }

    private function enabled(bool $launcherAccess = false):void
    {
        // Dedicated I09 launcher endpoints have their own mandatory context,
        // matrix and token checks. Do NOT enable the unrestricted I17 monitor.
        if (!$launcherAccess && !(bool)config('purchasing_v2_i17.monitor_enabled',false)) throw new DomainException('Monitoring Pengajuan Dana belum diaktifkan.');
        foreach (['pur_v2_requests','pur_v2_request_events','pur_v2_approval_tasks'] as $table)
            if (!Schema::hasTable($table)) throw new DomainException('Struktur data Pengajuan Dana belum lengkap. Hubungi administrator.');
    }
}
