<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use App\Services\Finance\FinanceOutletCashI20Service;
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

/** Finance-only operational cash entries. Does NOT produce General Posting journals. */
final class FinanceOutletCashI20Controller extends Controller
{
    public function __construct(
        private readonly FinanceOutletCashI20Service $cash,
        private readonly UserManagementService $users,
        private readonly FinanceScopeResolver $scope,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeFinance($request, false);
        $data = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'outlet_id' => ['nullable', 'string', 'max:40'],
        ]);
        $allowed = $this->allowed($request);
        if (!empty($data['outlet_id'])) {
            abort_unless(in_array((string) $data['outlet_id'], $allowed, true), 403, 'Outlet di luar hak akses Finance.');
            $allowed = [(string) $data['outlet_id']];
        }
        $rows = $this->cash->summaries($allowed, $data['date'] ?? null);
        $requestsByOutlet = collect();
        if ($allowed && Schema::hasTable(FinanceOutletCashI20Service::REQUESTS)) {
            $requestsByOutlet = DB::table(FinanceOutletCashI20Service::REQUESTS)
                ->whereIn('outlet_id', $allowed)
                ->whereIn('status', ['PENDING', 'APPROVED', 'FULFILLED'])
                ->orderByRaw("CASE status WHEN 'APPROVED' THEN 0 WHEN 'PENDING' THEN 1 ELSE 2 END")
                ->orderByDesc('created_at')->orderByDesc('id')->get()
                ->groupBy('outlet_id')->map(fn ($items) => $items->first());
        }
        foreach ($rows as &$row) {
            $req = $requestsByOutlet->get($row['outlet_id']);
            $row['request'] = $req ? [
                'id' => (string) $req->id,
                'amount' => (float) $req->amount,
                'business_date' => (string) $req->business_date,
                'status' => (string) $req->status,
                'requested_at' => (string) $req->created_at,
                'reason' => (string) $req->reason,
                'requested_by' => (string) $req->requested_by,
                'reviewed_at' => $req->reviewed_at ? (string) $req->reviewed_at : null,
            ] : null;
        }
        unset($row);
        return response()->json(['data' => [
            'items' => $rows,
            'can_input' => $this->hasFinance($request, 'finance.expense_report.post', 'can_edit'),
            'journal_note' => 'I20 mencatat posisi kas operasional; jurnal General Posting tidak otomatis dibuat.',
        ]]);
    }

    /** Completes an I18 approved request exactly once; no user-supplied amount. */
    public function fulfill(Request $request, string $requestId): JsonResponse
    {
        $this->authorizeFinance($request, true);
        $data = $request->validate([
            'entry_key' => ['required', 'uuid'],
            'note' => ['required', 'string', 'min:5', 'max:1000'],
        ]);
        $actor = (string) $request->user()->getAuthIdentifier();
        $allowed = $this->allowed($request);
        $result = DB::transaction(function () use ($requestId, $actor, $allowed, $data) {
            $req = DB::table(FinanceOutletCashI20Service::REQUESTS)->where('id', $requestId)
                ->lockForUpdate()->first();
            abort_unless($req && in_array((string) $req->outlet_id, $allowed, true), 404, 'Request tidak ditemukan dalam scope Finance.');
            abort_if((string) $req->requested_by === $actor, 403, 'Pemohon tidak dapat mencairkan request miliknya sendiri.');
            $entry = DB::table(FinanceOutletCashI20Service::ENTRIES)->where('request_id', $requestId)->first();
            if ($entry) {
                abort_unless($req->status === 'FULFILLED', 409, 'Data request dan catatan kas tidak konsisten; butuh investigasi Finance.');
                // A retried HTTP request is safe; never record the same request twice.
                return $entry;
            }
            if ($req->status !== 'APPROVED') {
                throw ValidationException::withMessages(['request' => 'Request wajib berstatus APPROVED sebelum dicairkan.']);
            }
            $keyUsed = DB::table(FinanceOutletCashI20Service::ENTRIES)->where('entry_key', $data['entry_key'])->exists();
            abort_if($keyUsed, 409, 'Kunci transaksi sudah digunakan untuk transaksi lain.');
            $outlet = DB::table('outlets')->where('id', $req->outlet_id)->first(['timezone']);
            abort_unless($outlet, 422, 'Outlet tidak ditemukan.');
            $currentCompany = $this->scope->companyForOutlet((string) $req->outlet_id);
            abort_unless((string) ($req->company_code ?? '') === (string) ($currentCompany ?? ''), 409,
                'Mapping PT outlet telah berubah sejak request disetujui. Perlu review Finance sebelum pencairan.');
            $businessDate = $this->todayFor($outlet);
            $timeLocal = CarbonImmutable::now($this->timezoneFor($outlet))->format('H:i:s');
            $id = (string) Str::ulid();
            DB::table(FinanceOutletCashI20Service::ENTRIES)->insert([
                'id' => $id, 'outlet_id' => $req->outlet_id,
                'company_code' => $currentCompany,
                'business_date' => $businessDate, 'entry_time_local' => $timeLocal, 'entry_type' => 'PETTY_CASH_TOPUP',
                'amount' => $req->amount, 'request_id' => $req->id,
                'note' => trim((string) $data['note']),
                'entry_key' => $data['entry_key'], 'journal_status' => 'NOT_POSTED',
                'created_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table(FinanceOutletCashI20Service::REQUESTS)->where('id', $requestId)
                ->where('status', 'APPROVED')->update([
                    'status' => 'FULFILLED', 'fulfilled_by' => $actor,
                    'fulfilled_at' => now(), 'updated_at' => now(),
                ]);
            return DB::table(FinanceOutletCashI20Service::ENTRIES)->where('id', $id)->first();
        }, 3);
        return response()->json(['data' => $result,
            'message' => 'Pencairan dicatat satu kali pada posisi kas operasional; jurnal General Posting belum dibuat.']);
    }

    /** Finance sets a new current Modal / Magic balance. Every change is audit-append-only. */
    public function recordPosition(Request $request): JsonResponse
    {
        $this->authorizeFinance($request, true);
        $data = $request->validate([
            'outlet_id' => ['required', 'string', 'max:40'],
            'entry_type' => ['required', 'in:MODAL_SET,MAGIC_SET'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'min:0', 'max:1000000000', 'decimal:0,2'],
            'note' => ['required', 'string', 'min:5', 'max:1000'],
            'entry_key' => ['required', 'uuid'],
        ]);
        $outletId = (string) $data['outlet_id'];
        abort_unless(in_array($outletId, $this->allowed($request), true), 403, 'Outlet tidak terotorisasi.');
        $outlet = DB::table('outlets')->where('id', $outletId)->first(['id', 'timezone']);
        abort_unless($outlet, 422, 'Outlet tidak ditemukan.');
        $today = $this->todayFor($outlet);
        $date = $data['date'] ?? $today;
        if ($date > $today) throw ValidationException::withMessages(['date' => 'Tidak bisa mencatat posisi kas pada business date mendatang.']);
        $actor = (string) $request->user()->getAuthIdentifier();
        $timeLocal = CarbonImmutable::now($this->timezoneFor($outlet))->format('H:i:s');
        $entry = DB::transaction(function () use ($data, $date, $actor, $outletId, $timeLocal) {
            DB::table('outlets')->where('id', $outletId)->lockForUpdate()->first(['id']);
            $existing = DB::table(FinanceOutletCashI20Service::ENTRIES)->where('entry_key', $data['entry_key'])->first();
            if ($existing) {
                abort_unless((string) $existing->created_by === $actor &&
                    (string) $existing->outlet_id === $outletId &&
                    (string) $existing->entry_type === $data['entry_type'] &&
                    (string) $existing->business_date === $date &&
                    abs((float) $existing->amount - (float) $data['amount']) < 0.005 &&
                    trim((string) $existing->note) === trim((string) $data['note']),
                    409, 'Kunci transaksi telah digunakan dengan isi berbeda.');
                return $existing;
            }
            $id = (string) Str::ulid();
            DB::table(FinanceOutletCashI20Service::ENTRIES)->insert([
                'id' => $id, 'outlet_id' => $outletId,
                'company_code' => $this->scope->companyForOutlet($outletId),
                'business_date' => $date, 'entry_time_local' => $timeLocal,
                'entry_type' => $data['entry_type'],
                'amount' => round((float) $data['amount'], 2),
                'note' => trim((string) $data['note']),
                'request_id' => null, 'entry_key' => $data['entry_key'],
                'journal_status' => 'NOT_POSTED', 'created_by' => $actor,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return DB::table(FinanceOutletCashI20Service::ENTRIES)->where('id', $id)->first();
        }, 3);
        return response()->json(['data' => $entry, 'message' => 'Posisi terbaru tersimpan dengan riwayat audit. Belum membuat jurnal.']);
    }

    private function timezoneFor(object $outlet): string
    {
        return TransactionDate::normalizeTimezone((string) ($outlet->timezone ?? ''), TransactionDate::appTimezone());
    }

    private function todayFor(object $outlet): string
    {
        return TransactionDate::businessTodayDateString($this->timezoneFor($outlet));
    }

    private function allowed(Request $request): array
    {
        $s = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, true);
        return array_values(array_unique(array_filter(array_map('strval', $s['outlet_ids'] ?? []))));
    }

    private function authorizeFinance(Request $request, bool $write): void
    {
        $permission = $write ? 'finance.expense_report.post' : 'finance.expense_report.view';
        $key = $write ? 'can_edit' : 'can_view';
        abort_unless($this->hasFinance($request, $permission, $key), 403, 'Tidak memiliki hak Finance Expense Report.');
    }

    private function hasFinance(Request $request, string $permission, string $key): bool
    {
        $user = $request->user();
        if (!$user) return false;
        if ($user->can($permission)) return true;
        $snapshot = $this->users->currentSessionSnapshot($user);
        if (collect($snapshot['permissions'] ?? [])->contains($permission)) return true;
        foreach (data_get($snapshot, 'access.menus', []) as $menu) {
            if (!is_array($menu)) continue;
            $path = '/'.ltrim(trim((string) ($menu['path'] ?? '')), '/');
            if (rtrim(strtolower($path), '/') === '/finance/expense-report' && ($menu[$key] ?? false) === true) return true;
        }
        return false;
    }
}
