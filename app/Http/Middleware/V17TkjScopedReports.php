<?php

namespace App\Http\Middleware;

use App\Services\Backoffice\V17TkjDataScopeService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Additive scoped guard on confirmed FinanceOutletFilter-backed report paths.
 * All other routes (notably Android sync/checkout, HR, GA, stock and purchasing)
 * remain on their existing authorization path pending controller-level audit.
 * This class intentionally does not claim universal ERP isolation.
 */
final class V17TkjScopedReports
{
    public function __construct(private readonly V17TkjDataScopeService $service) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->isCoveredRead($request)) return $next($request);
        $user = $request->user('sanctum');
        if (!$user || !$this->service->hasTkjMembership($user)) return $next($request);
        $user->loadMissing(['roles', 'accessAssignment.role']);
        $legacy = strtoupper((string) ($user->accessAssignment?->role?->code ?? ''));
        $roles = $user->roles->pluck('name')->map(fn ($n) => strtoupper((string) $n))->all();
        if (count(array_intersect([$legacy, ...$roles], ['STAKEHOLDER', 'OBSERVER', 'CASHIER', 'SQUAD_DEFAULT'])) > 0) {
            return $next($request);
        }
        $tokenName = strtolower((string) ($user->currentAccessToken()?->name ?? ''));
        if ($tokenName === 'pos' || str_starts_with($tokenName, 'pos:')) return $next($request);

        $company = strtoupper(trim((string) $request->header('X-V17-Company-Code', '')));
        $chamber = strtoupper(trim((string) $request->header('X-V17-Chamber-Code', '')));
        if ($company === '' || $chamber === '') {
            throw ValidationException::withMessages(['company_code' => ['Pilih PT dan Chamber V17 sebelum mengakses laporan.']]);
        }
        $scope = $this->service->resolve($user, $company, $chamber);
        $requestedOutlet = $request->header('X-V17-Outlet-Id');
        $this->service->assertMatchingRequestedFilters(
            $scope, $request->input('outlet_filter'),
            $request->input('outlet_id') ?? $request->header('X-Outlet-Id'),
            $request->input('outlet_ids')
        );
        if ($requestedOutlet !== null && $requestedOutlet !== '' && strtoupper($requestedOutlet) !== 'ALL') {
            $this->service->assertOutletInScope($scope, (string) $requestedOutlet);
            // If a report currently says ALL, use the explicitly chosen outlet.
            // Only modifies filter input; no amounts, business date or aggregation formulas.
            // Precise outlet requests handled below with distinct cache key.
        }
        $filter = strtoupper(trim((string) $request->query('outlet_filter', '')));
        if ($requestedOutlet && strtoupper($requestedOutlet) !== 'ALL'
            && preg_match('#^api/v1/report-portals/[^/]+/#', $request->path())
            && in_array(strtoupper(trim((string) $request->query('outlet_id', 'ALL'))), ['', 'ALL'], true)) {
            $request->query->set('outlet_id', $requestedOutlet);
        }
        if (in_array($filter, ['', 'ALL', 'GROUP:PT_'.$company], true)) {
            $request->query->set('outlet_filter',
                $requestedOutlet && strtoupper($requestedOutlet) !== 'ALL' ? $requestedOutlet : 'PT:'.$company);
        }
        if ($scope['outlet_ids'] === []) {
            throw new AuthorizationException('PT ini belum memiliki outlet aktif dalam scope Anda.');
        }
        // A selected PT limits all FinanceOutletFilter/BackofficeOutletScope consumers,
        // including cached owner overview and the sales/finance summary query paths.
        $request->attributes->set('v17_tkj_company_code', $company);
        $request->attributes->set('v17_tkj_allowed_outlet_ids', $scope['outlet_ids']);

        // Exact-sale report/detail endpoints: enforce sale ownership BEFORE the controller.
        $path = $request->path();
        if ($path !== 'api/v1/finance/sales-collected/items'
            && preg_match('#^api/v1/(?:sales|owner-overview/sales|finance/sales-collected|report-portals/[^/]+/sales)/(?:([A-Za-z0-9_-]{1,64}))$#', $path, $m)) {
            $sale = DB::table('sales')->where('id', $m[1])->value('outlet_id');
            if (!$sale || !in_array((string) $sale, $scope['outlet_ids'], true)) {
                throw new AuthorizationException('Transaksi di luar scope PT atau tidak ditemukan.');
            }
        }
        $response = $next($request);
        if ($path === 'api/v1/outlets' && $response instanceof \Illuminate\Http\JsonResponse && $response->isSuccessful()) {
            $body = $response->getData(true);
            if (isset($body['data']['items']) && is_array($body['data']['items'])) {
                $allowed = array_fill_keys($scope['outlet_ids'], true);
                $body['data']['items'] = array_values(array_filter($body['data']['items'],
                    fn ($item) => isset($allowed[(string) ($item['id'] ?? '')])));
                $response->setData($body);
                $response->headers->set('Cache-Control', 'no-store, private');
            }
        }
        return $response;
    }

    private function isCoveredRead(Request $request): bool
    {
        if (!$request->isMethod('GET')) return false;
        $path = $request->path();
        if (!str_starts_with($path, 'api/v1/')) return false;
        $suffix = substr($path, strlen('api/v1/'));
        if (str_starts_with($suffix, 'reports/cashier-report')) return false; // Old APK contract.
        if ($suffix === 'outlets') return true;
        if (str_starts_with($suffix, 'owner-overview')) return true;
        if ($suffix === 'sales' || preg_match('#^sales/[A-Za-z0-9_-]+$#', $suffix)) return true;
        if (preg_match('#^finance/(sales-collected(?:/.*)?|overview|item-summary|category-summary|sales-summary)$#', $suffix)) return true;
        if (preg_match('#^reports/(ledger|recent-sales|item-sold|item-by-product|item-by-variant|rounding|tax|discount)$#', $suffix)) return true;
        if (preg_match('#^report-portals/[^/]+/(dashboard(?:/summary-download)?|ledger|recent-sales|item-sold|item-by-product|item-by-variant|tax|sales/[^/]+)$#', $suffix)) return true;
        return false;
    }
}
