<?php

namespace App\Http\Controllers\Api\V1\Spv;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceDailySalesSnapshotService;
use App\Services\Finance\FinanceOutletCashI20Service;
use App\Support\Finance\FinanceScopeResolver;
use App\Support\Finance\OverhandleReportSequenceI16;
use App\Support\TransactionDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** I09: create-only, SPV Access Matrix & assigned outlet required on ALL methods. */
final class SpvI09InputController extends Controller
{
    public function __construct(
        private readonly SpvI12Controller $reports,
        private readonly FinanceDailySalesSnapshotService $sales,
        private readonly FinanceOutletCashI20Service $cash,
        private readonly FinanceScopeResolver $finance,
    ) {}

    private function scope(Request $request, string $module): array
    {
        // Reuse existing SPV I12 portal, menu, PT and server-side outlet scope checks.
        return $this->reports->inputContext($request, $module);
    }

    private function date(Request $request, array $scope): string
    {
        $valid = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        $date = (string) $valid['date'];
        $today = TransactionDate::businessTodayDateString($scope['timezone']);
        $from = CarbonImmutable::parse($today, $scope['timezone'])->subDays(31)->toDateString();
        if ($date < $from || $date > $today) {
            throw ValidationException::withMessages(['date' => 'Tanggal input SPV hanya diizinkan pada 31 hari terakhir sampai business date hari ini.']);
        }
        return $date;
    }

    private function assertTables(array $tables): void
    {
        foreach ($tables as $table) {
            if (!Schema::hasTable($table)) abort(409, "Tabel {$table} belum tersedia. Hubungi administrator.");
        }
    }

    public function overhandleSnapshot(Request $request)
    {
        $scope = $this->scope($request, 'overhandle');
        $this->assertTables(['finance_overhandle_reports', 'finance_overhandle_report_payments']);
        $date = $this->date($request, $scope);
        $v = $request->validate([
            'shift_type' => ['required', Rule::in(OverhandleReportSequenceI16::KEYS)],
            'snapshot_time' => ['required', 'date_format:H:i'],
        ]);
        $keys = [$v['shift_type'], OverhandleReportSequenceI16::oldKey($v['shift_type'])];
        $existing = DB::table('finance_overhandle_reports')
            ->where('outlet_id', $scope['selected'])->where('business_date', $date)
            ->whereIn('shift_type', array_filter($keys))->exists();
        if ($existing) abort(409, 'Report shift sudah ada. SPV hanya dapat menambah, tidak mengedit laporan.');
        $snapshot = $this->sales->snapshot($scope['selected'], $date, $v['snapshot_time']);
        return ApiResponse::ok([
            'date' => $date, 'shift_type' => $v['shift_type'], 'snapshot_time' => $v['snapshot_time'],
            'payment_methods' => collect($snapshot['payment_methods'])->map(fn($row) => [
                'payment_method_id' => $row['payment_method_id'] ?? null,
                'payment_method' => (string) $row['payment_method'],
                'tkj_pos' => (float) ($row['tkj_pos'] ?? 0),
                'actual' => (float) ($row['tkj_pos'] ?? 0),
                'note' => '',
            ])->values()->all(),
        ]);
    }

