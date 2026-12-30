<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use App\Services\FixPos3I02ModifierPlan as Plan;
use App\Services\PosModifierCatalogService;
use App\Services\PosModifierOutletScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Explicit maintenance operation, not reachable through any HTTP route.
 * Inserts missing groups only. Never changes source/target existing rows.
 */
final class ErpFixPos3I02CopyMissingModifiersCommand extends Command
{
    protected $signature = 'erp:fix-pos-3:i02-copy-missing
        {--source= : Exact active reference outlet code}
        {--target= : Exact active new outlet code}
        {--modifier-id= : Optional exact source modifier ID}
        {--apply : Explicit inserts; preview is the default}
        {--confirm= : SHA-256 fingerprint from preview}
        {--ack-hpp-review : Acknowledge new group/note IDs need HPP/recipe mapping review}';

    protected $description = 'Preview and explicitly insert missing modifier master groups into one outlet only';

    public function handle(PosModifierCatalogService $catalog, PosModifierOutletScope $scope): int
    {
        $apply = (bool) $this->option('apply');
        $mode = $apply ? 'APPLY' : 'PREVIEW';
        try {
            $sourceCode = trim((string) $this->option('source'));
            $targetCode = trim((string) $this->option('target'));
            $selector = trim((string) $this->option('modifier-id'));
            if ($sourceCode === '' || $targetCode === '') {
                return $this->result($mode, 'SAFE_STOP_ARGUMENTS', [], 0, self::FAILURE);
            }
            if ($apply && (!preg_match('/^[0-9a-f]{64}$/D', (string) $this->option('confirm')) || !$this->option('ack-hpp-review'))) {
                return $this->result($mode, 'SAFE_STOP_CONFIRMATION_REQUIRED', [
                    'required' => '--confirm=<preview fingerprint> --ack-hpp-review',
                ], 0, self::FAILURE);
            }
            if (!$catalog->schemaReady() || !$this->writeSchemaReady()) {
                return $this->result($mode, 'SAFE_STOP_SCHEMA_NOT_READY', [], 0, self::FAILURE);
            }
            $source = $this->outlet($scope, $sourceCode);
            $target = $this->outlet($scope, $targetCode);
            if ((string) $source->id === (string) $target->id) {
                return $this->result($mode, 'SAFE_STOP_SAME_OUTLET', [], 0, self::FAILURE);
            }
            if (!$apply) {
                $plan = $this->plan($catalog, $source, $target, $selector);
                return $this->result($mode, $plan['insert'] ? 'READY_TO_APPLY' : 'NO_MISSING_CONFIG', [
                    'fingerprint' => Plan::fingerprint($plan), 'plan' => $plan,
                    'next' => 'Review target and HPP mapping; apply only during a master-data maintenance window.',
                ]);
            }

            // Existing ModifierController locks outlet rows in ID order as well.
            // Stop concurrent master edits during apply (including product catalog).
            $outcome = DB::transaction(function () use ($catalog, $scope, $source, $target, $selector) {
                $locked = DB::table('outlets')->whereIn('id', [$source->id, $target->id])
                    ->orderBy('id')->lockForUpdate()->get(['id']);
                if ($locked->count() !== 2) throw new RuntimeException('Outlet changed');
                $freshSource = $this->outlet($scope, (string) $source->code);
                $freshTarget = $this->outlet($scope, (string) $target->code);
                if ((string) $freshSource->id !== (string) $source->id || (string) $freshTarget->id !== (string) $target->id) {
                    throw new RuntimeException('Outlet changed');
                }
                $plan = $this->plan($catalog, $freshSource, $freshTarget, $selector, true);
                $fingerprint = Plan::fingerprint($plan);
                if (!hash_equals($fingerprint, (string) $this->option('confirm'))) {
                    return ['status' => 'SAFE_STOP_PREVIEW_CHANGED', 'fingerprint' => $fingerprint, 'created' => [], 'writes' => 0];
                }
                if ($plan['insert'] === []) {
                    return ['status' => 'NO_MISSING_CONFIG', 'fingerprint' => $fingerprint, 'created' => [], 'writes' => 0];
                }
                $created = [];
                $writes = 0;
                $now = now();
                foreach ($plan['insert'] as $group) {
                    $id = (string) Str::ulid();
                    $row = [
                        'id' => $id, 'outlet_id' => (string) $target->id,
                        'name' => $group['name'], 'sort_order' => $group['sort_order'],
                        'is_active' => true, 'deleted_at' => null, 'created_at' => $now, 'updated_at' => $now,
                    ];
                    if ($plan['scope_group_supported']) $row['scope_group_id'] = $group['scope_group_id'];
                    DB::table('pos_modifiers')->insert($row);
                    $writes++;
                    $noteIds = [];
                    foreach ($group['notes'] as $note) {
                        $noteId = (string) Str::ulid();
                        DB::table('pos_modifier_notes')->insert([
                            'id' => $noteId, 'modifier_id' => $id, 'note' => $note['note'],
                            'sort_order' => $note['sort_order'], 'created_at' => $now, 'updated_at' => $now,
                        ]);
                        $noteIds[] = ['source_note_id' => $note['source_note_id'], 'target_note_id' => $noteId];
                        $writes++;
                    }
                    foreach ($group['assignments'] as $rule) {
                        DB::table('pos_modifier_assignments')->insert($rule + [
                            'id' => (string) Str::ulid(), 'modifier_id' => $id, 'created_at' => $now, 'updated_at' => $now,
                        ]);
                        $writes++;
                    }
                    $created[] = ['source_modifier_id' => $group['source_modifier_id'], 'target_modifier_id' => $id,
                        'name' => $group['name'], 'note_ids' => $noteIds, 'assignment_count' => count($group['assignments'])];
                }
                return ['status' => 'APPLIED_HPP_REVIEW_REQUIRED', 'fingerprint' => $fingerprint, 'created' => $created, 'writes' => $writes];
            }, 3);
            return $this->result($mode, $outcome['status'], [
                'source' => (string) $source->code, 'target' => (string) $target->code,
                'fingerprint' => $outcome['fingerprint'], 'created' => $outcome['created'],
                'note' => 'New local IDs only. No automatic COGS/recipe mapping or restore. Run audit again before go-live.',
            ], $outcome['writes'], str_starts_with($outcome['status'], 'SAFE_STOP') ? self::FAILURE : self::SUCCESS);
        } catch (Throwable $e) {
            // Transaction rollback on error. Do not output SQL/bindings.
            return $this->result($mode, 'SAFE_STOP_ERROR', ['error_type' => get_class($e)], 0, self::FAILURE);
        }
    }

