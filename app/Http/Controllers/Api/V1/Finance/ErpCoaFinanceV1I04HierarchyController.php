<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpCoaFinanceV1\I03CanonicalCoaService;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Read-only canonical hierarchy for existing Finance CoA menu/permission.
 * Never falls back to legacy/V11 tables if I03 is missing or inconsistent.
 */
final class ErpCoaFinanceV1I04HierarchyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
        ]);
        $company = $input['company_code'];
        $this->assertCompanyScope($request, $company);
        $expected = I03CanonicalCoaService::EXPECTED[$company];
        $base = [
            'company_code' => $company,
            'source' => 'ERP-COA-FINANCE-V1-I03',
            'read_only' => true,
            'name_policy' => $company === 'APB' ? 'APB_OWN_HIERARCHY' : 'HIERARCHY',
            'combined_report_policy' => 'BKJB_MDMF_ONLY_APB_SEPARATE',
            'expected_accounts' => $expected,
            'workbook_sha256' => I03CanonicalCoaService::WORKBOOK_SHA256,
        ];
        if (! Schema::hasTable(I03CanonicalCoaService::MASTER)) {
            return $this->reply($base, 'MIGRATION_REQUIRED', [], $this->emptySummary($expected));
        }

        // Company filter uses the (company_code, code/source_row) indexes.
        // At most 523 rows; exactly one bounded master-data query per PT switch.
        $rows = DB::table(I03CanonicalCoaService::MASTER)
            ->where('company_code', $company)
            ->orderBy('source_row')
            ->get(['id', 'company_code', 'code', 'name', 'account_type',
                'normal_balance', 'parent_account_id', 'level_no', 'is_header',
                'is_postable', 'is_active', 'account_group', 'sub_group',
                'section', 'subsection', 'source_row', 'workbook_sha256']);
        if ($rows->isEmpty()) {
            return $this->reply($base, 'IMPORT_REQUIRED', [], $this->emptySummary($expected));
        }
        $byId = [];
        $codes = [];
        foreach ($rows as $record) {
            $byId[(string) $record->id] = $record;
            $codes[(string) $record->code] = ($codes[(string) $record->code] ?? 0) + 1;
        }
        $items = [];
        $headers = 0;
        $postable = 0;
        $inactive = 0;
        $invalid = $rows->count() !== $expected;
        foreach ($rows as $record) {
            $parent = $record->parent_account_id === null
                ? null : ($byId[(string) $record->parent_account_id] ?? null);
            $isHeader = (bool) $record->is_header;
            $isPostable = (bool) $record->is_postable;
            $isActive = (bool) $record->is_active;
            if ($isHeader) $headers++;
            if ($isPostable) $postable++;
            if (! $isActive) $inactive++;
            if (($codes[(string) $record->code] ?? 0) !== 1
                || (string) $record->workbook_sha256 !== I03CanonicalCoaService::WORKBOOK_SHA256
                || $isHeader === $isPostable || ($isPostable && $record->normal_balance === null)
                || ($record->parent_account_id !== null && (
                    $parent === null || (string) $parent->company_code !== $company
                    || ! (bool) $parent->is_header
                    || ! str_starts_with((string) $record->code, (string) $parent->code)
                ))) {
                $invalid = true;
            }
            $items[] = [
                'id' => (string) $record->id,
                'company_code' => $company,
                'code' => (string) $record->code,
                'name' => (string) $record->name,
                'parent_code' => $parent ? (string) $parent->code : null,
                'account_type' => (string) $record->account_type,
                'normal_balance' => $record->normal_balance,
                'is_header' => $isHeader,
                'is_postable' => $isPostable,
                'is_active' => $isActive,
                'level_no' => (int) $record->level_no,
                'account_group' => $record->account_group,
                'sub_group' => $record->sub_group,
                'section' => $record->section,
                'subsection' => $record->subsection,
                'source_row' => (int) $record->source_row,
            ];
        }
        $invalid = $invalid || $headers !== 113 || $postable !== $expected - 113;
        if ($invalid) {
            // Fail closed on stale/mixed source or broken parent relation. Never
            // render a partly updated master as if it were valid Finance CoA.
            return $this->reply($base, 'DATA_INTEGRITY_BLOCKED', [], $this->emptySummary($expected));
        }
        return $this->reply($base, 'READY', $items, [
            'total' => $rows->count(), 'headers' => $headers, 'postable' => $postable,
            'inactive' => $inactive, 'import_required' => false,
        ]);
    }

    private function assertCompanyScope(Request $request, string $company): void
    {
        $scope = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        $corporate = (bool) $request->attributes->get('outlet_scope_can_adjust', false)
            && ! OutletScope::isLocked($request);
        if ($corporate) return;
        $ids = array_values(array_filter(array_map('strval', $scope['outlet_ids'] ?? [])));
        if ($ids === [] || ! Schema::hasTable('finance_outlet_company_mappings')
            || ! DB::table('finance_outlet_company_mappings')
                ->whereIn('outlet_id', $ids)
                ->where('company_code', $company)->where('is_active', true)->exists()) {
            abort(403, 'Akses CoA PT tidak sesuai scope Finance dan Access Matrix Anda.');
        }
    }

    private function emptySummary(int $expected): array
    {
        return ['total' => 0, 'headers' => 0, 'postable' => 0,
            'inactive' => 0, 'import_required' => true, 'expected' => $expected];
    }

    private function reply(array $base, string $status, array $items, array $summary): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $base + [
            'status' => $status, 'summary' => $summary, 'items' => $items,
        ]])->header('Cache-Control', 'no-store, private');
    }
}
