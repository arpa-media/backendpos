<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Http\Controllers\Api\V1\PosController;
use App\Http\Middleware\FixPos3I01SquadLookupMatrix;
use App\Models\User;
use App\Services\DiscountSquadIdentity;
use App\Services\DiscountSquadIdentityResolver;
use App\Services\DiscountSquadService;
use App\Services\FixPos3I01SquadLookupAccess;
use App\Support\Auth\UserAuthContextResolver;
use App\Support\FixPos3I01SquadLookupContract as Contract;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class ErpFixPos3I01SquadLookupAuditCommand extends Command
{
    protected $signature = 'erp:fix-pos-3:i01-audit
        {--nisj= : Exact failing target Squad NISJ; not printed}
        {--cashier-nisj= : Exact cashier login NISJ; not printed}
        {--json : JSON output (always JSON)}';
    protected $description = 'Read-only I01 route, schema, lookup and effective Access Matrix/Spatie probe';

    public function handle(DiscountSquadIdentityResolver $resolver, DiscountSquadService $discount,
        FixPos3I01SquadLookupAccess $access, UserAuthContextResolver $scope): int
    {
        $report = ['contract' => 'ERP-FIX-POS-3-V1-I01-DISCOUNT-SQUAD', 'mode' => 'READ_ONLY',
            'database_writes' => 0, 'checks' => [], 'stage' => 'route'];
        try {
            $route = Route::getRoutes()->match(Request::create('/api/v1/pos/squad-users', 'GET'));
            $middleware = $route->gatherMiddleware();
            foreach (['auth:sanctum','outlet_scope','outlet_timezone',FixPos3I01SquadLookupMatrix::class] as $name) {
                $report['checks']['route_'.$name] = in_array($name, $middleware, true);
            }
            $report['checks']['route_action'] = $route->getActionName() === PosController::class.'@squadUsers';
            $report['stage'] = 'schema';
            $report['checks']['usage_columns'] = Schema::hasColumns('discount_squad_usages',
                ['id','nisj','period_key','user_id','sale_id']);
            $report['checks']['sale_snapshot_columns'] = Schema::hasColumns('sales',
                ['discount_squad_user_id','discount_squad_nisj','discount_squad_name','discount_squad_period_key']);
            foreach (['discount_squad_usages'=>'user_id','sales'=>'discount_squad_user_id'] as $table=>$column) {
                $meta = Schema::hasTable($table) ? collect(Schema::getColumns($table))->firstWhere('name',$column) : null;
                $report['checks'][$table.'_user_nullable'] = (bool) ($meta['nullable'] ?? false);
            }
            $report['checks']['quota_unique'] = Schema::hasTable('discount_squad_usages')
                && collect(Schema::getIndexes('discount_squad_usages'))->contains(function (array $index) {
                    $columns = array_map('strtolower', $index['columns'] ?? []);
                    sort($columns);
                    return ($index['unique'] ?? false) && $columns === ['nisj','period_key'];
                });
            // Include legacy policy-only Edit rows in addition to ordinary View rows.
            $report['checks']['discount_matrix_catalog'] = Schema::hasColumns('access_menus',
                ['is_active','permission_view','permission_create','permission_update','permission_delete'])
                && DB::table('access_menus')->where('is_active', true)->where(function ($q) {
                    foreach (['permission_view','permission_create','permission_update','permission_delete'] as $column) {
                        $q->orWhere($column, Contract::PERMISSION);
                    }
                })->exists();
            $report['checks']['discount_spatie_web_catalog'] = Schema::hasColumns('permissions',['name','guard_name'])
                && DB::table('permissions')->where('guard_name','web')->where('name',Contract::PERMISSION)->exists();

            $report['stage'] = 'master_diagnostics';
            $report['diagnostics'] = $resolver->diagnostics();

            $timezone = Contract::timezone(config('app.timezone', 'Asia/Jakarta'));
            $report['stage'] = 'cashier_probe';
            if ($this->option('cashier-nisj') !== null) {
                $key = DiscountSquadIdentity::key((string) $this->option('cashier-nisj'));
                $users = $key === '' ? collect() : User::query()->whereRaw('LOWER(TRIM(nisj)) = ?',[$key])->limit(2)->get();
                if ($users->count() !== 1) {
                    $report['cashier_probe'] = ['status'=>'USER_NOT_FOUND_OR_AMBIGUOUS'];
                } else {
                    $user = $users->first();
                    $decision = $access->status($user);
                    $effective = $user->getAllPermissions()->contains(fn ($p) =>
                        (string) $p->guard_name === 'web' && (string) $p->name === Contract::PERMISSION);
                    $ctx = $scope->resolve($user);
                    $outletId = $ctx['resolved_outlet_id'] ?? null;
                    $timezone = Contract::timezone($discount->resolveOutletTimezone(is_string($outletId) ? $outletId : null), $timezone);
                    $report['cashier_probe'] = ['status'=>$decision,'matrix_allowed'=>$decision==='ALLOWED',
                        'spatie_web_effective'=>$effective,'parity'=>($decision==='ALLOWED')===$effective,
                        'scope_mode'=>$ctx['scope_mode']??null,'timezone'=>$timezone];
                }
            }
            $report['stage'] = 'exact_lookup_probe';
            if ($this->option('nisj') !== null) {
                $key = DiscountSquadIdentity::key((string) $this->option('nisj'));
                $base = DB::table($resolver->squadTable())->whereRaw('LOWER(TRIM(nisj)) = ?', [$key]);
                $identity = $resolver->find($key);
                $items = $discount->searchUsers($key, 10, $timezone);
                $exact = $items->first(fn ($item) => DiscountSquadIdentity::key($item['nisj']??null) === $key);
                $userCounts = null;
                if ($key !== '' && Schema::hasColumns('users', ['nisj','is_active'])) {
                    $userMatch = DB::table('users')->whereRaw('LOWER(TRIM(nisj)) = ?', [$key]);
                    $userCounts = ['matching_rows'=>(clone $userMatch)->count(),
                        'active_rows'=>(clone $userMatch)->where('is_active', true)->count()];
                }
                // A user-only NISJ is explicitly reported, never silently made
                // eligible without an active HR Squad master row.
                $report['lookup_probe'] = [
                    'login_user_master_counts'=>$userCounts,
                    'matching_rows'=>$key === '' ? 0 : (clone $base)->count(),
                    'non_deleted_rows'=>$key === '' ? 0 : (clone $base)->whereNull('deleted_at')->count(),
                    'active_non_deleted_rows'=>$key === '' ? 0 : (clone $base)->whereNull('deleted_at')
                        ->whereRaw("LOWER(TRIM(status)) = 'active'")->count(),
                    'eligible'=>$identity !== null,
                    'linked_login_user'=>$identity?->userId !== null,
                    'result_count'=>$items->count(),
                    'exact_item_present'=>$exact !== null,
                    'exact_payload_valid'=>$exact !== null && array_diff(
                        ['id','user_id','nisj','name','username','email','period_key','quota_total','quota_used',
                         'quota_remaining','quota_available','quota_message'], array_keys($exact)) === []
                        && (string) ($exact['id']??'') !== ''
                        && ($exact['quota_total']??null) === 1
                        && in_array($exact['quota_used']??null, [0,1], true)
                        && ($exact['quota_remaining']??null) === 1 - ($exact['quota_used']??0)
                        && ($exact['quota_available']??null) === (($exact['quota_remaining']??0) === 1)
                        && preg_match('/^\d{6}$/D', (string) ($exact['period_key']??'')) === 1,
                    'quota_available'=>$exact['quota_available']??null,
                ];
            }

            $status = 'READ_ONLY_PASS_HTTP_UAT_PENDING';
            if (in_array(false, $report['checks'], true)) $status = 'SAFE_STOP_ROUTE_OR_SCHEMA_OR_CATALOG';
            elseif (isset($report['cashier_probe']) && (($report['cashier_probe']['status']??'') !== 'ALLOWED'
                || !($report['cashier_probe']['parity']??false))) $status = 'READ_ONLY_MATRIX_REVIEW';
            elseif (($report['diagnostics']['eligible_unique']??0) === 0
                || (isset($report['lookup_probe']) && !$report['lookup_probe']['exact_payload_valid'])) {
                $status = 'READ_ONLY_MASTER_OR_LOOKUP_REVIEW';
            }
            $report['stage'] = 'complete';
            $report['status'] = $status;
            $report['note'] = 'Direct service probe, not authenticated HTTP or APK UAT; no permissions or data changed.';
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            return str_starts_with($status,'SAFE_STOP') ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $e) {
            $report['status'] = 'SAFE_STOP_AUDIT_ERROR';
            $report['error'] = Contract::failureMeta($e);
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return self::FAILURE;
        }
    }
}
