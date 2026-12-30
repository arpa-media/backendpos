<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use App\Models\User;
use App\Services\PosModifierCatalogService;
use App\Services\PosModifierOutletScope;
use App\Support\Auth\UserAuthContextResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

final class ErpFixPos2I02ModifierAuditCommand extends Command
{
    protected $signature = 'erp:fix-pos-2:i02-audit
        {--outlet= : Required outlet code, e.g. BK}
        {--compare= : Optional known working outlet code}
        {--channel=DINE_IN : DINE_IN, TAKEAWAY or DELIVERY}
        {--product-id= : Optional exact product ID projection}
        {--cashier-nisj= : Optional cashier scope probe (NISJ omitted from output)}
        {--json : JSON output}';

    protected $description = 'Read-only audit modifier distribution and exact outlet catalog projection';

    public function handle(PosModifierCatalogService $catalog, PosModifierOutletScope $scope): int
    {
        try {
            $code = trim((string) $this->option('outlet'));
            $channel = strtoupper(trim((string) $this->option('channel')));
            if ($code === '' || !in_array($channel, ['DINE_IN', 'TAKEAWAY', 'DELIVERY'], true)) {
                return $this->result('SAFE_STOP_ARGUMENTS', ['required' => '--outlet=CODE; valid --channel'], self::FAILURE);
            }
            if (!$catalog->schemaReady() || !Schema::hasColumns('outlets', ['id', 'code', 'name', 'type'])) {
                return $this->result('SAFE_STOP_SCHEMA_NOT_READY', [], self::FAILURE);
            }
            $target = $this->outlet($code, $scope);
            $report = $this->inspect($target, $channel, $catalog, (string) $this->option('product-id'));
            $compareCode = trim((string) $this->option('compare'));
            $compare = $compareCode !== ''
                ? $this->inspect($this->outlet($compareCode, $scope), $channel, $catalog, '') : null;

            $cashier = null;
            if ($this->option('cashier-nisj') !== null) {
                // Existing resolver only reads auth context; no login, token or
                // Access Matrix synchronization is performed by this audit.
                $key = mb_strtolower(trim((string) $this->option('cashier-nisj')));
                $users = User::query()->whereRaw('LOWER(TRIM(nisj)) = ?', [$key])->limit(2)->get();
                if ($users->count() !== 1) {
                    $cashier = ['status' => 'USER_NOT_FOUND_OR_AMBIGUOUS'];
                } else {
                    $user = $users->first();
                    $ctx = app(UserAuthContextResolver::class)->resolve($user);
                    $cashier = [
                        'status' => 'RESOLVED',
                        'user_active' => (bool) ($ctx['is_active'] ?? false),
                        'scope_mode' => $ctx['scope_mode'] ?? null,
                        'scope_locked' => (bool) ($ctx['scope_locked'] ?? false),
                        'resolved_outlet_id' => $ctx['resolved_outlet_id'] ?? null,
                        'resolved_outlet_code' => $ctx['resolved_outlet_code'] ?? null,
                        'matches_target' => (string) ($ctx['resolved_outlet_id'] ?? '') === (string) $target->id,
                    ];
                }
            }

            $permissionCatalog = [];
            foreach (['product.view', 'modifier.view', 'modifier.create', 'modifier.update', 'modifier.delete'] as $permission) {
                $permissionCatalog[$permission] = Schema::hasColumns('permissions', ['name', 'guard_name'])
                    && DB::table('permissions')->where('name', $permission)
                        ->where('guard_name', config('auth.defaults.guard', 'web'))->exists();
            }
            $matrix = Schema::hasColumns('access_menus', ['code', 'permission_view', 'is_active'])
                && DB::table('access_menus')->where('permission_view', 'modifier.view')->where('is_active', true)->exists();

            $review = $report['products_with_modifier_notes'] === 0
                || $report['active_modifiers_without_visible_notes'] > 0
                || $report['duplicate_active_group_count'] > 0
                || ($report['sellable_products_with_modifier_notes'] === 0)
                || ($cashier !== null && (($cashier['status'] ?? '') !== 'RESOLVED'
                    || (($cashier['scope_locked'] ?? false) && !($cashier['matches_target'] ?? false))));
            $permissionReview = !$matrix || in_array(false, $permissionCatalog, true);
            return $this->result($permissionReview ? 'READ_ONLY_PERMISSION_CATALOG_REVIEW'
                : ($review ? 'READ_ONLY_DATA_REVIEW' : 'READ_ONLY_PASS_HTTP_UAT_PENDING'), [
                'target' => $report, 'comparison' => $compare, 'cashier_scope_probe' => $cashier,
                'permission_catalog' => $permissionCatalog, 'modifier_matrix_menu_active' => $matrix,
                'note' => 'No repair performed. Check live APK product HTTP status and X-POS-Resolved-Outlet-Id; audit is not HTTP UAT.',
            ]);
        } catch (Throwable $e) {
            return $this->result('SAFE_STOP_AUDIT_ERROR', ['error_type' => get_class($e)], self::FAILURE);
        }
    }

    private function outlet(string $code, PosModifierOutletScope $scope): Outlet
    {
        $rows = $scope->activeOutlets()->whereRaw('LOWER(TRIM(code)) = ?', [mb_strtolower(trim($code))])
            ->limit(2)->get(['id', 'code', 'name']);
        if ($rows->count() !== 1) {
            throw new RuntimeException('Active outlet code not found or ambiguous');
        }
        return $rows->first();
    }

