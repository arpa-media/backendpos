<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\Backoffice\V17NavigationContextResolver;
use App\Services\UserManagementService;
use App\Support\OutletScope;
use App\Support\Finance\PettyCashReviewStatusI19;
use App\Support\TransactionDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * I19: Read-only completeness without cashier snapshots or writes to finance_expense_reports.
 * A report created by the existing GET /reports/expense endpoint alone is NOT completion.
 * Completion = >=1 expense row OR explicit, auditable zero-expense confirmation.
 */
final class FinancePettyCashReviewI19Controller extends Controller
{
    private const TABLE = 'finance_petty_cash_daily_confirmations_i19';

    public function __construct(
        private readonly V17NavigationContextResolver $navigation,
        private readonly UserManagementService $users,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $outlets = $this->outlets($request);
        $date = $validated['date'] ?? TransactionDate::businessTodayDateString(
            TransactionDate::normalizeTimezone((string) ($outlets->first()->timezone ?? ''), TransactionDate::appTimezone())
        );
        $ids = $outlets->pluck('id')->map(fn ($id) => (string) $id)->all();

        // One grouped query, indexed by report's (outlet_id, business_date) unique key.
        // No report creation, no snapshot hydration, no per-outlet query.
        $expenses = DB::table('finance_expense_reports as r')
            ->leftJoin('finance_expense_report_items as i', 'i.report_id', '=', 'r.id')
            ->where('r.business_date', $date)
            ->whereIn('r.outlet_id', $ids)
            ->groupBy('r.outlet_id', 'r.id')
            ->get([
                'r.outlet_id', 'r.id as report_id',
                DB::raw('COUNT(i.id) as item_count'),
                DB::raw('COALESCE(SUM(i.amount), 0) as total_expense'),
                DB::raw('MAX(i.updated_at) as last_expense_at'),
            ])->keyBy('outlet_id');

        abort_unless(Schema::hasTable(self::TABLE), 503, 'Jalankan migrasi I19 terlebih dahulu.');
        $confirmed = DB::table(self::TABLE)->where('business_date', $date)->whereIn('outlet_id', $ids)
            ->get(['outlet_id', 'confirmed_at', 'confirmed_by', 'revoked_at'])->keyBy('outlet_id');

        $done = 0;
        $hasInput = 0;
        $nil = 0;
        $rows = [];
        foreach ($outlets as $outlet) {
            $id = (string) $outlet->id;
            $expense = $expenses->get($id);
            $items = (int) ($expense->item_count ?? 0);
            $confirm = $confirmed->get($id);
            $isNil = $items === 0 && $confirm && $confirm->confirmed_at && !$confirm->revoked_at;
            $status = PettyCashReviewStatusI19::resolve($items, (bool) $isNil);
            if ($status !== 'BELUM_INPUT') ++$done;
            if ($status === 'INPUT') ++$hasInput;
            if ($status === 'NIHIL') ++$nil;
            $rows[] = [
                'outlet_id' => $id,
                'outlet_name' => (string) $outlet->name,
                'outlet_code' => (string) ($outlet->code ?? ''),
                'timezone' => TransactionDate::normalizeTimezone((string) ($outlet->timezone ?? ''), TransactionDate::appTimezone()),
                'status' => $status,
                'item_count' => $items,
                'total_expense' => (float) ($expense->total_expense ?? 0),
                'last_input_at' => (string) ($expense->last_expense_at ?? ''),
                'confirmed_at' => $isNil ? (string) $confirm->confirmed_at : null,
                'confirmed_by' => $isNil ? (string) $confirm->confirmed_by : null,
                'report_exists' => (bool) $expense,
            ];
        }

        return response()->json(['data' => [
            'date' => $date,
            'rows' => $rows,
            'summary' => [
                'outlets' => count($rows),
                'complete' => $done,
                'incomplete' => count($rows) - $done,
                'with_expenses' => $hasInput,
                'confirmed_nil' => $nil,
            ],
            'meta' => [
                'source' => 'finance_expense_report_items',
                'snapshot_recalculated' => false,
                'read_only' => true,
                'rule' => 'expense_item_or_explicit_nil',
            ],
        ]]);
    }

