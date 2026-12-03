<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\Backoffice\V17NavigationContextResolver;
use App\Services\UserManagementService;
use App\Support\OutletScope;
use App\Support\Finance\OverhandleReviewStatusI17;
use App\Support\TransactionDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * I17 read-only daily completeness matrix. This endpoint NEVER calls cashier,
 * snapshot materialization, reconciliation or payment-detail services.
 * Access Matrix is enforced on its route, outlet authorization is enforced here.
 */
final class FinanceOverhandleReviewI17Controller extends Controller
{
    public function __construct(
        private readonly V17NavigationContextResolver $navigation,
        private readonly UserManagementService $users,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $user = $request->user();
        if (!$user || strtoupper((string) ($user->currentAccessToken()?->name ?? '')) === 'POS') {
            throw new AccessDeniedHttpException('Akses Backoffice diperlukan.');
        }

        // These outlets are resolved from authoritative HR/PT mapping, not from
        // client-controlled outlet_filter or a header containing an arbitrary ID.
        $scope = $this->authorizedOutlets($request);
        $outlets = $scope['outlets'];
        $date = $validated['date'] ?? TransactionDate::businessTodayDateString(
            TransactionDate::normalizeTimezone((string) ($outlets->first()->timezone ?? ''), TransactionDate::appTimezone())
        );
        $ids = $outlets->pluck('id')->map(fn ($id) => (string) $id)->all();

        // One indexed read for ONE business date; no N+1, no POS recalculation.
        $reports = DB::table('finance_overhandle_reports')
            ->where('business_date', $date)
            ->whereIn('outlet_id', $ids)
            ->whereIn('shift_type', ['opening', 'over', 'closing', 'report_1', 'report_2', 'report_3', 'report_4'])
            ->get(['outlet_id', 'shift_type', 'report_name', 'snapshot_time', 'updated_at']);

        $grouped = OverhandleReviewStatusI17::consolidate($reports);

        $rows = [];
        $complete = 0;
        $filled = 0;
        foreach ($outlets as $outlet) {
            $id = (string) $outlet->id;
            $slots = [];
            $count = 0;
            for ($i = 1; $i <= 4; ++$i) {
                $key = 'report_'.$i;
                $slots[$key] = $grouped[$id][$key] ?? ['filled' => false, 'name' => '', 'snapshot_time' => '', 'updated_at' => '', 'legacy' => false];
                if ($slots[$key]['filled']) ++$count;
            }
            $filled += $count;
            if ($count === 4) ++$complete;
            $rows[] = [
                'outlet_id' => $id,
                'outlet_name' => (string) $outlet->name,
                'outlet_code' => (string) ($outlet->code ?? ''),
                'timezone' => TransactionDate::normalizeTimezone((string) ($outlet->timezone ?? ''), TransactionDate::appTimezone()),
                'reports' => $slots,
                'filled_count' => $count,
                'complete' => $count === 4,
            ];
        }

        return response()->json(['data' => [
            'date' => $date,
            'scope_locked' => $scope['locked'],
            'rows' => $rows,
            'summary' => [
                'outlets' => count($rows),
                'complete' => $complete,
                'incomplete' => count($rows) - $complete,
                'reports_filled' => $filled,
                'reports_expected' => count($rows) * 4,
            ],
            'meta' => [
                'source' => 'finance_overhandle_reports',
                'snapshot_recalculated' => false,
                'read_only' => true,
                'historical_aliases' => OverhandleReviewStatusI17::HISTORICAL,
            ],
        ]]);
    }

    private function authorizedOutlets(Request $request): array
    {
        $user = $request->user();
        $snapshot = $this->users->currentSessionSnapshot($user);
        $role = strtoupper((string) data_get($snapshot, 'access.role.code', ''));
        $privileged = $user->hasAnyRole(['admin', 'administrator', 'superadmin', 'super-admin', 'executive'])
            || in_array($role, ['ADMIN', 'ADMINISTRATOR', 'EXECUTIVE'], true);

        if ($privileged) {
            // Admin/Executive with explicit Overhandle View permission see all
            // physical outlets, consistent with existing Overhandle admin scope.
            $outlets = DB::table('outlets')->where('type', 'outlet')
                ->orderBy('name')->get(['id', 'code', 'name', 'timezone']);
        } else {
            $companies = $this->navigation->resolveCompanyScope($user);
            $allowed = collect($companies['outlet_ids_by_company'] ?? [])
                ->only(['BKJB', 'MDMF'])
                ->flatMap(fn ($ids) => (array) $ids)
                ->map(fn ($id) => (string) $id)->filter()->unique()->values()->all();
            $bound = trim((string) (OutletScope::id($request) ?: ($user->outlet_id ?? '')));
            // A user without admin/executive privileges cannot enlarge the
            // currently authorized physical outlet context through query input.
            if ($bound === '' && count($allowed) === 1) $bound = $allowed[0];
            $allowed = $bound !== '' && in_array($bound, $allowed, true) ? [$bound] : [];
            if ($allowed === []) {
                throw new AccessDeniedHttpException('Tidak ada outlet Overhandle yang terotorisasi.');
            }
            $outlets = DB::table('outlets')->where('type', 'outlet')->whereIn('id', $allowed)
                ->orderBy('name')->get(['id', 'code', 'name', 'timezone']);
        }
        if ($outlets->isEmpty()) {
            throw new AccessDeniedHttpException('Tidak ada outlet dalam scope Overhandle.');
        }
        return ['outlets' => $outlets, 'locked' => !$privileged];
    }
}
