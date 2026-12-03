<?php

namespace App\Services\OutletShopping;

use Illuminate\Support\Facades\DB;

/** V21-I04: read-only, outlet-authorized queue spanning one or all outlets. */
class OutletShoppingApprovalListService
{
    /** @param array<int, string> $outletIds Resolved from authenticated outlet scope, never from a raw client list. */
    public function paginate(array $outletIds, array $filters): array
    {
        $outletIds = array_values(array_unique(array_filter(array_map('strval', $outletIds))));
        $query = DB::table('fnb_os_requests as r')
            ->join('outlets as o', 'o.id', '=', 'r.outlet_id')
            ->leftJoin('fnb_os_request_decisions as d', 'd.request_id', '=', 'r.id')
            ->whereIn('r.outlet_id', $outletIds)
            ->whereIn('r.status', ['submitted', 'approved', 'partially_approved', 'rejected']);

        if (! empty($filters['status'])) $query->where('r.status', $filters['status']);
        if (! empty($filters['date_from'])) $query->whereDate('r.request_date', '>=', $filters['date_from']);
        if (! empty($filters['date_to'])) $query->whereDate('r.request_date', '<=', $filters['date_to']);
        if (! empty($filters['q'])) {
            $term = addcslashes(trim((string) $filters['q']), '%_\\');
            $query->where('r.request_number', 'like', "%{$term}%");
        }

        $page = $query->select([
            'r.id', 'r.request_number', 'r.outlet_id',
            'o.name as outlet_name', 'o.code as outlet_code',
            'r.request_date', 'r.needed_date', 'r.status', 'r.lock_version',
            'r.submitted_at', 'r.updated_at', 'd.decided_at', 'd.decided_by_user_id',
        ])->orderByDesc('r.submitted_at')->orderByDesc('r.id')
            ->paginate(min(max((int) ($filters['per_page'] ?? 20), 5), 100));

        return [
            'items' => array_map(static fn ($row) => (array) $row, $page->items()),
            'pagination' => [
                'total' => $page->total(), 'per_page' => $page->perPage(),
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'from' => $page->firstItem(), 'to' => $page->lastItem(),
            ],
        ];
    }
}
