<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * I06 read-only company CoA catalogue. Never reads the legacy outlet-CoA table.
 * All requests are still protected by finance.coa.view middleware.
 */
final class ErpAfV1I06CanonicalCoaController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $params = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'search' => ['nullable', 'string', 'max:90'],
            'kind' => ['nullable', Rule::in(['ALL', 'HEADER', 'POSTABLE'])],
            'status' => ['nullable', Rule::in(['ALL', 'ACTIVE', 'INACTIVE'])],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:150'],
        ]);
        if (! Schema::hasTable('finance_v11_company_coas')) {
            throw ValidationException::withMessages([
                'setup' => ['Tabel COA V11 belum tersedia. Jalankan migration I08 terlebih dahulu.'],
            ]);
        }
        $company = $params['company_code'];
        $base = DB::table('finance_v11_company_coas')->where('company_code', $company);
        $summaryRows = (clone $base)
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('COALESCE(SUM(CASE WHEN is_header = 1 THEN 1 ELSE 0 END), 0) AS headers')
            ->selectRaw('COALESCE(SUM(CASE WHEN is_postable = 1 AND is_header = 0 THEN 1 ELSE 0 END), 0) AS postable')
            ->selectRaw('COALESCE(SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END), 0) AS inactive')
            ->first();
        $total = (int) ($summaryRows->total ?? 0);
        $query = DB::table('finance_v11_company_coas as a')
            ->leftJoin('finance_v11_company_coas as parent', function ($join): void {
                $join->on('parent.id', '=', 'a.parent_account_id')
                    ->on('parent.company_code', '=', 'a.company_code');
            })
            ->where('a.company_code', $company);
        $search = trim((string) ($params['search'] ?? ''));
        if ($search !== '') {
            // Escape LIKE wildcards entered by the user: search must be literal.
            $safe = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
            $query->where(function ($q) use ($safe): void {
                $q->whereRaw("a.code LIKE ? ESCAPE '!'", ['%'.$safe.'%'])
                    ->orWhereRaw("a.name LIKE ? ESCAPE '!'", ['%'.$safe.'%']);
            });
        }
        if (($params['kind'] ?? 'ALL') === 'HEADER') $query->where('a.is_header', true);
        if (($params['kind'] ?? 'ALL') === 'POSTABLE') $query->where('a.is_header', false)->where('a.is_postable', true);
        if (($params['status'] ?? 'ALL') === 'ACTIVE') $query->where('a.is_active', true);
        if (($params['status'] ?? 'ALL') === 'INACTIVE') $query->where('a.is_active', false);
        $page = $query->orderBy('a.code')->paginate((int) ($params['per_page'] ?? 75), [
            'a.id', 'a.company_code', 'a.code', 'a.name', 'a.account_type', 'a.normal_balance',
            'a.level_no', 'a.is_header', 'a.is_postable', 'a.is_active', 'a.account_group',
            'a.sub_group', 'a.source_row', 'a.workbook_sha256', 'parent.code as parent_code',
        ], 'page', (int) ($params['page'] ?? 1));
        $sha = $total > 0 ? (string) (clone $base)->value('workbook_sha256') : null;
        return response()->json(['success' => true, 'data' => [
            'company_code' => $company,
            'summary' => [
                'total' => $total,
                'headers' => (int) ($summaryRows->headers ?? 0),
                'postable' => (int) ($summaryRows->postable ?? 0),
                'inactive' => (int) ($summaryRows->inactive ?? 0),
                'import_required' => $total === 0,
                'workbook_sha256' => $sha,
            ],
            'items' => $page->items(),
            'pagination' => [
                'page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'per_page' => $page->perPage(),
            ],
        ]]);
    }
}
