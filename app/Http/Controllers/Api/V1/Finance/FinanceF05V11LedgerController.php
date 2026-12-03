<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceF05V11LedgerReadService;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/** Read-only within Finance TKJ (BKJB/MDMF). Housemade/APB uses its own portal. */
final class FinanceF05V11LedgerController extends Controller
{
    public function __construct(private readonly FinanceF05V11LedgerReadService $ledger) {}

    public function options(): mixed
    {
        return $this->respond(fn () => $this->ledger->options());
    }

    public function overview(Request $request): mixed
    {
        $filters = $this->filters($request);
        return $this->respond(fn () => $this->ledger->overview($filters));
    }

    public function outlets(Request $request): mixed
    {
        $filters = $this->filters($request, true);
        return $this->respond(fn () => $this->ledger->outlets($filters, $filters['account_id']));
    }

    public function transactions(Request $request): mixed
    {
        $filters = $this->filters($request, true);
        return $this->respond(fn () => $this->ledger->transactions(
            $filters, $filters['account_id'], (int) ($filters['page'] ?? 1), (int) ($filters['per_page'] ?? 50)
        ));
    }

    public function journal(string $id): mixed
    {
        if (!preg_match('/^[a-zA-Z0-9]{26}$/D', $id)) {
            return ApiResponse::error('ID jurnal tidak valid.', 'V11_LEDGER_NOT_FOUND', 404);
        }
        return $this->respond(fn () => $this->ledger->journal($id), 404);
    }

    private function filters(Request $request, bool $requiresAccount = false): array
    {
        $data = $request->validate([
            'company_code' => ['nullable', 'in:BKJB,MDMF,ALL'],
            'outlet_id' => ['nullable', 'string', 'size:26'],
            'marking' => ['nullable', 'in:ALL,MARKING,UNMARKING'],
            'date_basis' => ['nullable', 'in:JOURNAL,BUSINESS'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'source_type' => ['nullable', 'string', 'max:40'],
            'account_query' => ['nullable', 'string', 'max:120'],
            'account_id' => [$requiresAccount ? 'required' : 'nullable', 'string', 'size:26'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        if (($data['company_code'] ?? null) === 'ALL') unset($data['company_code']);
        return $data;
    }

    private function respond(callable $callback, int $errorStatus = 422): mixed
    {
        try { return ApiResponse::ok($callback()); }
        catch (InvalidArgumentException|RuntimeException $exception) {
            return ApiResponse::error($exception->getMessage(), 'V11_LEDGER_READ_FAILED', $errorStatus);
        }
    }
}
