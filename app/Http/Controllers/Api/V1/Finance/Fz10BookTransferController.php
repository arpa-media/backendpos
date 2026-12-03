<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\Finance\Fz10BookTransferClearingService;
use App\Support\BackofficeOutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

final class Fz10BookTransferController extends Controller
{
    public function __construct(private readonly Fz10BookTransferClearingService $service) {}

    public function mapping(Request $request)
    {
        $data = $request->validate(['company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])]]);
        $this->assertOutletCompanyScope($request, $data['company_code']);
        return response()->json(['data' => $this->service->mapping($data['company_code'])]);
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB', 'MDMF'])],
            'clearing_coa_id' => ['required', 'string', 'size:26'],
        ]);
        $this->assertOutletCompanyScope($request, $data['company_code']);
        return response()->json(['data' => $this->service->save(
            $data['company_code'], $data['clearing_coa_id'],
            (string) $request->user()?->getAuthIdentifier(),
        )]);
    }

    public function proof(Request $request, string $id)
    {
        abort_unless(preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $id), 404);
        $source = DB::table('finance_treasury_transactions')->where('id', $id)
            ->where('transaction_type', 'book_transfer')->first(['company_code']);
        abort_unless($source, 404);
        $this->assertOutletCompanyScope($request, (string) $source->company_code);
        $document = $this->service->proof($id);
        return Storage::disk($document['disk'])->download($document['path'], $document['filename']);
    }

    /** Respect the same locked/assigned outlet company scope as Backoffice. */
    private function assertOutletCompanyScope(Request $request, string $company): void
    {
        $scope = BackofficeOutletScope::resolve($request, null, true);
        $ids = array_values(array_unique(array_filter(array_map('strval', $scope['outlet_ids'] ?? []))));
        abort_unless($ids !== [] && DB::table('finance_outlet_company_mappings')
            ->whereIn('outlet_id', $ids)->where('company_code', $company)
            ->where('is_active', true)->exists(), 403, 'PT di luar scope outlet aktif Finance.');
    }
}
