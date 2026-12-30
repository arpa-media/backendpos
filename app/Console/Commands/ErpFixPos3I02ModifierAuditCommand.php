<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use App\Models\User;
use App\Services\PosModifierCatalogService;
use App\Services\PosModifierOutletScope;
use App\Services\PosProvisionService;
use App\Services\UserManagementService;
use App\Support\Auth\UserAuthContextResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

final class ErpFixPos3I02ModifierAuditCommand extends Command
{
    protected $signature = 'erp:fix-pos-3:i02-audit
        {--outlet= : Target active outlet code}
        {--compare= : Optional working outlet code}
        {--channel=ALL : ALL, DINE_IN, TAKEAWAY, DELIVERY}
        {--product-id= : Optional exact product ID}
        {--cashier-nisj= : Optional cashier scope and permission check; omitted from output}
        {--json : JSON output}';

    protected $description = 'Read-only modifier master, online/provision catalog and POS permission audit';

    public function handle(PosModifierCatalogService $catalog, PosModifierOutletScope $scope, PosProvisionService $provision): int
    {
        try {
            $channel = strtoupper(trim((string) $this->option('channel')));
            $channels = ['DINE_IN', 'TAKEAWAY', 'DELIVERY'];
            if ($channel !== 'ALL' && !in_array($channel, $channels, true)) {
                return $this->result('SAFE_STOP_ARGUMENTS', [], self::FAILURE);
            }
            if (!$catalog->schemaReady()) {
                return $this->result('SAFE_STOP_SCHEMA_NOT_READY', [], self::FAILURE);
            }
            $target = $this->outlet($scope, (string) $this->option('outlet'));
            $compareCode = trim((string) $this->option('compare'));
            $comparison = $compareCode !== '' ? $this->outlet($scope, $compareCode) : null;
            $productId = trim((string) $this->option('product-id'));
            $cashier = $this->cashier($target);
            $permissions = $this->permissions();
            $reports = [];
            $review = false;
            foreach ($channel === 'ALL' ? $channels : [$channel] as $ch) {
                // Reuse existing detailed, read-only Fix POS 2 audit. No repairs.
                $args = ['--outlet' => (string) $target->code, '--channel' => $ch, '--json' => true];
                if ($comparison) $args['--compare'] = (string) $comparison->code;
                if ($productId !== '') $args['--product-id'] = $productId;
                $exit = Artisan::call('erp:fix-pos-2:i02-audit', $args);
                $detail = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
                if ($exit !== 0 || !isset($detail['target'])) {
                    throw new RuntimeException('Existing master audit failed');
                }
                $targetProbe = $this->probe($target, $ch, $productId, $catalog, $provision);
                $compareProbe = $comparison ? $this->probe($comparison, $ch, $productId, $catalog, $provision) : null;
                $review = $review || $detail['status'] !== 'READ_ONLY_PASS_HTTP_UAT_PENDING'
                    || $targetProbe['status'] !== 'PAYLOAD_PARITY'
                    || $targetProbe['sellable_products_with_notes'] === 0
                    || ($productId !== '' && (($targetProbe['product_probe']['provision']['modifier_notes'] ?? []) === []))
                    || ($compareProbe && $compareProbe['status'] !== 'PAYLOAD_PARITY');
                $reports[$ch] = [
                    'target_master' => $detail['target'],
                    'comparison_master' => $detail['comparison'],
                    'target_provision_vs_online_projection' => $targetProbe,
                    'comparison_provision_vs_online_projection' => $compareProbe,
                ];
            }
            $permissionReview = !$permissions['matrix_menu_matches'] || in_array(false, $permissions['spatie_catalog'], true)
                || ($cashier !== null && ($cashier['status'] !== 'RESOLVED'
                    || !$cashier['active'] || !$cashier['matches_target']
                    || !$cashier['matrix_product_view'] || !$cashier['spatie_product_view']));
            return $this->result($permissionReview ? 'READ_ONLY_PERMISSION_REVIEW'
                : ($review ? 'READ_ONLY_DATA_REVIEW' : 'READ_ONLY_PASS_HTTP_UAT_PENDING'), [
                'outlet' => (string) $target->code, 'compare' => $comparison?->code,
                'channels' => $reports, 'permission_catalog' => $permissions, 'cashier' => $cashier,
                'note' => 'Projection parity, not authenticated HTTP. No tax initialization, login, provisioning writes or master repairs. Refresh APK data safely; do not clear app storage.',
            ]);
        } catch (Throwable $e) {
            return $this->result('SAFE_STOP_AUDIT_ERROR', ['error_type' => get_class($e)], self::FAILURE);
        }
    }

    private function outlet(PosModifierOutletScope $scope, string $code): Outlet
    {
        if (trim($code) === '') throw new RuntimeException('Outlet code required');
        $rows = $scope->activeOutlets()->whereRaw('LOWER(TRIM(code)) = ?', [mb_strtolower(trim($code))])->limit(2)->get();
        if ($rows->count() !== 1) throw new RuntimeException('Active outlet not found or ambiguous');
        return $rows->first();
    }

