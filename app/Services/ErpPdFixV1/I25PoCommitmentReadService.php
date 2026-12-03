<?php

namespace App\Services\ErpPdFixV1;

use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\Finance\FinanceScopeResolver;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Finance I25: one immutable, VIRTUAL non-GL commitment per PRv2 purchase order.
 * Reading this queue does not stage an I14 event or produce a journal.
 */
final class I25PoCommitmentReadService
{
    public const CONTRACT = 'ERP-PD-FIX-V1-I25';

    public function __construct(private readonly FinanceScopeResolver $financeScope) {}

    public function list(Request $request, string $company, int $pageSize, ?string $exactRequest = null): array
    {
        $this->financeScope->resolve($company, null); // active PT must exist; Pinia is only a filter.
        foreach (['pur_v2_requests', 'pur_v2_purchase_orders', 'pur_v2_ap_liabilities',
            'finance_v11_i14_events', 'finance_outlet_company_mappings'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new InvalidArgumentException("I25 prerequisite missing: {$table}. Run existing PRv2/I14 migrations, then retry.");
            }
        }

        $scope = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        $outlets = array_values(array_unique(array_filter(array_map('strval', $scope['outlet_ids'] ?? []))));
        $corporate = (bool)$request->attributes->get('outlet_scope_can_adjust', false)
            && !OutletScope::isLocked($request);
        if (!$corporate && trim((string)($request->user()?->outlet_id ?? '')) === ''
            && !OutletScope::id($request)) {
            // BackofficeOutletScope's ALL fallback must never authorize an
            // unassigned account to read every PT's outlet documents.
            $outlets = [];
        }

        // Important: Access Matrix gives the menu right; outlet AND PT mapping is
        // checked on the server, regardless of the PT selected in Pinia.
        $query = DB::table('pur_v2_purchase_orders as po')
            ->join('pur_v2_requests as r', 'r.id', '=', 'po.request_id')
            ->leftJoin('pur_v2_ap_liabilities as ap', 'ap.request_id', '=', 'r.id')
            ->leftJoin('finance_v11_i14_events as event', function ($join): void {
                $join->on('event.request_id', '=', 'r.id')
                    ->where('event.stage', '=', 'PO_COMMITMENT');
            })
            ->where('po.company_code', $company)
            ->where('r.company_code', $company)
            ->where('r.mode', 'PENGAJUAN')
            ->when($exactRequest !== null, static function ($query) use ($exactRequest): void {
                $query->where(static function ($match) use ($exactRequest): void {
                    $match->where('r.id', $exactRequest)->orWhere('r.request_number', $exactRequest);
                });
            })
            ->where('po.currency', 'IDR')
            ->whereIn('po.status', ['ISSUED', 'RELEASED'])
            ->where(function ($q) use ($company, $outlets, $corporate): void {
                $q->where(function ($inner) use ($company, $outlets): void {
                    $inner->whereIn('r.outlet_id', $outlets)
                        ->whereExists(function ($mapping) use ($company): void {
                            $mapping->selectRaw('1')
                                ->from('finance_outlet_company_mappings as m')
                                ->whereColumn('m.outlet_id', 'r.outlet_id')
                                ->where('m.company_code', $company)
                                ->where('m.is_active', true)
                                ->where(function ($dates): void {
                                    $dates->whereNull('m.effective_from')
                                        ->orWhereDate('m.effective_from', '<=', now('Asia/Jakarta')->toDateString());
                                })
                                ->where(function ($dates): void {
                                    $dates->whereNull('m.effective_to')
                                        ->orWhereDate('m.effective_to', '>=', now('Asia/Jakarta')->toDateString());
                                });
                        });
                });
                if ($corporate) $q->orWhereNull('r.outlet_id');
            })
            ->orderByDesc('po.issued_at')
            ->orderByDesc('po.id');

        // PO(request_id) and I14(request_id, stage) are UNIQUE by schema;
        // query one document each, even if subsequent economic stages exist.
        $rows = $query->limit($pageSize + 1)->get([
            'po.id as purchase_order_id', 'po.order_number', 'po.status as po_status',
            'po.issued_at', 'po.estimated_total', 'r.id as request_id',
            'r.request_number', 'r.status as request_status', 'r.mode',
            'r.outlet_id', 'r.company_code', 'r.source_chamber', 'r.category_code',
            'ap.id as provisional_ap_id', 'ap.status as provisional_ap_status',
            'ap.provisional_amount as provisional_ap_amount',
            'ap.gl_posting_status as provisional_ap_gl_status',
            'event.id as i14_commitment_event_id', 'event.status as i14_commitment_status',
            'event.amount as i14_commitment_amount',
            'event.general_posting_id as i14_general_posting_id',
        ]);

        $hasMore = $rows->count() > $pageSize;
        $items = $rows->take($pageSize)->map(static function ($row): array {
            $warnings = [];
            if ($row->provisional_ap_id === null) $warnings[] = 'MISSING_PROVISIONAL_AP';
            if ($row->provisional_ap_amount !== null
                && (string)$row->provisional_ap_amount !== (string)$row->estimated_total) {
                $warnings[] = 'PROVISIONAL_AP_AMOUNT_MISMATCH';
            }
            if ($row->i14_commitment_amount !== null
                && (string)$row->i14_commitment_amount !== (string)$row->estimated_total) {
                $warnings[] = 'I14_COMMITMENT_AMOUNT_MISMATCH';
            }
            if ($row->provisional_ap_gl_status !== null
                && !in_array((string)$row->provisional_ap_gl_status, ['NOT_POSTED', 'NO_AP_GL'], true)) {
                $warnings[] = 'LEGACY_AP_GL_REVIEW_REQUIRED';
            }
            if ($row->i14_general_posting_id !== null) {
                $warnings[] = 'COMMITMENT_HAS_GL_LINK_REVIEW_REQUIRED';
            }

            return [
                'source_key' => 'PURV2:PO:'.(string)$row->purchase_order_id,
                'purchase_order_id' => (string)$row->purchase_order_id,
                'order_number' => (string)$row->order_number,
                'request_id' => (string)$row->request_id,
                'request_number' => (string)($row->request_number ?? ''),
                'request_status' => (string)$row->request_status,
                'company_code' => (string)$row->company_code,
                'outlet_id' => $row->outlet_id,
                'category_code' => (string)$row->category_code,
                'source_chamber' => (string)$row->source_chamber,
                'amount' => (string)$row->estimated_total,
                'provisional_ap_amount' => $row->provisional_ap_amount === null ? null : (string)$row->provisional_ap_amount,
                'currency' => 'IDR',
                'issued_at' => (string)$row->issued_at,
                'po_status' => (string)$row->po_status,
                'commitment_status' => $row->i14_commitment_event_id ? (string)$row->i14_commitment_status : 'VIRTUAL_NOT_STAGED',
                'i14_commitment_event_id' => $row->i14_commitment_event_id,
                'i14_stage' => 'PO_COMMITMENT',
                'non_ledger' => true,
                'general_posting_id' => null,
                'coa_status' => 'NOT_APPLICABLE_NON_GL',
                'next_action' => $row->po_status === 'ISSUED' ? 'AWAIT_FINANCE_TRANSFER_PROOF' : 'ADVANCE_RECONCILIATION_REVIEW',
                'warnings' => $warnings,
            ];
        })->values()->all();

        return [
            'contract' => self::CONTRACT,
            'mode' => 'READ_ONLY_NON_GL',
            'company_code' => $company,
            'items' => $items,
            'has_more' => $hasMore,
            'limit' => $pageSize,
            'journal_rows_created' => 0,
            'note' => 'PO commitment is not a General Posting DRAFT and does not debit/credit COA. I14 PO_COMMITMENT evidence is displayed if already staged.',
        ];
    }
}
