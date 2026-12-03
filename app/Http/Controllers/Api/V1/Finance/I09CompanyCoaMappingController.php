<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpV11\I09CompanyCoaMappingService;
use App\Services\ErpV11\I05OutletPaymentScope;
use App\Services\ErpRaV1\I12I13FinanceAuthority;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class I09CompanyCoaMappingController extends Controller
{
    public function __construct(private readonly I09CompanyCoaMappingService $service,
        private readonly I12I13FinanceAuthority $rights) {}

    private function response(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data]);
    }

    public function catalogs(Request $request): JsonResponse
    {
        $this->rights->actor($request, false);
        $this->service->assertReady();
        $company = strtoupper(trim((string) $request->query('company_code', 'BKJB')));
        $request->merge(['company_code' => $company]);
        $request->validate(['company_code' => ['required', Rule::in(['BKJB','MDMF','APB'])]]);
        // Do not return all companies' CoA in one call; keep payload bounded.
        $coas = DB::table('finance_v11_company_coas')
            ->where('company_code', $company)->where('is_active', true)->where('is_postable', true)
            ->where('is_header', false)->orderBy('code')->get(['id', 'code', 'name', 'account_type']);
        $outlets = DB::table('outlets as o')
            ->join('finance_outlet_company_mappings as f', 'f.outlet_id', '=', 'o.id')
            ->leftJoin('finance_v11_outlet_aliases as a', 'a.outlet_id', '=', 'o.id')
            ->where('f.company_code', $company)->where('f.is_active', true)->where('o.is_active', true)
            ->orderBy('o.name')->get(['o.id', 'o.code', 'o.name', 'a.company_outlet_code']);
        // Keep the existing {id, outlet_id, name, type} API shape consumed by Vue.
        // Payment methods are global; each active outlet association is one row.
        $paymentRows = I05OutletPaymentScope::forOutlets($outlets->pluck('id')->all())
            ->distinct()->orderBy('pm.name')->orderBy('opm.outlet_id')->orderBy('pm.id')
            ->get(['pm.id as id', 'opm.outlet_id as outlet_id', 'pm.name as name', 'pm.type as type']);
        $counts = DB::table('finance_v11_company_coas')->where('company_code', $company)->selectRaw('COUNT(*) AS total')->first();
        return $this->response([
            'company_code' => $company, 'companies' => DB::table('finance_companies')->where('is_active', true)->whereIn('code', ['BKJB','MDMF','APB'])->orderBy('code')->get(['code', 'name']),
            'coas' => $coas, 'coa_total' => (int) $counts->total,
            'outlets' => $outlets, 'payment_methods' => $paymentRows,
            'mapping_types' => I09CompanyCoaMappingService::ROLES,
            'import_required' => $coas->isEmpty(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->rights->actor($request, false);
        $this->service->assertReady();
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB','MDMF','APB'])],
            'outlet_id' => ['nullable', 'string', 'max:26'],
            'mapping_type' => ['nullable', Rule::in(I09CompanyCoaMappingService::ROLES)],
            'page' => ['nullable','integer','min:1'],
        ]);
        $query = DB::table('finance_v11_coa_mappings as m')
            ->join('finance_v11_company_coas as c', 'c.id', '=', 'm.coa_id')
            ->leftJoin('outlets as o', 'o.id', '=', 'm.outlet_id')
            ->leftJoin('payment_methods as p', 'p.id', '=', 'm.payment_method_id')
            ->where('m.company_code', $data['company_code']);
        if (! empty($data['outlet_id'])) $query->where('m.outlet_id', $data['outlet_id']);
        if (! empty($data['mapping_type'])) $query->where('m.mapping_type', $data['mapping_type']);
        $pages = $query->orderBy('m.mapping_type')->orderBy('o.name')->paginate(30, [
            'm.id', 'm.company_code', 'm.outlet_id', 'm.payment_method_id', 'm.mapping_type',
            'm.coa_id', 'm.is_active', 'm.notes', 'm.updated_at',
            'c.code as coa_code', 'c.name as coa_name', 'o.name as outlet_name', 'p.name as payment_name',
        ]);
        return $this->response(['items' => $pages->items(), 'total' => $pages->total(), 'page' => $pages->currentPage(), 'last_page' => $pages->lastPage()]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->rights->actor($request, true);
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB','MDMF','APB'])],
            'outlet_id' => ['nullable', 'string', 'size:26'],
            'payment_method_id' => ['nullable','string','size:26'],
            'mapping_type' => ['required', Rule::in(I09CompanyCoaMappingService::ROLES)],
            'coa_id' => ['required','string','size:26'],
            'is_active' => ['boolean'], 'notes' => ['nullable','string','max:1000'],
        ]);
        $data['outlet_id'] = $data['outlet_id'] ?? null;
        $data['payment_method_id'] = $data['payment_method_id'] ?? null;
        $result = $this->service->upsert($data, $request->user()?->id);
        return $this->response($result);
    }
}