    private function inspect(Outlet $outlet, string $channel, PosModifierCatalogService $catalog, string $productId): array
    {
        $outletId = (string) $outlet->id;
        $eligible = $catalog->eligibleProducts($outletId);
        $projection = $catalog->project($outletId, $eligible);
        $scopeGroup = Schema::hasColumn('pos_modifiers', 'scope_group_id');
        $columns = ['id', 'outlet_id', 'name', 'is_active', 'deleted_at', 'sort_order'];
        if ($scopeGroup) {
            $columns[] = 'scope_group_id';
        }
        $all = DB::table('pos_modifiers')->where('outlet_id', $outletId)
            ->orderBy('sort_order')->orderBy('name')->orderBy('id')->get($columns);
        $active = $all->filter(fn ($m) => (bool) $m->is_active && $m->deleted_at === null)->values();
        $deleted = $all->filter(fn ($m) => $m->deleted_at !== null)->values();
        $activeIds = $active->pluck('id')->all();
        $assignments = DB::table('pos_modifier_assignments')->whereIn('modifier_id', $activeIds)->get()->groupBy('modifier_id');
        $notes = DB::table('pos_modifier_notes')->whereIn('modifier_id', $activeIds)
            ->whereNotNull('note')->whereRaw("TRIM(note) <> ''")->get()->groupBy('modifier_id');

        $productsWithNotes = [];
        $visibleCounts = [];
        foreach ($projection as $pid => $payload) {
            if ($payload['modifier_notes'] !== []) {
                $productsWithNotes[] = (string) $pid;
            }
            foreach ($payload['modifiers'] as $modifier) {
                if ($modifier['notes'] !== []) {
                    $mid = $modifier['id'];
                    $visibleCounts[$mid] = ($visibleCounts[$mid] ?? 0) + 1;
                }
            }
        }
        $summaries = $active->map(function ($m) use ($assignments, $notes, $visibleCounts) {
            $rules = $assignments->get($m->id, collect());
            $noteCount = $notes->get($m->id, collect())->count();
            $matching = $visibleCounts[$m->id] ?? 0;
            return [
                'id' => (string) $m->id, 'name' => (string) $m->name,
                'scope_group_id' => $m->scope_group_id ?? null,
                'product_assignments' => $rules->where('assignable_type', 'product')->count(),
                'category_assignments' => $rules->where('assignable_type', 'category')->count(),
                'note_count' => $noteCount,
                'products_with_visible_notes' => $matching,
                'status' => $rules->isEmpty() ? 'NO_ASSIGNMENT'
                    : ($noteCount === 0 ? 'NO_NOTES' : ($matching === 0 ? 'NO_ELIGIBLE_PRODUCT_MATCH' : 'PROJECTED')),
            ];
        })->all();

        // ProductService loads variants by outlet and channel; APK also requires
        // a positive price to show a sellable item. Keep this an audit, not an
        // automatic price/availability change.
        $sellableIds = null;
        if (Schema::hasColumns('product_variants', ['id', 'outlet_id', 'product_id', 'is_active', 'deleted_at'])
            && Schema::hasColumns('product_variant_prices', ['variant_id', 'outlet_id', 'channel', 'price'])) {
            $sellableIds = DB::table('product_variants as v')
                ->join('product_variant_prices as vp', 'vp.variant_id', '=', 'v.id')
                ->where('v.outlet_id', $outletId)->where('vp.outlet_id', $outletId)
                ->where('v.is_active', true)->whereNull('v.deleted_at')
                ->where('vp.channel', $channel)->where('vp.price', '>', 0)
                ->whereIn('v.product_id', $eligible->pluck('id')->all())
                ->distinct()->pluck('v.product_id')->map(fn ($id) => (string) $id)->all();
        }

        $groupDuplicates = $scopeGroup ? $all->filter(fn ($m) => $m->deleted_at === null && !empty($m->scope_group_id))
            ->groupBy('scope_group_id')->filter(fn ($rows) => $rows->count() > 1)->count() : 0;

        return [
            'outlet_id' => $outletId, 'outlet_code' => (string) $outlet->code, 'outlet_name' => (string) $outlet->name,
            'channel' => $channel, 'modifier_rows' => $all->count(), 'active_modifier_rows' => $active->count(),
            'inactive_not_deleted_rows' => $all->count() - $active->count() - $deleted->count(),
            'soft_deleted_modifier_rows' => $deleted->count(),
            'scope_group_supported' => $scopeGroup, 'duplicate_active_group_count' => $groupDuplicates,
            'catalog_eligible_products' => $eligible->count(),
            'products_with_modifier_notes' => count($productsWithNotes),
            'sellable_products_for_channel' => $sellableIds === null ? null : count($sellableIds),
            'sellable_products_with_modifier_notes' => $sellableIds === null ? null : count(array_intersect($sellableIds, $productsWithNotes)),
            'active_modifiers_without_visible_notes' => count(array_filter($summaries, fn ($m) => $m['status'] !== 'PROJECTED')),
            'active_modifier_details' => array_slice($summaries, 0, 100),
            'soft_deleted_sample' => $deleted->take(50)->map(fn ($m) => [
                'id' => (string) $m->id, 'name' => (string) $m->name,
                'scope_group_id' => $m->scope_group_id ?? null, 'deleted_at' => $m->deleted_at,
            ])->all(),
            'product_probe' => trim($productId) === '' ? null : [
                'eligible' => array_key_exists(trim($productId), $projection),
                'sellable_for_channel' => $sellableIds === null ? null : in_array(trim($productId), $sellableIds, true),
                'payload' => $projection[trim($productId)] ?? null,
            ],
        ];
    }

    private function result(string $status, array $body, int $exit = self::SUCCESS): int
    {
        $this->line(json_encode([
            'contract' => 'ERP-FIX-POS-2-V1-I02-MODIFIER-OUTLET',
            'mode' => 'READ_ONLY', 'status' => $status, 'database_writes' => 0,
        ] + $body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        return $exit;
    }
}
