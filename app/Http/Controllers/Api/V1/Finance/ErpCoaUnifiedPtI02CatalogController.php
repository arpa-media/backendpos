<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Company CoA read-only catalog for the customer-facing finance page.
 * Deliberately refuses legacy and separate Finance V1 shadow fallback.
 */
final class ErpCoaUnifiedPtI02CatalogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'q' => ['nullable', 'string', 'max:90'],
            'kind' => ['nullable', Rule::in(['ALL', 'HEADER', 'POSTABLE'])],
            'active' => ['nullable', Rule::in(['ALL', 'ACTIVE', 'INACTIVE'])],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $company = $input['company_code'];
        $this->assertCompanyScope($request, $company);

        if (!Schema::hasTable('finance_v11_company_coas')
            || !DB::table('finance_companies')->where('code', $company)->where('is_active', true)->exists()) {
            return $this->reply($company, ['total' => 0, 'headers' => 0, 'postable' => 0, 'inactive' => 0], [], 1, 1, false);
        }

        $master = DB::table('finance_v11_company_coas')->where('company_code', $company);
        $summary = (clone $master)->selectRaw('COUNT(*) AS total')
            ->selectRaw('COALESCE(SUM(CASE WHEN is_header = 1 THEN 1 ELSE 0 END),0) AS headers')
            ->selectRaw('COALESCE(SUM(CASE WHEN is_postable = 1 AND is_header = 0 AND is_active = 1 THEN 1 ELSE 0 END),0) AS postable')
            ->selectRaw('COALESCE(SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END),0) AS inactive')->first();

        $counts = [
            'total' => (int) ($summary->total ?? 0),
            'headers' => (int) ($summary->headers ?? 0),
            'postable' => (int) ($summary->postable ?? 0),
            'inactive' => (int) ($summary->inactive ?? 0),
        ];
        if (!$counts['total']) return $this->reply($company, $counts, [], 1, 1, false);

        $query = DB::table('finance_v11_company_coas as a')
            ->leftJoin('finance_v11_company_coas as parent', function ($join): void {
                $join->on('parent.id', '=', 'a.parent_account_id')
                    ->on('parent.company_code', '=', 'a.company_code');
            })
            ->where('a.company_code', $company);

        $search = trim((string) ($input['q'] ?? ''));
        if ($search !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
            $query->where(function ($q) use ($escaped): void {
                $q->whereRaw("a.code LIKE ? ESCAPE '!'", ['%'.$escaped.'%'])
                    ->orWhereRaw("a.name LIKE ? ESCAPE '!'", ['%'.$escaped.'%']);
            });
        }
        if (($input['kind'] ?? 'ALL') === 'HEADER') $query->where('a.is_header', true);
        if (($input['kind'] ?? 'ALL') === 'POSTABLE') $query->where('a.is_header', false)->where('a.is_postable', true);
        if (($input['active'] ?? 'ACTIVE') === 'ACTIVE') $query->where('a.is_active', true);
        if (($input['active'] ?? 'ACTIVE') === 'INACTIVE') $query->where('a.is_active', false);

        $page = $query->orderBy('a.code')->paginate(75, [
            'a.id', 'a.code', 'a.name', 'a.account_type', 'a.normal_balance', 'a.level_no',
            'a.is_header', 'a.is_postable', 'a.is_active', 'parent.code as parent_code',
        ], 'page', (int) ($input['page'] ?? 1));

        $items = collect($page->items())->map(static fn ($row) => [
            'id' => (string) $row->id,
            'code' => (string) $row->code,
            'name' => (string) $row->name,
            'type' => (string) $row->account_type,
            'normal_balance' => (string) ($row->normal_balance ?? ''),
            'level' => (int) $row->level_no,
            'header' => (bool) $row->is_header,
            'postable' => (bool) $row->is_postable,
            'active' => (bool) $row->is_active,
            'parent_code' => $row->parent_code ? (string) $row->parent_code : null,
        ])->all();

        return $this->reply($company, $counts, $items, $page->currentPage(), $page->lastPage(), true);
    }

    private function assertCompanyScope(Request $request, string $company): void
    {
        $scope = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        $corporate = (bool) $request->attributes->get('outlet_scope_can_adjust', false)
            && !OutletScope::isLocked($request);
        if ($corporate) return;
        $allowed = array_values(array_filter(array_map('strval', $scope['outlet_ids'] ?? [])));
        if (!$allowed || !Schema::hasTable('finance_outlet_company_mappings')
            || !DB::table('finance_outlet_company_mappings')->where('company_code', $company)
                ->where('is_active', true)->whereIn('outlet_id', $allowed)->exists()) {
            abort(403, 'Anda tidak memiliki akses ke daftar akun PT ini.');
        }
    }

    private function reply(string $company, array $summary, array $items, int $page, int $last, bool $ready): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            'company_code' => $company,
            'ready' => $ready,
            'summary' => $summary,
            'items' => $items,
            'pagination' => ['page' => $page, 'last_page' => $last],
        ]])->header('Cache-Control', 'no-store, private');
    }
}
