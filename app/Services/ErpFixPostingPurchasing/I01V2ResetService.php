<?php

declare(strict_types=1);

namespace App\Services\ErpFixPostingPurchasing;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * ERP-FIX-POSTING-PURCHASING-I01 (Scope A).
 * Exact-row, live-schema, read-only inventory. NEVER drops legacy/master rows.
 * The command owns the signed plan and the guarded transaction.
 */
final class I01V2ResetService
{
    public const CONTRACT = 'ERP-FIX-POSTING-PURCHASING-I01';
    public const MODES = ['PENGAJUAN', 'REIMBURSE'];
    public const MAX_ROWS = 50000;

    private const LINK_TABLES = [
        'pd_v2_request_vendor_bindings', 'pd_v2_request_vendor_events',
        'finance_v11_i14_events', 'finance_pd_v2_cross_code_reviews',
        'erp_ra_i11_hf05_gp_links', 'erp_ra_i11_hf06a_gp_links',
        'erp_ra_i11_hf06b_signoffs', 'erp_ra_i20b_po_accrual_links',
        'erp_ra_i20c_transfer_gp_links', 'erp_ra_i20d_gp_links',
        'erp_ra_i20e_gp_controls', 'erp_ra_i20f_post_signoffs',
    ];

    private const PRESERVE_TABLES = [
        'pur_v2_document_sequences', 'pur_document_sequences',
        'erp_ra_hf04_treasury_identity_audits',
        'finance_pd_v2_policy_b_map_audits',
    ];

