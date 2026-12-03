<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpV11\I11SalesReconciliationService;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class I11SalesReconciliationController extends Controller
{
    public function __construct(private readonly I11SalesReconciliationService $sales) {}

    public function state(Request $request, string $id)
    {
        return $this->safe(function () use ($id) {
            return ApiResponse::ok($this->sales->state($id));
        });
    }

    public function preview(Request $request, string $id)
    {
        return $this->safe(function () use ($id) {
            return ApiResponse::ok($this->sales->preview($id));
        });
    }

    public function stage(Request $request, string $id)
    {
        $data = $request->validate([
            'journal_date' => ['required', 'date_format:Y-m-d'],
            'expected_updated_at' => ['required', 'string', 'max:40'],
        ]);
        return $this->safe(function () use ($request, $id, $data) {
            $this->assertOutletAccess($request, $id);
            return ApiResponse::ok($this->sales->stage($id, $data['journal_date'],
                $data['expected_updated_at'], $request->user()?->id),
                'Reconciliation disimpan sebagai DRAFT di General Posting.');
        });
    }

    /** Report 1–4 with each SPV shift's payment methods: popup only, no live POS recomputation. */
    public function overhandleTimeline(Request $request, string $id)
    {
        return $this->safe(function () use ($id) {
            $reconciliation = DB::table('finance_reconciliations')->where('id', $id)
                ->first(['outlet_id', 'business_date']);
            if (! $reconciliation) throw new InvalidArgumentException('Reconciliation tidak ditemukan.');
            $outletId = (string) $reconciliation->outlet_id;
            $date = (string) $reconciliation->business_date;
            $rows = DB::table('finance_overhandle_reports')->where('outlet_id', $outletId)
                ->where('business_date', $date)->orderBy('snapshot_time')->orderBy('created_at')
                ->get(['id', 'shift_type', 'report_name', 'snapshot_time', 'tkj_pos_total',
                    'actual_total', 'difference_total', 'note', 'created_at']);
            $reportIds = $rows->pluck('id')->all();
            $payments = $reportIds ? DB::table('finance_overhandle_report_payments')->whereIn('report_id', $reportIds)
                ->orderBy('sort_order')->get(['report_id', 'payment_method_name',
                    'tkj_pos_amount', 'actual_amount', 'difference_amount', 'note']) : collect();
            $byReport = $payments->groupBy('report_id');
            return ApiResponse::ok(['business_date' => $date, 'items' => $rows->map(fn ($r) => [
                'id' => (string) $r->id, 'shift_type' => (string) $r->shift_type,
                'report_name' => (string) ($r->report_name ?: $r->shift_type),
                'snapshot_time' => substr((string) $r->snapshot_time, 0, 5),
                'pos_total' => (string) $r->tkj_pos_total,
                'actual_total' => (string) $r->actual_total,
                'difference_total' => (string) $r->difference_total,
                'note' => (string) ($r->note ?? ''),
                'payments' => $byReport->get($r->id, collect())->map(fn ($p) => [
                    'name' => (string) $p->payment_method_name,
                    'pos' => (string) $p->tkj_pos_amount,
                    'actual' => (string) $p->actual_amount,
                    'difference' => (string) $p->difference_amount,
                    'note' => (string) ($p->note ?? ''),
                ])->values()->all(),
            ])->values()->all()]);
        });
    }

    private function assertOutletAccess(Request $request, string $id): string
    {
        $outlet = DB::table('finance_reconciliations')->where('id', $id)->value('outlet_id');
        if (! $outlet) throw new InvalidArgumentException('Reconciliation tidak ditemukan.');
        $scope = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        $ids = array_values(array_map('strval', $scope['outlet_ids'] ?? []));
        if (! in_array((string) $outlet, $ids, true)) {
            throw new InvalidArgumentException('Reconciliation berada di luar scope outlet pengguna.');
        }
        return (string) $outlet;
    }

    private function safe(callable $fn)
    {
        try { return $fn(); }
        catch (InvalidArgumentException $e) { return ApiResponse::error($e->getMessage(), 'ERP_V11_I11_INVALID', 422); }
    }
}