    public function storeOverhandle(Request $request)
    {
        $scope = $this->scope($request, 'overhandle');
        $this->assertTables(['finance_overhandle_reports', 'finance_overhandle_report_payments']);
        $date = $this->date($request, $scope);
        $v = $request->validate([
            'shift_type' => ['required', Rule::in(OverhandleReportSequenceI16::KEYS)],
            'snapshot_time' => ['required', 'date_format:H:i'],
            'report_name' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:1000'],
            'payment_methods' => ['required', 'array', 'min:1'],
            'payment_methods.*.payment_method' => ['required', 'string', 'max:180'],
            'payment_methods.*.actual' => ['required', 'numeric', 'min:0'],
            'payment_methods.*.note' => ['nullable', 'string', 'max:500'],
        ]);
        $snapshot = $this->sales->snapshot($scope['selected'], $date, $v['snapshot_time']);
        $serverMethods = collect($snapshot['payment_methods'])->keyBy(
            fn($row) => OverhandleReportSequenceI16::paymentKey((string)$row['payment_method']));
        $inputMethods = collect($v['payment_methods'])->keyBy(
            fn($row) => OverhandleReportSequenceI16::paymentKey((string)$row['payment_method']));
        if ($serverMethods->isEmpty() || $inputMethods->count() !== count($v['payment_methods'])
            || $inputMethods->keys()->sort()->values()->all() !== $serverMethods->keys()->sort()->values()->all()) {
            throw ValidationException::withMessages(['payment_methods' => 'Metode pembayaran harus sama persis dengan snapshot POS server.']);
        }
        $details = []; $posTotal = 0.0; $actualTotal = 0.0; $sort = 0;
        foreach ($serverMethods as $key => $method) {
            $input = $inputMethods[$key];
            $pos = (float) ($method['tkj_pos'] ?? 0); $actual = (float) $input['actual'];
            $posTotal += $pos; $actualTotal += $actual;
            $details[] = [
                'payment_method_id' => $method['payment_method_id'] ?? null,
                'payment_method_name' => $method['payment_method'],
                'tkj_pos_amount' => $pos, 'actual_amount' => $actual,
                'difference_amount' => $actual - $pos,
                'note' => trim((string) ($input['note'] ?? '')), 'sort_order' => ++$sort,
            ];
        }
        $id = (string) Str::ulid(); $now = now();
        $userId = (string)$request->user()->getAuthIdentifier();
        $position = $this->cash->one($scope['selected'], $date);
        // Cash figures are calculated by Finance I20, never accepted from SPV payload.
        $payload = [
            'id' => $id, 'company_code' => $this->finance->companyForOutlet($scope['selected']),
            'outlet_id' => $scope['selected'], 'business_date' => $date,
            'shift_type' => $v['shift_type'],
            'report_name' => trim((string) ($v['report_name'] ?? '')) ?: OverhandleReportSequenceI16::label($v['shift_type']),
            'snapshot_time' => $v['snapshot_time'], 'snapshot_at_utc' => $snapshot['snapshot_at_utc'],
            'timezone' => $scope['timezone'],
            'modal_amount' => $position['has_modal_entry'] ? $position['modal_amount'] : 0,
            'petty_cash_amount' => $position['has_basis'] ? $position['petty_cash_balance'] : 0,
            'magic_amount' => $position['has_magic_entry'] ? $position['magic_amount'] : 0,
            'tkj_pos_total' => $posTotal, 'actual_total' => $actualTotal,
            'difference_total' => $actualTotal-$posTotal,
            'sales_total_at_snapshot' => (float)$snapshot['tkj_pos_total'],
            'transaction_count_at_snapshot' => (int)$snapshot['transaction_count'],
            'discount_total_at_snapshot' => (float)$snapshot['discount_total'],
            'tax_total_at_snapshot' => (float)$snapshot['tax_total'],
            'rounding_total_at_snapshot' => (float)$snapshot['rounding_total'],
            'note' => trim((string) ($v['note'] ?? '')),
            'created_by' => $userId, 'updated_by' => $userId, 'created_at'=>$now,'updated_at'=>$now,
        ];
        DB::transaction(function () use ($scope,$date,$v,$payload,$details,$now,$id): void {
            // Serialize per-outlet creation, preventing duplicate shifts on concurrent requests.
            DB::table('outlets')->where('id', $scope['selected'])->lockForUpdate()->first(['id']);
            $keys = array_filter([$v['shift_type'],OverhandleReportSequenceI16::oldKey($v['shift_type'])]);
            if (DB::table('finance_overhandle_reports')->where('outlet_id',$scope['selected'])
                ->where('business_date',$date)->whereIn('shift_type',$keys)->exists()) {
                abort(409,'Report shift sudah ada. Input SPV tidak boleh menimpa laporan sebelumnya.');
            }
            DB::table('finance_overhandle_reports')->insert($payload);
            foreach ($details as $row) {
                DB::table('finance_overhandle_report_payments')->insert($row + [
                    'id'=>(string)Str::ulid(),'report_id'=>$id,'created_at'=>$now,'updated_at'=>$now,
                ]);
            }
        }, 3);
        return ApiResponse::ok(['id'=>$id, 'message'=>'Input Overhandle tersimpan.']);
    }

    public function coa(Request $request)
    {
        $this->scope($request, 'petty-cash');
        $this->assertTables(['finance_chart_of_accounts']);
        $q = DB::table('finance_chart_of_accounts')->whereIn('account_type', ['EXPENSE','OTHER_EXPENSE']);
        if (Schema::hasColumn('finance_chart_of_accounts','is_active')) $q->where('is_active', true);
        if (Schema::hasColumn('finance_chart_of_accounts','is_postable')) $q->where('is_postable', true);
        return ApiResponse::ok($q->orderBy('code')->limit(200)->get(['code','name'])->map(fn($r) => [
            'code'=>(string)$r->code, 'name'=>(string)$r->name,
        ])->values()->all());
    }