    /** @return array<string,mixed> */
    public function inspect(): array
    {
        if (DB::getDriverName() !== 'mysql') {
            throw new RuntimeException('I01 membutuhkan MySQL/MariaDB; tidak mendukung driver lain.');
        }
        $schema = $this->liveSchema();
        $tables = $schema['tables'];
        foreach (['pur_v2_requests','finance_general_postings','finance_general_posting_journals','finance_journal_entries'] as $required) {
            if (!isset($tables[$required])) {
                throw new RuntimeException('Tabel sumber/GL kritikal tidak ditemukan: '.$required);
            }
        }
        foreach (['id','mode','company_code','status','request_number'] as $col) {
            if (!isset($tables['pur_v2_requests']['columns'][$col])) {
                throw new RuntimeException('Kolom wajib pur_v2_requests.'.$col.' tidak tersedia.');
            }
        }
        foreach (['pur_v2_request_items','pur_v2_request_events','pur_v2_purchase_orders',
            'pur_v2_disbursements','pur_v2_realizations','pur_v2_reimbursements',
            'pur_v2_reimbursement_payouts','pur_v2_shortfalls','pur_v2_surplus_returns'] as $requiredChild) {
            if (!isset($tables[$requiredChild]['columns']['request_id'])) {
                throw new RuntimeException('Schema anak V2 tidak lengkap: '.$requiredChild.'.request_id');
            }
        }

        $roots = DB::table('pur_v2_requests')->whereIn('mode', self::MODES)
            ->orderBy('id')->get(['id','mode','company_code','status','request_number']);
        $selected = ['pur_v2_requests' => []];
        $rootCompanies = [];
        $breakdown = [];
        $numbers = [];
        foreach ($roots as $r) {
            $selected['pur_v2_requests'][(string)$r->id] = true;
            $rootCompanies[(string)$r->id] = (string)$r->company_code;
            $key = (string)$r->company_code.'|'.(string)$r->mode.'|'.(string)$r->status;
            $breakdown[$key] = ($breakdown[$key] ?? 0) + 1;
            if (trim((string)$r->request_number) !== '') $numbers[] = (string)$r->request_number;
        }
        $blockers = [];
        $warnings = [];
        if ($roots->count() > 3000) $blockers[] = 'ROOT_LIMIT: maksimum 3000 dokumen untuk satu plan I01.';
        $fkEdges = [];
        $softEdges = [];
        $foreignKeys = $schema['fks'];

        // Expand single-column FK closure first; never follow a FK to its PARENT.
        // Soft request_id links then capture I14/I20 and newer modules lacking FK.
        for ($round = 0; $round < 25; $round++) {
            $changed = false;
            foreach ($foreignKeys as $fk) {
                $parent = $fk['parent'];
                $child = $fk['child'];
                if (empty($selected[$parent])) continue;
                if (count($fk['cols']) !== 1 || count($fk['parent_cols']) !== 1
                    || $fk['parent_cols'][0] !== $tables[$parent]['pk']) {
                    $blockers[] = 'COMPOSITE_OR_NON_PK_FK: '.$child.' -> '.$parent;
                    continue;
                }
                $col = $fk['cols'][0];
                $found = $this->findIds($child, $col, array_keys($selected[$parent]), $tables);
                if (!$found) continue;
                if (!$this->isDeletable($child)) {
                    $blockers[] = 'EXTERNAL_FK: '.$child.'.'.$col.' -> '.$parent.' ('.count($found).' rows)';
                    continue;
                }
                if ($this->addIds($selected, $child, $found)) $changed = true;
                $fkEdges[$child.'>'.$parent] = [$child,$parent];
            }

            // These exact ULIDs belong to PRv2. All other request_id consumers are
            // audited as external references instead of guessed/force-deleted.
            $v2Ids = array_keys($selected['pur_v2_requests']);
            if ($v2Ids) {
                foreach ($tables as $name => $meta) {
                    if ($name === 'pur_v2_requests' || !isset($meta['columns']['request_id'])) continue;
                    $found = $this->findIds($name, 'request_id', $v2Ids, $tables);
                    if (!$found) continue;
                    if (!$this->isDeletable($name)) {
                        $note = 'REQUEST_REFERENCE_PRESERVED: '.$name.' ('.count($found).' rows)';
                        if (in_array($name, self::PRESERVE_TABLES, true)) $warnings[] = $note;
                        else $blockers[] = 'UNCLASSIFIED_REQUEST_REFERENCE: '.$name.' ('.count($found).' rows)';
                        continue;
                    }
                    if ($this->addIds($selected, $name, $found)) $changed = true;
                    $softEdges[$name.'>pur_v2_requests'] = [$name,'pur_v2_requests'];
                }
            }

            // Recognized source-linked GP drafts are the ONLY Finance headers
            // eligible for reset, and only when never posted / no journal lineage.
            $gpRefs = [];
            foreach ($selected as $name => $ids) {
                if (!$ids || $name === 'finance_general_postings' || !isset($tables[$name]['columns']['general_posting_id'])) continue;
                foreach (array_chunk(array_keys($ids), 400) as $chunk) {
                    $refs = DB::table($name)->whereIn($tables[$name]['pk'], $chunk)
                        ->whereNotNull('general_posting_id')->pluck('general_posting_id');
                    foreach ($refs as $ref) if (trim((string)$ref) !== '') $gpRefs[(string)$ref] = true;
                }
                if ($gpRefs) $softEdges[$name.'>finance_general_postings'] = [$name,'finance_general_postings'];
            }
            if ($gpRefs) {
                $found = $this->findIds('finance_general_postings','id',array_keys($gpRefs),$tables);
                foreach (array_keys($gpRefs) as $id) {
                    if (!in_array($id, $found, true)) $blockers[] = 'BROKEN_GP_LINK: '.$id;
                }
                if ($this->addIds($selected,'finance_general_postings',$found)) $changed = true;
            }

            // Some drafts were staged without a link. A unique V2 request number
            // or request ULID inside GP metadata is evidence to audit the orphan.
            // They are blocked, not silently deleted or ignored.
            if ($round === 0 && $v2Ids) {
                if (isset($tables['pur_v2_purchase_orders']['columns']['order_number'])) {
                    foreach (array_chunk($v2Ids,400) as $chunk) {
                        foreach (DB::table('pur_v2_purchase_orders')->whereIn('request_id',$chunk)->pluck('order_number') as $n) {
                            if (trim((string)$n)!=='') $numbers[]=(string)$n;
                        }
                    }
                }
                foreach (array_chunk(array_values(array_unique($numbers)), 400) as $chunk) {
                    $orphans = DB::table('finance_general_postings')->whereIn('reference_no', $chunk)
                        ->pluck('id');
                    foreach ($orphans as $id) {
                        if (!isset($selected['finance_general_postings'][(string)$id])) {
                            $blockers[] = 'ORPHAN_GP_REFERENCE_NEEDS_REVIEW: '.(string)$id;
                        }
                    }
                }
                if (count($v2Ids)>200) {
                    $blockers[]='METADATA_GP_SCAN_LIMIT: >200 request IDs; audit manual sebelum reset.';
                } else {
                    foreach ($v2Ids as $id) {
                        $matches=DB::table('finance_general_postings')->where('metadata','like','%'.$id.'%')->pluck('id');
                        foreach ($matches as $gpId) {
                            if (!isset($selected['finance_general_postings'][(string)$gpId])) {
                                $blockers[]='ORPHAN_GP_METADATA_NEEDS_REVIEW: '.(string)$gpId;
                            }
                        }
                    }
                }
            }
            if (!$changed) break;
            if ($round === 24) $blockers[] = 'RELATION_TRAVERSAL_LIMIT: hubungan tabel terlalu dalam.';
        }

        // Scan non-FK GP references after GP selection has settled.
        $gpIds = array_keys($selected['finance_general_postings'] ?? []);
        if ($gpIds) {
            foreach ($tables as $name => $meta) {
                if ($name === 'finance_general_postings' || !isset($meta['columns']['general_posting_id'])) continue;
                $found = $this->findIds($name,'general_posting_id',$gpIds,$tables);
                if (!$found) continue;
                $unselected = array_values(array_diff($found,array_keys($selected[$name] ?? [])));
                if ($unselected) $blockers[] = 'EXTERNAL_GP_REFERENCE: '.$name.' ('.count($unselected).' rows)';
            }
        }

        // Explicitly investigate polymorphic/soft links outside the V2 family.
        foreach (['source_id','aggregate_id','document_id'] as $softCol) {
            if (!$selected['pur_v2_requests']) continue;
            foreach ($tables as $name => $meta) {
                if (!isset($meta['columns'][$softCol]) || $name === 'pur_v2_requests') continue;
                $found = $this->findIds($name,$softCol,array_keys($selected['pur_v2_requests']),$tables);
                if ($found) $blockers[] = 'POLYMORPHIC_V2_LINK_REVIEW: '.$name.'.'.$softCol.' ('.count($found).' rows)';
            }
        }
        // Unknown aliases and non-FK descendants must be reviewed before DELETE.
        $aliases = [
            'purchase_request_id'=>array_keys($selected['pur_v2_requests']),
            'prv2_request_id'=>array_keys($selected['pur_v2_requests']),
            'purchase_order_id'=>array_keys($selected['pur_v2_purchase_orders']??[]),
            'disbursement_id'=>array_keys($selected['pur_v2_disbursements']??[]),
            'realization_id'=>array_keys($selected['pur_v2_realizations']??[]),
            'request_item_id'=>array_keys($selected['pur_v2_request_items']??[]),
        ];
        foreach ($aliases as $alias=>$parentIds) {
            if (!$parentIds) continue;
            foreach ($tables as $name=>$meta) {
                if (!isset($meta['columns'][$alias])) continue;
                $found=$this->findIds($name,$alias,$parentIds,$tables);
                $extra=array_diff($found,array_keys($selected[$name]??[]));
                if ($extra) $blockers[]='UNCLASSIFIED_SOFT_CHILD: '.$name.'.'.$alias.' ('.count($extra).' rows)';
            }
        }

        // Posted journals may never be deleted, even after a previous reversal.
        $this->assertRequestScope($selected,$tables,$rootCompanies,$blockers);
        $this->assertV2ParentCoverage($selected,$tables,$foreignKeys,$blockers);
        $this->assertNoFinancialHistory($selected, $tables, $blockers, array_values(array_unique($numbers)));
        $totalRows = 0;
        foreach ($selected as $name => $ids) {
            if (!$ids) { unset($selected[$name]); continue; }
            $totalRows += count($ids);
            if (strcasecmp($tables[$name]['engine'], 'InnoDB') !== 0) $blockers[] = 'NON_INNODB: '.$name;
            if ($tables[$name]['triggers']) $blockers[] = 'TRIGGER_REQUIRES_REVIEW: '.$name;
            if ($tables[$name]['pk'] === '') $blockers[] = 'NO_SINGLE_PRIMARY_KEY: '.$name;
        }
        if ($totalRows > self::MAX_ROWS) $blockers[] = 'ROW_LIMIT: lebih dari '.self::MAX_ROWS.' baris.';

        $edges = array_values($fkEdges + $softEdges);
        [$deleteOrder,$orderIssues] = $this->deletionOrder($selected,$edges);
        array_push($blockers, ...$orderIssues);
        $selection = [];
        foreach ($selected as $name => $ids) {
            $values = array_keys($ids);
            sort($values, SORT_STRING);
            $selection[$name] = ['pk'=>$tables[$name]['pk'],'ids'=>$values];
        }
        ksort($selection);
        ksort($breakdown);
        $blockers = array_values(array_unique($blockers));
        $warnings = array_values(array_unique($warnings));
        $schemaHash = hash('sha256',json_encode($schema,JSON_THROW_ON_ERROR));
        $snapshot = hash('sha256',json_encode([
            $schemaHash,$breakdown,$selection,$this->rowFingerprints($selection),
        ],JSON_THROW_ON_ERROR));

        return [
            'contract'=>self::CONTRACT,'scope'=>'A_V2_ONLY',
            'database'=>(string)DB::connection()->getDatabaseName(),
            'environment'=>(string)app()->environment(),
            'root_count'=>count($selected['pur_v2_requests'] ?? []),
            'root_breakdown'=>$breakdown,'total_rows'=>$totalRows,
            'tables'=>array_map(static fn(array $v):int=>count($v['ids']),$selection),
            'delete_order'=>$deleteOrder,'selection'=>$selection,
            'schema_sha256'=>$schemaHash,'snapshot_sha256'=>$snapshot,
            'blockers'=>$blockers,'warnings'=>$warnings,
            'safe_to_prepare'=>$blockers===[] && $totalRows>0,
            'writes'=>0,
        ];
    }

