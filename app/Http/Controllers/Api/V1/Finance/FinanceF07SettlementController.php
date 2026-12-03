<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceF07SettlementDraftService;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class FinanceF07SettlementController extends Controller
{
    public function __construct(private readonly FinanceF07SettlementDraftService $service) {}

    private function writeOutlets(Request $request): array
    {
        $scope = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        return array_values(array_filter(array_map('strval', $scope['outlet_ids'] ?? [])));
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'company_code' => ['nullable','in:BKJB,MDMF,APB'],
            'outlet_id' => ['nullable','string','size:26'],
            'marking' => ['nullable','in:MARKING,UNMARKING'],
            'date_from' => ['nullable','date_format:Y-m-d'],
            'date_to' => ['nullable','date_format:Y-m-d','after_or_equal:date_from'],
        ]);
    }

    private function input(Request $request, bool $upload): array
    {
        $rules = [
            'items' => ['required','array','min:1','max:40'],
            'items.*.allocation_id' => ['required','string','size:26','distinct'],
            'items.*.amount' => ['required','numeric','gt:0','decimal:0,2'],
            'settlement_date' => ['required','date_format:Y-m-d'],
            'bank_amount' => ['nullable','numeric','min:0','decimal:0,2'],
            'mdr_amount' => ['nullable','numeric','min:0','decimal:0,2'],
            'admin_amount' => ['nullable','numeric','min:0','decimal:0,2'],
            // ERP-FZ08:BANK-CHOICE — controlled override only for bank account.
            'bank_coa_id' => ['nullable','string','size:26'],
            'bank_reference' => ['nullable','string','max:140'],
            'note' => ['nullable','string','max:2000'],
        ];
        if ($upload) $rules['attachment'] = ['nullable','file','mimes:pdf,jpg,jpeg,png','max:5120'];
        return $request->validate($rules);
    }

    private function safe(callable $callback)
    {
        try { return ApiResponse::ok($callback()); }
        catch (InvalidArgumentException $e) { return ApiResponse::error($e->getMessage(), 'FINANCE_F07_INVALID', 422); }
    }

    public function sources(Request $request)
    {
        $filters = $this->filters($request);
        return $this->safe(fn () => ['items' => $this->service->sources($filters)]);
    }

    public function batches(Request $request)
    {
        $filters = $this->filters($request);
        return $this->safe(fn () => ['items' => $this->service->batches($filters)]);
    }

    public function show(string $id)
    {
        return $this->safe(fn () => $this->service->details($id));
    }

    public function preview(Request $request)
    {
        $data = $this->input($request, false);
        return $this->safe(fn () => $this->service->preview($data, $this->writeOutlets($request)));
    }

    public function stage(Request $request)
    {
        $data = $this->input($request, true);
        return $this->safe(function () use ($request, $data): array {
            $allowed = $this->writeOutlets($request);
            // No orphan private file: preflight all accounting/mutation checks first.
            $this->service->preview($data, $allowed);
            $path = null;
            try {
                if ($request->hasFile('attachment')) {
                    $path = $request->file('attachment')->store('finance/f07-settlement', 'local');
                    if (!$path) throw new InvalidArgumentException('Gagal menyimpan bukti bank secara privat.');
                }
                return $this->service->stage($data, $allowed, $request->user()?->id, $path);
            } catch (\Throwable $error) {
                if ($path) Storage::disk('local')->delete($path);
                throw $error;
            }
        });
    }

    public function download(string $id)
    {
        $record = $this->service->details($id);
        $path = (string) ($record['batch']['attachment_path'] ?? '');
        if ($path === '' || !Storage::disk('local')->exists($path)) {
            throw ValidationException::withMessages(['attachment' => 'Bukti settlement tidak tersedia.']);
        }
        return Storage::disk('local')->download($path, 'settlement-'.$id.'.'.pathinfo($path, PATHINFO_EXTENSION));
    }
}
