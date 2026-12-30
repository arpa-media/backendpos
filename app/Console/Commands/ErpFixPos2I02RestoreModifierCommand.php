<?php

namespace App\Console\Commands;

use App\Services\PosModifierCatalogService;
use App\Services\PosModifierOutletScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class ErpFixPos2I02RestoreModifierCommand extends Command
{
    protected $signature = 'erp:fix-pos-2:i02-restore
        {--outlet= : Exact active outlet code}
        {--modifier-id= : Exact previously soft-deleted modifier ID in that outlet}
        {--apply : Restore only this row, after preview}
        {--confirm= : Fingerprint from preview; required with --apply}
        {--json : JSON output}';

    protected $description = 'Preview/restore one explicitly selected soft-deleted modifier in its own outlet; no cloning';

    public function handle(PosModifierCatalogService $catalog, PosModifierOutletScope $scope): int
    {
        $apply = (bool) $this->option('apply');
        try {
            $code = trim((string) $this->option('outlet'));
            $mid = trim((string) $this->option('modifier-id'));
            if ($code === '' || $mid === '' || ($apply && trim((string) $this->option('confirm')) === '')) {
                return $this->result('SAFE_STOP_ARGUMENTS', $apply, ['required'=>'--outlet=CODE --modifier-id=ID; --apply needs --confirm=FINGERPRINT'], self::FAILURE);
            }
            if (!$catalog->schemaReady() || !Schema::hasColumn('pos_modifiers', 'updated_at')) {
                return $this->result('SAFE_STOP_SCHEMA_NOT_READY', $apply, [], self::FAILURE);
            }

            $operation = function () use ($apply, $code, $mid, $scope, $catalog) {
                // Same lock order as modifier CRUD: outlet first, then modifier.
                $outletQuery = $scope->activeOutlets()->whereRaw('LOWER(TRIM(code)) = ?', [mb_strtolower($code)])
                    ->orderBy('id')->limit(2);
                if ($apply) $outletQuery->lockForUpdate();
                $outlets = $outletQuery->get(['id', 'code']);
                if ($outlets->count() !== 1) return ['status'=>'SAFE_STOP_OUTLET_NOT_FOUND_OR_AMBIGUOUS'];
                $outlet = $outlets->first();
                $oid = (string) $outlet->id;

                $query = DB::table('pos_modifiers')->where('outlet_id', $oid)->where('id', $mid);
                if ($apply) $query->lockForUpdate();
                $modifier = $query->first();
                if (!$modifier) return ['status'=>'SAFE_STOP_MODIFIER_NOT_IN_OUTLET'];
                $identity = ['outlet_code'=>(string) $outlet->code, 'outlet_id'=>$oid,
                    'modifier_id'=>$mid, 'name'=>(string) $modifier->name, 'scope_group_id'=>$modifier->scope_group_id ?? null];
                if ($modifier->deleted_at === null) return ['status'=>'ALREADY_PRESENT', 'identity'=>$identity];
                if (!(bool) $modifier->is_active) return ['status'=>'SAFE_STOP_MODIFIER_INACTIVE', 'identity'=>$identity];

                $conflict = DB::table('pos_modifiers')->where('outlet_id', $oid)->whereNull('deleted_at')
                    ->where(function ($q) use ($modifier) {
                        $q->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim((string) $modifier->name))]);
                        if (!empty($modifier->scope_group_id)) $q->orWhere('scope_group_id', $modifier->scope_group_id);
                    })->exists();
                if ($conflict) return ['status'=>'SAFE_STOP_EXISTING_NAME_OR_GROUP', 'identity'=>$identity];

                $notes = DB::table('pos_modifier_notes')->where('modifier_id', $mid)->orderBy('sort_order')->orderBy('id')->get();
                $rules = DB::table('pos_modifier_assignments')->where('modifier_id', $mid)->orderBy('assignable_type')->orderBy('assignable_id')->get();
                $ids = $rules->where('assignable_type', 'product')->pluck('assignable_id')->map(fn ($id)=>(string)$id)->all();
                $categories = $rules->where('assignable_type', 'category')->pluck('assignable_id')->map(fn ($id)=>(string)$id)->all();
                $eligible = $catalog->eligibleProducts($oid);
                $matches = $eligible->filter(fn ($p)=>in_array((string)$p->id,$ids,true)
                    || in_array((string)($p->category_id ?? ''),$categories,true))->values();
                $nonBlank = $notes->filter(fn ($n)=>trim((string)$n->note)!=='')->values();
                $summary = $identity + [
                    'deleted_at'=>$modifier->deleted_at, 'note_count'=>$nonBlank->count(),
                    'notes'=>$nonBlank->pluck('note')->values()->all(),
                    'product_assignments'=>count($ids), 'category_assignments'=>count($categories),
                    'eligible_matching_products'=>$matches->count(),
                ];
                if ($matches->isEmpty() || $nonBlank->isEmpty()) {
                    return ['status'=>'SAFE_STOP_NO_ELIGIBLE_MATCH_OR_NOTES', 'preview'=>$summary];
                }

                $fingerprint = hash('sha256', json_encode([$identity, (array)$modifier, $notes->all(), $rules->all(),
                    $matches->pluck('id')->values()->all()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                if (!$apply) return ['status'=>'READY_TO_RESTORE', 'preview'=>$summary, 'confirm'=>$fingerprint];
                if (!hash_equals($fingerprint, (string)$this->option('confirm'))) {
                    return ['status'=>'SAFE_STOP_PREVIEW_CHANGED', 'preview'=>$summary, 'confirm'=>$fingerprint];
                }

                $changed = DB::table('pos_modifiers')->where('outlet_id', $oid)->where('id', $mid)
                    ->whereNotNull('deleted_at')->update(['deleted_at'=>null, 'updated_at'=>now()]);
                return ['status'=>$changed === 1 ? 'RESTORED_EXACT_OUTLET' : 'SAFE_STOP_ROW_CHANGED',
                    'identity'=>$identity, 'database_writes'=>$changed];
            };

            $result = $apply ? DB::transaction($operation) : $operation();
            $status = $result['status'];
            unset($result['status']);
            return $this->result($status, $apply, $result, str_starts_with($status, 'SAFE_STOP') ? self::FAILURE : self::SUCCESS);
        } catch (Throwable $e) {
            return $this->result('SAFE_STOP_RESTORE_ERROR', $apply, ['error_type'=>get_class($e)], self::FAILURE);
        }
    }

    private function result(string $status, bool $apply, array $body, int $exit = self::SUCCESS): int
    {
        $this->line(json_encode([
            'contract'=>'ERP-FIX-POS-2-V1-I02-MODIFIER-OUTLET', 'mode'=>$apply?'APPLY':'DRY_RUN', 'status'=>$status,
            'database_writes'=>(int)($body['database_writes'] ?? 0),
        ] + $body, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        return $exit;
    }
}