    /** @return array<string,mixed> */
    private function liveSchema(): array
    {
        $database = (string)DB::connection()->getDatabaseName();
        if (!preg_match('/^[a-zA-Z0-9_]+$/D',$database)) throw new RuntimeException('Nama database tidak valid.');
        $tables = [];
        foreach (DB::select('SELECT TABLE_NAME n, ENGINE engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?',[$database,'BASE TABLE']) as $r) {
            $tables[(string)$r->n] = ['engine'=>(string)$r->engine,'columns'=>[],'primary'=>[],'triggers'=>[],'pk'=>''];
        }
        foreach (DB::select('SELECT TABLE_NAME t, COLUMN_NAME c, COLUMN_KEY k FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION',[$database]) as $r) {
            if (!isset($tables[$r->t])) continue;
            $tables[$r->t]['columns'][(string)$r->c] = true;
            if ($r->k === 'PRI') $tables[$r->t]['primary'][] = (string)$r->c;
        }
        foreach (DB::select('SELECT EVENT_OBJECT_TABLE t, TRIGGER_NAME n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?',[$database]) as $r) {
            if (isset($tables[$r->t])) $tables[$r->t]['triggers'][] = (string)$r->n;
        }
        $fks = [];
        foreach (DB::select('SELECT TABLE_NAME c, CONSTRAINT_NAME n, COLUMN_NAME cc, REFERENCED_TABLE_NAME p, REFERENCED_COLUMN_NAME pc FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION',[$database]) as $r) {
            $key = $r->c.'|'.$r->n;
            if (!isset($fks[$key])) $fks[$key] = ['child'=>(string)$r->c,'parent'=>(string)$r->p,'cols'=>[],'parent_cols'=>[]];
            $fks[$key]['cols'][] = (string)$r->cc;
            $fks[$key]['parent_cols'][] = (string)$r->pc;
        }
        ksort($tables); ksort($fks);
        foreach ($tables as &$meta) {
            $meta['pk'] = count($meta['primary'])===1 ? $meta['primary'][0] : '';
            sort($meta['triggers'],SORT_STRING);
        }
        unset($meta);
        return ['tables'=>$tables,'fks'=>array_values($fks)];
    }