    private function probe(Outlet $outlet, string $channel, string $productId, PosModifierCatalogService $catalog, PosProvisionService $provision): array
    {
        $outletId = (string) $outlet->id;
        $expected = $catalog->project($outletId, $catalog->eligibleProducts($outletId));
        $payload = $provision->modifierProvisionCatalog($outlet, $channel);
        $actual = [];
        $mismatches = [];
        $sellable = [];
        $withNotes = 0;
        $sellableWithNotes = 0;
        foreach ($payload['products'] as $row) {
            $id = $row['id'];
            $actual[$id] = [
                'modifiers' => $row['modifiers'] ?? null,
                'modifier_notes' => $row['modifier_notes'] ?? null,
            ];
            if ($actual[$id] !== ($expected[$id] ?? null)) $mismatches[] = $id;
            $canSell = false;
            foreach ($row['variants'] as $variant) {
                foreach ($variant['prices'] as $price) {
                    if ($variant['is_active'] && $price['channel'] === $channel && $price['price'] > 0) $canSell = true;
                }
            }
            if ($canSell) $sellable[$id] = true;
            if (!empty($actual[$id]['modifier_notes'])) {
                $withNotes++;
                if ($canSell) $sellableWithNotes++;
            }
        }
        $missing = array_keys(array_diff_key($expected, $actual));
        return [
            'status' => $payload['modifier_catalog_status'] === 'READY' && $mismatches === [] && $missing === []
                ? 'PAYLOAD_PARITY' : 'PAYLOAD_REVIEW',
            'modifier_catalog_status' => $payload['modifier_catalog_status'],
            'eligible_online_products' => count($expected), 'provision_products' => count($actual),
            'products_with_notes' => $withNotes, 'sellable_products' => count($sellable),
            'sellable_products_with_notes' => $sellableWithNotes,
            'mismatch_count' => count($mismatches), 'mismatch_sample' => array_slice($mismatches, 0, 30),
            'missing_count' => count($missing), 'missing_sample' => array_slice($missing, 0, 30),
            'product_probe' => $productId === '' ? null : [
                'sellable_for_channel' => isset($sellable[$productId]),
                'online_projection' => $expected[$productId] ?? null, 'provision' => $actual[$productId] ?? null,
            ],
        ];
    }

    private function permissions(): array
    {
        $fields = [
            'permission_view' => 'modifier.view', 'permission_create' => 'modifier.create',
            'permission_update' => 'modifier.update', 'permission_delete' => 'modifier.delete',
        ];
        $names = array_merge(['product.view'], array_values($fields));
        $catalog = [];
        foreach ($names as $name) {
            $catalog[$name] = Schema::hasColumns('permissions', ['name', 'guard_name'])
                && DB::table('permissions')->where('guard_name', 'web')->where('name', $name)->exists();
        }
        $menu = Schema::hasColumns('access_menus', array_merge(['code', 'is_active'], array_keys($fields)))
            ? DB::table('access_menus')->where('code', 'sales-modifier')->where('is_active', true)->first() : null;
        $matches = $menu !== null;
        foreach ($fields as $field => $name) $matches = $matches && ($menu->{$field} ?? null) === $name;
        return ['matrix_menu_matches' => $matches, 'spatie_catalog' => $catalog];
    }

    private function cashier(Outlet $target): ?array
    {
        $key = trim((string) $this->option('cashier-nisj'));
        if ($key === '') return null;
        $users = User::query()->whereRaw('LOWER(TRIM(nisj)) = ?', [mb_strtolower($key)])->limit(2)->get();
        if ($users->count() !== 1) return ['status' => 'USER_NOT_FOUND_OR_AMBIGUOUS'];
        $user = $users->first();
        $ctx = app(UserAuthContextResolver::class)->resolve($user);
        $matrix = app(UserManagementService::class)->matrixPermissionNamesForUser($user);
        $spatie = $user->getAllPermissions()->where('guard_name', 'web')->pluck('name')->all();
        return [
            'status' => 'RESOLVED', 'active' => (bool) ($ctx['is_active'] ?? false),
            'scope_mode' => $ctx['scope_mode'] ?? null, 'scope_locked' => (bool) ($ctx['scope_locked'] ?? false),
            'resolved_outlet_code' => $ctx['resolved_outlet_code'] ?? null,
            'matches_target' => (string) ($ctx['resolved_outlet_id'] ?? '') === (string) $target->id,
            'matrix_product_view' => in_array('product.view', $matrix, true),
            'spatie_product_view' => in_array('product.view', $spatie, true),
        ];
    }

    private function result(string $status, array $body, int $exit = self::SUCCESS): int
    {
        $this->line(json_encode([
            'contract' => 'ERP-FIX-POS-3-V1-I02-MODIFIER-NEW-OUTLET', 'mode' => 'READ_ONLY',
            'status' => $status, 'database_writes' => 0,
        ] + $body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        return $exit;
    }
}
