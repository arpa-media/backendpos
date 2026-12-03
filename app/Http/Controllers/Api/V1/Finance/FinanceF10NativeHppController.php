<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceF10NativeHppDraftService;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class FinanceF10NativeHppController extends Controller
{
    public function __construct(private readonly FinanceF10NativeHppDraftService $service) {}

    private function respond(callable $call)
    {
        try { return ApiResponse::ok($call()); }
        catch (InvalidArgumentException $e) { return ApiResponse::error($e->getMessage(), 'F10_VALIDATION_BLOCKED', 422); }
    }

    private function mutationOutlet(Request $r, string $outlet): void
    {
        $scope = BackofficeOutletScope::resolve($r, FinanceOutletFilter::FILTER_ALL, false);
        $ids = array_map('strval', $scope['outlet_ids'] ?? []);
        if (!in_array($outlet, $ids, true)) abort(403, 'Aksi HPP di luar scope outlet pengguna.');
    }

    private function input(Request $r): array
    {
        return $r->validate([
            'source_type' => ['required', Rule::in(['COGS', 'VARIANCE', 'SPOIL'])],
            'reference_id' => ['required', 'string', 'size:26'],
        ]);
    }

    public function mappings(Request $r)
    {
        $d = $r->validate(['company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'outlet_id' => ['required', 'string', 'size:26']]);
        // Finance VIEW is across PT; mutating mappings remains outlet-scoped.
        return $this->respond(fn () => $this->service->mappings($d['company_code'], $d['outlet_id']));
    }

    public function saveMapping(Request $r)
    {
        $d = $r->validate([
            'company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'outlet_id' => ['required', 'string', 'size:26'],
            'role' => ['required', 'string', Rule::in(['INVENTORY','COGS_EXPENSE','VARIANCE_LOSS','VARIANCE_GAIN','SPOIL_EXPENSE'])],
            'v11_coa_id' => ['required', 'string', 'size:26'],
        ]);
        $this->mutationOutlet($r, $d['outlet_id']);
        return $this->respond(fn () => $this->service->saveMapping(
            $d['company_code'], $d['outlet_id'], $d['role'], $d['v11_coa_id'],
            (string) $r->user()?->getAuthIdentifier()
        ));
    }

    public function preview(Request $r)
    {
        $d = $this->input($r);
        // Preview is read-only even for another PT/outlet.
        return $this->respond(fn () => $this->service->preview($d['source_type'], $d['reference_id']));
    }

    public function draft(Request $r)
    {
        $d = $this->input($r);
        $extra = $r->validate([
            'source_sha256' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'plan_sha256' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'confirm_valuation' => ['required', 'accepted'],
            'confirm_no_overlap' => ['required', 'accepted'],
        ]);
        // Resolve the source first; never trust a client-supplied outlet/PT for mutation scope.
        return $this->respond(function () use ($r, $d, $extra) {
            $preview = $this->service->preview($d['source_type'], $d['reference_id']);
            $this->mutationOutlet($r, (string) $preview['source']['outlet_id']);
            if (!hash_equals($preview['source_sha256'], $extra['source_sha256'])
                || !hash_equals($preview['plan_sha256'], $extra['plan_sha256'])) {
                throw new InvalidArgumentException('Sumber atau mapping berubah sejak preview.');
            }
            return $this->service->stage($d['source_type'], $d['reference_id'],
                $extra['source_sha256'], $extra['plan_sha256'], (string) $r->user()?->getAuthIdentifier());
        });
    }
}