    private function isDeletable(string $name): bool
    {
        if (in_array($name,self::PRESERVE_TABLES,true)) return false;
        return str_starts_with($name,'pur_v2_') || in_array($name,self::LINK_TABLES,true)
            || $name==='finance_general_postings';
    }

    /** @param array<string,mixed> $tables @return list<string> */
    private function findIds(string $name,string $col,array $values,array $tables): array
    {
        if (!$values) return [];
        if (!isset($tables[$name]) || !isset($tables[$name]['columns'][$col])) return [];
        $pk = $tables[$name]['pk'];
        if ($pk==='') {
            foreach (array_chunk($values,400) as $chunk) {
                if (DB::table($name)->whereIn($col,$chunk)->exists()) {
                    throw new RuntimeException('MATCHING_REFERENCE_WITHOUT_SINGLE_PK: '.$name.'.'.$col);
                }
            }
            return [];
        }
        $found = [];
        foreach (array_chunk($values,400) as $chunk) {
            foreach (DB::table($name)->whereIn($col,$chunk)->pluck($pk) as $id) $found[(string)$id] = true;
            if (count($found)>self::MAX_ROWS) throw new RuntimeException('Soft/FK reference melebihi batas baris pada '.$name);
        }
        return array_keys($found);
    }

    /** @param array<string,array<string,bool>> $selected */
    private function addIds(array &$selected,string $name,array $ids): bool
    {
        $changed = false;
        foreach ($ids as $id) {
            if (!isset($selected[$name][$id])) { $selected[$name][$id] = true; $changed = true; }
        }
        return $changed;
    }