    private function writeSchemaReady(): bool
    {
        return Schema::hasColumns('pos_modifiers', ['created_at', 'updated_at'])
            && Schema::hasColumns('pos_modifier_notes', ['created_at', 'updated_at'])
            && Schema::hasColumns('pos_modifier_assignments', ['id', 'created_at', 'updated_at']);
    }

    private function outlet(PosModifierOutletScope $scope, string $code): Outlet
    {
        $rows = $scope->activeOutlets()->whereRaw('LOWER(TRIM(code)) = ?', [mb_strtolower(trim($code))])->limit(2)->get();
        if ($rows->count() !== 1) throw new RuntimeException('Active outlet not found or ambiguous');
        return $rows->first();
    }

    private function plan(PosModifierCatalogService $catalog, Outlet $source, Outlet $target, string $selector, bool $lock = false): array
    {
        $sourceId = (string) $source->id;
        $targetId = (string) $target->id;
        $scopeGroup = Schema::hasColumn('pos_modifiers', 'scope_group_id');
        $columns = ['id', 'name', 'sort_order', 'is_active', 'deleted_at'];
        if ($scopeGroup) $columns[] = 'scope_group_id';
        $sourceQuery = DB::table('pos_modifiers')->where('outlet_id', $sourceId)->orderBy('id');
        $targetQuery = DB::table('pos_modifiers')->where('outlet_id', $targetId)->orderBy('id');
        if ($lock) {
            $sourceQuery->lockForUpdate();
            $targetQuery->lockForUpdate();
        }
        $sourceRows = $sourceQuery->get($columns);
        $targetRows = $targetQuery->get($columns);
        $sourceEligible = $catalog->eligibleProducts($sourceId)->map(fn ($row) => (array) $row)->all();
        $targetEligible = $catalog->eligibleProducts($targetId)->map(fn ($row) => (array) $row)->all();
        $insert = $skip = [];
        if ($selector !== '' && !$sourceRows->contains(fn ($row) => (string) $row->id === $selector)) {
            throw new RuntimeException('Source modifier not found');
        }
        foreach ($sourceRows as $m) {
            if ($selector !== '' && (string) $m->id !== $selector) continue;
            $id = (string) $m->id;
            $name = trim((string) $m->name);
            $group = $scopeGroup && !empty($m->scope_group_id) ? (string) $m->scope_group_id : null;
            $reason = null;
            $matches = [];
            if (!(bool) $m->is_active || $m->deleted_at !== null || $name === '') {
                $reason = 'SOURCE_INACTIVE_DELETED_OR_EMPTY';
            } else {
                // Same SQL collation and trimmed-name matching as existing CRUD;
                // include inactive/deleted target rows to prevent duplicate/restore.
                $matchQuery = function (string $outletId) use ($group, $name) {
                    return DB::table('pos_modifiers')->where('outlet_id', $outletId)
                        ->where(function ($q) use ($group, $name) {
                            $q->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)]);
                            if ($group !== null) $q->orWhere('scope_group_id', $group);
                        })->orderBy('id');
                };
                $sourceMatches = $matchQuery($sourceId)->whereNull('deleted_at')->pluck('id')->all();
                $matches = $matchQuery($targetId)->pluck('id')->all();
                if (count($sourceMatches) !== 1) $reason = 'SOURCE_AMBIGUOUS';
                elseif ($matches !== []) $reason = 'TARGET_EXISTS_ACTIVE_INACTIVE_OR_DELETED';
            }
            if ($reason !== null) {
                $skip[] = ['source_modifier_id' => $id, 'name' => $name, 'reason' => $reason, 'matching_target_ids' => $matches];
                continue;
            }
            $notesQuery = DB::table('pos_modifier_notes')->where('modifier_id', $id)->orderBy('sort_order')->orderBy('id');
            $rulesQuery = DB::table('pos_modifier_assignments')->where('modifier_id', $id)->orderBy('assignable_type')->orderBy('assignable_id');
            if ($lock) { $notesQuery->lockForUpdate(); $rulesQuery->lockForUpdate(); }
            $rawNotes = $notesQuery->get(['id', 'note', 'sort_order'])->map(fn ($v) => (array) $v)->all();
            $rawRules = $rulesQuery->get(['assignable_type', 'assignable_id'])->map(fn ($v) => (array) $v)->all();
            $notes = Plan::notes($rawNotes);
            $rules = Plan::rules($rawRules, $sourceEligible, $targetEligible);
            if ($notes === null || $rules['accepted'] === []) {
                $skip[] = ['source_modifier_id' => $id, 'name' => $name,
                    'reason' => $notes === null ? 'NO_VALID_UNAMBIGUOUS_NOTES' : 'NO_ELIGIBLE_TARGET_RULE',
                    'excluded_assignments' => $rules['excluded']];
                continue;
            }
            $insert[] = [
                'source_modifier_id' => $id, 'name' => $name, 'sort_order' => (int) $m->sort_order,
                'scope_group_id' => $group, 'notes' => $notes,
                'assignments' => $rules['accepted'], 'excluded_assignments' => $rules['excluded'],
                'source_hpp_references' => $this->hppReferences($id, array_column($notes, 'source_note_id')),
            ];
        }
        // Include entire existing group state and target eligibility in preview
        // fingerprint. No cross-outlet assignment remapping by name or slug.
        return [
            'source' => ['id' => $sourceId, 'code' => (string) $source->code],
            'target' => ['id' => $targetId, 'code' => (string) $target->code],
            'selector' => $selector, 'scope_group_supported' => $scopeGroup,
            'source_group_state_sha256' => Plan::fingerprint($sourceRows->map(fn ($v) => (array) $v)->all()),
            'target_group_state_sha256' => Plan::fingerprint($targetRows->map(fn ($v) => (array) $v)->all()),
            'source_eligible_sha256' => Plan::fingerprint($sourceEligible),
            'target_eligible_sha256' => Plan::fingerprint($targetEligible),
            'source_eligible_count' => count($sourceEligible), 'target_eligible_count' => count($targetEligible),
            'insert' => $insert, 'skip' => $skip,
            'hpp_review_required' => true,
        ];
    }

    private function hppReferences(string $id, array $noteIds): array
    {
        $refs = [];
        foreach (['cogs_v10_ingredient_mappings', 'cogs_v13_i22_recipe_versions'] as $table) {
            $refs[$table] = Schema::hasColumns($table, ['modifier_id', 'modifier_note_id'])
                ? DB::table($table)->where(fn ($q) => $q->where('modifier_id', $id)->orWhereIn('modifier_note_id', $noteIds))->count()
                : null;
        }
        return $refs;
    }

    private function result(string $mode, string $status, array $body, int $writes = 0, int $exit = self::SUCCESS): int
    {
        $this->line(json_encode([
            'contract' => 'ERP-FIX-POS-3-V1-I02-MODIFIER-NEW-OUTLET', 'mode' => $mode,
            'status' => $status, 'database_writes' => $writes,
        ] + $body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        return $exit;
    }
}