    public function storePettyCash(Request $request)
    {
        $scope = $this->scope($request, 'petty-cash');
        $this->assertTables(['finance_expense_reports','finance_expense_report_items','finance_chart_of_accounts']);
        $date = $this->date($request, $scope);
        $v = $request->validate([
            'entry_time'=>['required','date_format:H:i'], 'description'=>['required','string','max:500'],
            'coa_code'=>['required','string','max:40'], 'amount'=>['required','numeric','gt:0'],
            'note'=>['nullable','string','max:1000'],
        ]);
        $coa = DB::table('finance_chart_of_accounts')->where('code',trim($v['coa_code']))->first();
        if (!$coa || !in_array($coa->account_type,['EXPENSE','OTHER_EXPENSE'],true)
            || (property_exists($coa,'is_active') && !$coa->is_active)
            || (property_exists($coa,'is_postable') && !$coa->is_postable)) {
            throw ValidationException::withMessages(['coa_code'=>'COA Expense tidak valid atau nonaktif.']);
        }
        $outletId = $scope['selected']; $userId=(string)$request->user()->getAuthIdentifier();
        $now=now(); $id=(string)Str::ulid();
        DB::transaction(function () use ($scope,$date,$v,$coa,$outletId,$userId,$now,$id): void {
            DB::table('outlets')->where('id',$outletId)->lockForUpdate()->first(['id']);
            $report = DB::table('finance_expense_reports')->where('outlet_id',$outletId)->where('business_date',$date)->first();
            if (!$report) {
                $previous = CarbonImmutable::parse($date)->subDay()->toDateString();
                $previousCash = $this->cash->one($outletId, $previous);
                $opening = $previousCash['has_basis'] ? (float)$previousCash['petty_cash_balance'] : 0.0;
                if (!$previousCash['has_basis'] && !$this->cash->topupsForDate($outletId,$date)
                    && Schema::hasTable('finance_overhandle_reports')) {
                    $opening=(float)(DB::table('finance_overhandle_reports')->where('outlet_id',$outletId)
                        ->where('business_date',$date)->whereIn('shift_type',['report_1','opening'])
                        ->orderByRaw("CASE WHEN shift_type = 'report_1' THEN 0 ELSE 1 END")
                        ->value('petty_cash_amount') ?: 0);
                }
                $reportId=(string)Str::ulid();
                DB::table('finance_expense_reports')->insert([
                    'id'=>$reportId,'company_code'=>$this->finance->companyForOutlet($outletId),
                    'outlet_id'=>$outletId,'business_date'=>$date,'timezone'=>$scope['timezone'],
                    'opening_balance'=>$opening,'opening_source'=>$opening>0 ? 'overhandle' : 'manual',
                    'note'=>'','created_by'=>$userId,'updated_by'=>$userId,'created_at'=>$now,'updated_at'=>$now,
                ]);
            } else $reportId=(string)$report->id;
            DB::table('finance_expense_report_items')->insert([
                'id'=>$id,'report_id'=>$reportId,'entry_time'=>$v['entry_time'],
                'entry_at_utc'=>CarbonImmutable::parse($date.' '.$v['entry_time'].':00',$scope['timezone'])->setTimezone('UTC')->toDateTimeString(),
                'description'=>trim($v['description']), 'account_id'=>(string)$coa->id,
                'coa_code'=>(string)$coa->code,'coa_name'=>(string)$coa->name,
                'amount'=>(float)$v['amount'],'marking'=>'MARKING','note'=>trim((string)($v['note']??'')),
                'created_by'=>$userId,'updated_by'=>$userId,'created_at'=>$now,'updated_at'=>$now,
            ]);
            // Existing Finance I19 rule: new expense revokes a previous "nihil" confirmation.
            if (Schema::hasTable('finance_petty_cash_daily_confirmations_i19')) {
                DB::table('finance_petty_cash_daily_confirmations_i19')
                    ->where('outlet_id',$outletId)->where('business_date',$date)->whereNull('revoked_at')
                    ->update(['revoked_at'=>$now,'revoked_by'=>$userId,'updated_at'=>$now]);
            }
        },3);
        return ApiResponse::ok(['id'=>$id,'message'=>'Pengeluaran Petty Cash tersimpan.']);
    }
}