    /** Do not let one unusual FK/soft reference pull another PT/request into the delete. */
    private function assertRequestScope(array $selected,array $tables,array $companies,array &$blockers): void
    {
        foreach ($selected as $name=>$ids) {
            if ($name==='pur_v2_requests' || !isset($tables[$name]['columns']['request_id'])) continue;
            $columns = $tables[$name]['columns'];
            foreach (array_chunk(array_keys($ids),300) as $chunk) {
                $wanted=['request_id'];
                if (isset($columns['company_code'])) $wanted[]='company_code';
                $rows=DB::table($name)->whereIn($tables[$name]['pk'],$chunk)->get($wanted);
                foreach ($rows as $row) {
                    $request=(string)$row->request_id;
                    if (!isset($companies[$request])) {
                        $blockers[]='CROSS_REQUEST_LINK: '.$name.' references non-target V2 request.';
                    } elseif (isset($row->company_code) && (string)$row->company_code!==$companies[$request]) {
                        $blockers[]='CROSS_PT_LINK: '.$name.' mismatches source PT.';
                    }
                }
            }
        }
    }

    /** Every in-scope child must not depend on another V2 request's parent. */
    private function assertV2ParentCoverage(array $selected,array $tables,array $fks,array &$blockers): void
    {
        foreach ($fks as $fk) {
            $child=$fk['child']; $parent=$fk['parent'];
            if (empty($selected[$child]) || !str_starts_with($parent,'pur_v2_')
                || in_array($parent,self::PRESERVE_TABLES,true)) continue;
            if (count($fk['cols'])!==1 || count($fk['parent_cols'])!==1
                || $tables[$parent]['pk']!==$fk['parent_cols'][0]) {
                $blockers[]='CROSS_V2_COMPOSITE_REFERENCE: '.$child.' -> '.$parent;
                continue;
            }
            $field=$fk['cols'][0];
            foreach (array_chunk(array_keys($selected[$child]),300) as $chunk) {
                $refs=DB::table($child)->whereIn($tables[$child]['pk'],$chunk)
                    ->whereNotNull($field)->pluck($field);
                foreach ($refs as $ref) {
                    if (!isset($selected[$parent][(string)$ref])) {
                        $blockers[]='CROSS_V2_PARENT_REFERENCE: '.$child.'.'.$field.' -> '.$parent;
                        break;
                    }
                }
            }
        }
    }