    public function confirmNil(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'outlet_id' => ['required', 'string', 'max:26'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $outletId = $this->assertOutlet($request, $validated['outlet_id']);
        if (!Schema::hasTable(self::TABLE)) {
            abort(503, 'Jalankan migrasi I19 terlebih dahulu.');
        }
        $date = $validated['date'];
        $userId = (string) ($request->user()?->getAuthIdentifier() ?? '');
        DB::transaction(function () use ($outletId, $date, $userId, $validated): void {
            $report = DB::table('finance_expense_reports')
                ->where('outlet_id', $outletId)->where('business_date', $date)
                ->lockForUpdate()->first(['id']);
            if ($report && DB::table('finance_expense_report_items')->where('report_id', $report->id)->exists()) {
                throw ValidationException::withMessages(['date' => 'Sudah ada pengeluaran. Laporan otomatis terhitung selesai; konfirmasi nihil tidak diperlukan.']);
            }
            $now = now();
            DB::table(self::TABLE)->insertOrIgnore([
                'outlet_id' => $outletId,
                'business_date' => $date,
                'note' => (string) ($validated['note'] ?? 'Tidak ada pengeluaran Petty Cash pada tanggal ini.'),
                'confirmed_at' => $now, 'confirmed_by' => $userId,
                'revoked_at' => null, 'revoked_by' => null,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table(self::TABLE)->where('outlet_id', $outletId)->where('business_date', $date)
                ->update([
                    'note' => (string) ($validated['note'] ?? 'Tidak ada pengeluaran Petty Cash pada tanggal ini.'),
                    'confirmed_at' => $now,
                    'confirmed_by' => $userId,
                    'revoked_at' => null,
                    'revoked_by' => null,
                    'updated_at' => $now,
                ]);
        }, 3);
        return response()->json(['data' => ['status' => 'NIHIL', 'date' => $date, 'outlet_id' => $outletId]]);
    }

    public function revokeNil(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'outlet_id' => ['required', 'string', 'max:26'],
        ]);
        $outletId = $this->assertOutlet($request, $validated['outlet_id']);
        abort_unless(Schema::hasTable(self::TABLE), 503, 'Jalankan migrasi I19 terlebih dahulu.');
        DB::table(self::TABLE)->where('outlet_id', $outletId)
            ->where('business_date', $validated['date'])->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'revoked_by' => (string) ($request->user()?->getAuthIdentifier() ?? ''), 'updated_at' => now()]);
        return response()->json(['data' => ['status' => 'BELUM_INPUT', 'date' => $validated['date'], 'outlet_id' => $outletId]]);
    }

    private function assertOutlet(Request $request, string $id): string
    {
        $allowed = $this->outlets($request)->pluck('id')->map(fn ($value) => (string) $value)->all();
        if (!in_array($id, $allowed, true)) {
            throw new AccessDeniedHttpException('Outlet tidak termasuk scope Petty Cash.');
        }
        return $id;
    }

    private function outlets(Request $request): \Illuminate\Support\Collection
    {
        $user = $request->user();
        if (!$user || strtoupper((string) ($user->currentAccessToken()?->name ?? '')) === 'POS') {
            throw new AccessDeniedHttpException('Akses Backoffice diperlukan.');
        }
        $snapshot = $this->users->currentSessionSnapshot($user);
        $role = strtoupper((string) data_get($snapshot, 'access.role.code', ''));
        $privileged = $user->hasAnyRole(['admin', 'administrator', 'superadmin', 'super-admin', 'executive'])
            || in_array($role, ['ADMIN', 'ADMINISTRATOR', 'EXECUTIVE'], true);
        if ($privileged) {
            $outlets = DB::table('outlets')->where('type', 'outlet')->orderBy('name')
                ->get(['id', 'code', 'name', 'timezone']);
        } else {
            $companies = $this->navigation->resolveCompanyScope($user);
            $ids = collect($companies['outlet_ids_by_company'] ?? [])
                ->only(['BKJB', 'MDMF'])->flatMap(fn ($values) => (array) $values)
                ->map(fn ($value) => (string) $value)->filter()->unique()->values()->all();
            $bound = trim((string) (OutletScope::id($request) ?: ($user->outlet_id ?? '')));
            if ($bound !== '') $ids = in_array($bound, $ids, true) ? [$bound] : [];
            if ($ids === []) throw new AccessDeniedHttpException('Tidak ada outlet Petty Cash terotorisasi.');
            $outlets = DB::table('outlets')->where('type', 'outlet')->whereIn('id', $ids)->orderBy('name')
                ->get(['id', 'code', 'name', 'timezone']);
        }
        if ($outlets->isEmpty()) throw new AccessDeniedHttpException('Tidak ada outlet Petty Cash dalam scope.');
        return $outlets;
    }
}
