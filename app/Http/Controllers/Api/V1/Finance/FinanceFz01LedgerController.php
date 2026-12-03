<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceFz01LedgerExportService;
use App\Services\Finance\FinanceFz01OpeningDraftService;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final class FinanceFz01LedgerController extends Controller
{
    public function __construct(
        private readonly FinanceFz01LedgerExportService $exports,
        private readonly FinanceFz01OpeningDraftService $opening
    ) {}

    public function excel(Request $request): mixed
    {
        $data = $this->ledgerFilters($request);
        return $this->guard(fn () => $this->exports->xlsx($data));
    }
    public function printable(Request $request): mixed
    {
        $data = $this->ledgerFilters($request);
        return $this->guard(fn () => $this->exports->printable($data));
    }
    public function openingOptions(Request $request): mixed
    {
        $data = $request->validate(['company_code' => ['required','in:BKJB,MDMF']]);
        return $this->guard(fn () => ApiResponse::ok($this->opening->options($data['company_code'])));
    }
    public function openingDraft(Request $request): mixed
    {
        $data = $request->validate([
            'company_code' => ['required','in:BKJB,MDMF'],
            'outlet_id' => ['nullable','string','size:26'],
            'period_ym' => ['required','date_format:Y-m'],
            'lines' => ['required','array','min:2','max:100'],
            'lines.*.v11_coa_id' => ['required','string','size:26'],
            'lines.*.debit' => ['nullable','regex:/^[0-9]{1,13}(?:\.[0-9]{1,2})?$/'],
            'lines.*.credit' => ['nullable','regex:/^[0-9]{1,13}(?:\.[0-9]{1,2})?$/'],
        ]);
        return $this->guard(function () use ($request, $data): mixed {
            $scope = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
            $outlet = $data['outlet_id'] ?? null;
            if ($outlet !== null && !in_array($outlet, array_map('strval', $scope['outlet_ids'] ?? []), true)) {
                throw new InvalidArgumentException('Outlet berada di luar scope akses.');
            }
            if ($outlet === null && (! (bool) $request->attributes->get('outlet_scope_can_adjust', false)
                || OutletScope::isLocked($request))) {
                throw new InvalidArgumentException('Saldo awal tingkat PT memerlukan hak Finance corporate.');
            }
            return ApiResponse::ok($this->opening->stage($data,
                $request->user() ? (string) $request->user()->getAuthIdentifier() : null),
                'Draft saldo awal tersimpan. Belum memengaruhi GL.');
        });
    }

    private function ledgerFilters(Request $request): array
    {
        return $request->validate([
            'account_id' => ['required','string','size:26'],
            'company_code' => ['required','in:BKJB,MDMF'],
            'outlet_id' => ['nullable','string','size:26'],
            'marking' => ['nullable','in:ALL,MARKING,UNMARKING'],
            'date_basis' => ['nullable','in:BUSINESS,JOURNAL'],
            'date_from' => ['nullable','date_format:Y-m-d'],
            'date_to' => ['nullable','date_format:Y-m-d','after_or_equal:date_from'],
            'source_type' => ['nullable','string','max:40'],
        ]);
    }
    private function guard(callable $callback): mixed
    {
        try { return $callback(); }
        catch (InvalidArgumentException|LogicException|RuntimeException $error) {
            return ApiResponse::error($error->getMessage(), 'FZ01_SAFE_STOP', 422);
        }
    }
}