    /** @param array<string,array<string,bool>> $selected @param array<string,mixed> $tables @param list<string> $blockers */
    private function assertNoFinancialHistory(array $selected,array $tables,array &$blockers,array $sourceNumbers): void
    {
        $gpIds = array_keys($selected['finance_general_postings'] ?? []);
        foreach ($selected as $name=>$ids) {
            foreach (array_chunk(array_keys($ids),300) as $chunk) {
                $rows = DB::table($name)->whereIn($tables[$name]['pk'],$chunk)->get();
                foreach ($rows as $row) {
                    $data = (array)$row;
                    if ($name==='finance_general_postings' && (
                        strtoupper((string)($data['status']??''))!=='DRAFT'
                        || (int)($data['posting_version']??0)!==0
                        || !empty($data['posted_at']))) {
                        $blockers[] = 'GP_HAS_POSTING_HISTORY: '.$data[$tables[$name]['pk']];
                    }
                    if ($name==='finance_general_postings'
                        && !str_starts_with((string)($data['source_key']??''),'ERP11:')
                        && !str_starts_with((string)($data['source_code']??''),'PUR_')) {
                        $blockers[]='GP_NOT_EXCLUSIVELY_V2_OWNED: '.$data[$tables[$name]['pk']];
                    }
                    foreach ($data as $col=>$value) {
                        if ($value===null || $value==='') continue;
                        if (preg_match('/(?:^|_)(?:posted|reversal|recognition|settlement)_journal_(?:entry_)?id$/D',(string)$col)
                            || in_array($col,['journal_entry_id','reversal_journal_id'],true)) {
                            $blockers[] = 'JOURNAL_REFERENCE: '.$name.'.'.$col;
                        }
                        if (in_array($col,['gl_status','gl_posting_status'],true)
                            && in_array(strtoupper((string)$value),['POSTED','REVERSED'],true)) {
                            $blockers[] = 'GL_POSTED_FLAG: '.$name;
                        }
                    }
                    if (($name==='finance_v11_i14_events' || str_starts_with($name,'erp_ra_i20'))
                        && strtoupper((string)($data['status']??''))==='POSTED') {
                        $blockers[] = 'FINANCE_EVENT_POSTED: '.$name;
                    }
                    if ($name==='pur_v2_goods_receipts'
                        && in_array(strtoupper((string)($data['status']??'')),['POSTED','GR_COMPLETED','COMPLETED','RECEIVED'],true)) {
                        $blockers[] = 'GOODS_RECEIPT_FINANCIAL_OR_STOCK_EFFECT: '.$data[$tables[$name]['pk']];
                    }
                    if ($name==='pur_v2_disbursements' && strtoupper((string)($data['status']??''))==='RELEASED') {
                        $blockers[] = 'BANK_FUNDS_RELEASED_MUST_RECONCILE: '.$name;
                    }
                    if ($name==='pur_v2_reimbursement_payouts' && !empty($data['bank_reference'])) {
                        $blockers[] = 'REIMBURSE_BANK_PAYOUT_MUST_RECONCILE: '.$name;
                    }
                }
            }
        }
        if ($gpIds && isset($tables['finance_general_posting_journals'])) {
            foreach (array_chunk($gpIds,400) as $chunk) {
                if (DB::table('finance_general_posting_journals')->whereIn('general_posting_id',$chunk)->exists()) {
                    $blockers[] = 'GP_JOURNAL_HISTORY_EXISTS: posted/reversed history is immutable.';
                }
            }
        }
        if (isset($tables['finance_journal_entries'])) {
            $keys = array_merge($gpIds,array_keys($selected['pur_v2_requests'] ?? []));
            if (isset($tables['finance_journal_entries']['columns']['source_id'])) {
                foreach (array_chunk($keys,400) as $chunk) {
                    if (DB::table('finance_journal_entries')->whereIn('source_id',$chunk)->exists()) {
                        $blockers[] = 'GL_SOURCE_LINK_PRESENT: finance_journal_entries';
                    }
                }
            }
            if ($sourceNumbers && isset($tables['finance_journal_entries']['columns']['reference_no'])) {
                foreach (array_chunk($sourceNumbers,400) as $chunk) {
                    if (DB::table('finance_journal_entries')->whereIn('reference_no',$chunk)->exists()) {
                        $blockers[]='GL_REFERENCE_NUMBER_EXISTS: finance_journal_entries';
                    }
                }
            }
        }
        if ($sourceNumbers && isset($tables['finance_purchasing_postings']['columns']['source_document_number'])) {
            foreach (array_chunk($sourceNumbers,400) as $chunk) {
                if (DB::table('finance_purchasing_postings')->whereIn('source_document_number',$chunk)->exists()) {
                    $blockers[]='LEGACY_PURCHASING_LEDGER_REFERENCE: finance_purchasing_postings';
                }
            }
        }
    }

