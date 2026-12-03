<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\UserManagementService;
use App\Support\BackofficeOutletScope;
use App\Support\Finance\FinanceScopeResolver;
use App\Support\FinanceOutletFilter;
use App\Support\TransactionDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** I18: request + Finance review ONLY; no fund disbursement or journal posting. */
final class FinancePettyCashBalanceRequestI18Controller extends Controller
{
    private const TABLE = 'finance_petty_cash_balance_requests_i18';

    public function __construct(
        private readonly UserManagementService $userManagement,
        private readonly FinanceScopeResolver $financeScope,
    ) {}

    public function mine(Request $request): JsonResponse
    {
        $this->authorizeAny($request, ['report.expense_request.view' => ['can_view', '/report/expense-request']]);
        $data = $request->validate([
            'outlet_id' => ['required', 'string', 'max:40'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $outletId = $this->assertOutlet($request, (string) $data['outlet_id']);
        $query = DB::table(self::TABLE)
            ->where('outlet_id', $outletId)
            ->where('requested_by', (string) $request->user()->getAuthIdentifier());
        if (!empty($data['date'])) $query->where('business_date', $data['date']);
        $items = $query->orderByDesc('created_at')->limit(40)->get();
        return response()->json(['data' => ['items' => $items]]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAny($request, [
            'report.expense_request.create' => ['can_create', '/report/expense-request'],
            'report.expense_request.update' => ['can_edit', '/report/expense-request'],
        ]);
        $data = $request->validate([
            'outlet_id' => ['required', 'string', 'max:40'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:1000000000'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'request_key' => ['required', 'uuid'],
        ]);
        $outletId = $this->assertOutlet($request, (string) $data['outlet_id']);
        $outlet = DB::table('outlets')->where('id', $outletId)->first(['id', 'timezone']);
        abort_unless($outlet, 422, 'Outlet tidak ditemukan.');
        $today = TransactionDate::businessTodayDateString(
            TransactionDate::normalizeTimezone((string) ($outlet->timezone ?? ''), TransactionDate::appTimezone())
        );
        $userId = (string) $request->user()->getAuthIdentifier();
        $key = (string) $data['request_key'];
        $result = DB::transaction(function () use ($outletId, $today, $userId, $key, $data) {
            // Lock one real outlet row as a serialization lock to prevent two
            // simultaneous requests creating duplicate pending balances.
            DB::table('outlets')->where('id', $outletId)->lockForUpdate()->first(['id']);
            $replay = DB::table(self::TABLE)->where('request_key', $key)->first();
            if ($replay) {
                abort_unless($replay->requested_by === $userId && $replay->outlet_id === $outletId, 409, 'Kunci permintaan sudah dipakai.');
                return $replay;
            }
            $pending = DB::table(self::TABLE)->where('outlet_id', $outletId)
                ->where('requested_by', $userId)->whereIn('status', ['PENDING', 'APPROVED'])->lockForUpdate()->first();
            if ($pending) throw ValidationException::withMessages(['amount' => 'Masih ada Request Saldo menunggu review atau pencairan Finance pada outlet ini.']);
            $id = (string) Str::ulid();
            DB::table(self::TABLE)->insert([
                'id' => $id,
                'outlet_id' => $outletId,
                'company_code' => $this->financeScope->companyForOutlet($outletId),
                'business_date' => $today,
                'amount' => round((float) $data['amount'], 2),
                'reason' => trim((string) $data['reason']),
                'status' => 'PENDING',
                'requested_by' => $userId,
                'request_key' => $key,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            return DB::table(self::TABLE)->where('id', $id)->first();
        }, 3);
        return response()->json(['data' => $result, 'message' => 'Request Saldo dikirim ke Finance; saldo belum berubah.'], 201);
    }

    public function financeIndex(Request $request): JsonResponse
    {
        $this->authorizeAny($request, ['finance.expense_report.view' => ['can_view', '/finance/expense-report']]);
        $data = $request->validate([
            'status' => ['nullable', 'in:ALL,PENDING,APPROVED,REJECTED,FULFILLED'],
            'outlet_id' => ['nullable', 'string', 'max:40'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $allowed = $this->allowedOutlets($request);
        $query = DB::table(self::TABLE.' as r')
            ->leftJoin('outlets as o', 'o.id', '=', 'r.outlet_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.requested_by')
            ->whereIn('r.outlet_id', $allowed)
            ->select('r.*', 'o.name as outlet_name', 'o.code as outlet_code', 'u.username as requester_name');
        if (!empty($data['outlet_id'])) {
            abort_unless(in_array((string) $data['outlet_id'], $allowed, true), 403, 'Outlet di luar hak akses Finance.');
            $query->where('r.outlet_id', $data['outlet_id']);
        }
        if (!empty($data['status']) && $data['status'] !== 'ALL') $query->where('r.status', $data['status']);
        if (!empty($data['date_from'])) $query->where('r.business_date', '>=', $data['date_from']);
        if (!empty($data['date_to'])) $query->where('r.business_date', '<=', $data['date_to']);
        $page = $query->orderByDesc('r.created_at')->paginate(20);
        return response()->json(['data' => [
            'items' => $page->items(),
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'can_review' => $this->has($request, 'finance.expense_report.post', 'can_edit', '/finance/expense-report'),
        ]]);
    }

    public function decide(Request $request, string $requestId): JsonResponse
    {
        $this->authorizeAny($request, ['finance.expense_report.post' => ['can_edit', '/finance/expense-report']]);
        $data = $request->validate([
            'decision' => ['required', 'in:APPROVED,REJECTED'],
            'note' => ['required', 'string', 'min:5', 'max:1000'],
        ]);
        $allowed = $this->allowedOutlets($request);
        $actor = (string) $request->user()->getAuthIdentifier();
        $result = DB::transaction(function () use ($requestId, $allowed, $actor, $data) {
            $row = DB::table(self::TABLE)->where('id', $requestId)->lockForUpdate()->first();
            abort_unless($row && in_array((string) $row->outlet_id, $allowed, true), 404, 'Pengajuan tidak ditemukan dalam scope Finance.');
            if ($row->status !== 'PENDING') {
                throw ValidationException::withMessages(['decision' => 'Permintaan sudah diproses Finance dan tidak dapat diputuskan ulang.']);
            }
            if ((string) $row->requested_by === $actor) {
                abort(403, 'Pemohon tidak boleh menyetujui permintaannya sendiri.');
            }
            DB::table(self::TABLE)->where('id', $requestId)->update([
                'status' => $data['decision'],
                'finance_note' => trim((string) $data['note']),
                'reviewed_by' => $actor,
                'reviewed_at' => now(),
                'updated_at' => now(),
            ]);
            return DB::table(self::TABLE)->where('id', $requestId)->first();
        }, 3);
        return response()->json(['data' => $result, 'message' => 'Keputusan Finance tercatat. Saldo belum berubah; pencairan melalui proses Finance I20.']);
    }

    private function assertOutlet(Request $request, string $outletId): string
    {
        $allowed = $this->allowedOutlets($request);
        abort_unless(in_array($outletId, $allowed, true), 403, 'Outlet bukan scope terotorisasi.');
        abort_unless(DB::table('outlets')->where('id', $outletId)->exists(), 422, 'Outlet tidak ditemukan.');
        return $outletId;
    }

    private function allowedOutlets(Request $request): array
    {
        $scope = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, true);
        return array_values(array_unique(array_filter(array_map('strval', $scope['outlet_ids'] ?? []))));
    }

    private function authorizeAny(Request $request, array $permissions): void
    {
        foreach ($permissions as $permission => [$matrixKey, $path]) {
            if ($this->has($request, $permission, $matrixKey, $path)) return;
        }
        abort(403, 'Akses permintaan saldo Petty Cash tidak diizinkan.');
    }

    private function has(Request $request, string $permission, string $matrixKey, string $path): bool
    {
        $user = $request->user();
        if (!$user) return false;
        if ($user->can($permission)) return true;
        $snapshot = $this->userManagement->currentSessionSnapshot($user);
        if (collect($snapshot['permissions'] ?? [])->contains($permission)) return true;
        foreach (data_get($snapshot, 'access.menus', []) as $menu) {
            if (!is_array($menu)) continue;
            $actual = '/'.ltrim(trim((string) ($menu['path'] ?? '')), '/');
            if (rtrim(strtolower($actual), '/') === $path && ($menu[$matrixKey] ?? false) === true) return true;
        }
        return false;
    }
}