    /** @param array<string,array<string,bool>> $selected @param list<array{0:string,1:string}> $edges */
    private function deletionOrder(array $selected,array $edges): array
    {
        $names = array_keys($selected);
        $degree = array_fill_keys($names,0);
        $parentOf = array_fill_keys($names,[]);
        foreach ($edges as [$child,$parent]) {
            if ($child===$parent || !isset($degree[$child],$degree[$parent])) continue;
            if (isset($parentOf[$child][$parent])) continue;
            $parentOf[$child][$parent] = true;
            $degree[$parent]++;
        }
        $queue = [];
        foreach ($degree as $name=>$n) if ($n===0) $queue[]=$name;
        sort($queue,SORT_STRING);
        $order = [];
        while ($queue) {
            $name = array_shift($queue);
            $order[] = $name;
            foreach (array_keys($parentOf[$name]) as $parent) {
                if (--$degree[$parent]===0) { $queue[]=$parent; sort($queue,SORT_STRING); }
            }
        }
        return [$order,count($order)===count($names)?[]:['FK_OR_SOFT_LINK_CYCLE: check deletion order']];
    }

    /** @param array<string,array{pk:string,ids:list<string>}> $selection */
    private function rowFingerprints(array $selection): array
    {
        $result = [];
        foreach ($selection as $name=>$data) {
            $hash = hash_init('sha256');
            foreach (array_chunk($data['ids'],300) as $chunk) {
                $rows = DB::table($name)->whereIn($data['pk'],$chunk)->orderBy($data['pk'])->get();
                foreach ($rows as $row) hash_update($hash,serialize((array)$row));
            }
            $result[$name] = hash_final($hash);
        }
        return $result;
    }

    /** Delete exact rows ONLY. Caller must hold a transaction and compare a fresh snapshot. */
    public function deleteSelected(array $report): array
    {
        if (!empty($report['blockers']) || empty($report['safe_to_prepare'])) throw new RuntimeException('I01 gagal safety gate.');
        $deleted = [];
        foreach ($report['delete_order'] as $name) {
            $set = $report['selection'][$name];
            $count = 0;
            foreach (array_chunk($set['ids'],300) as $chunk) {
                $n = DB::table($name)->whereIn($set['pk'],$chunk)->delete();
                if ($n !== count($chunk)) throw new RuntimeException('DELETE row count tidak cocok: '.$name);
                $count += $n;
            }
            $deleted[$name] = $count;
        }
        return $deleted;
    }

    /** @param array<string,mixed> $report */
    public function remaining(array $report): array
    {
        $left = [];
        foreach ($report['selection'] as $name=>$set) {
            $n = 0;
            foreach (array_chunk($set['ids'],400) as $chunk) {
                $n += DB::table($name)->whereIn($set['pk'],$chunk)->count();
            }
            if ($n>0) $left[$name] = $n;
        }
        $newRoots = DB::table('pur_v2_requests')->whereIn('mode',self::MODES)->count();
        return ['zero'=>$left===[] && $newRoots===0,'remaining_selected'=>$left,
            'remaining_v2_requests'=>$newRoots,'preserved_legacy_and_master'=>true];
    }
}
