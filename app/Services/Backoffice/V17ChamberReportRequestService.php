<?php

namespace App\Services\Backoffice;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * I07 guards only the new Chamber Report & Request launcher/open contract.
 * Existing ERP reports and exports retain their original authorization until I08.
 */
final class V17ChamberReportRequestService
{
    public function __construct(private readonly V17NavigationSessionService $navigation) {}

    private function assertSelection(User $user, string $company, string $chamber): object
    {
        $company = strtoupper(trim($company)); $chamber = strtoupper(trim($chamber));
        $this->navigation->validateSelection($user, [
            'unit_code' => 'TKJ', 'company_code' => $company, 'chamber_code' => $chamber,
        ]); // 403 for expired/cross-PT/invalid role/chamber/regular POS token.
        if (!Schema::hasTable('v17_chamber_report_request_items')) {
            throw new AuthorizationException('Katalog Report & Request V17 belum tersedia.');
        }
        // Current active Chamber role+level is authoritative for the V17 matrix.
        $today = now('Asia/Makassar')->toDateString();
        $assignment = DB::table('v17_user_company_memberships as m')
            ->join('v17_user_company_chambers as c', 'c.membership_id', '=', 'm.id')
            ->join('access_roles as r', 'r.id', '=', 'c.access_role_id')
            ->join('access_levels as l', 'l.id', '=', 'c.access_level_id')
            ->where('m.user_id', $user->getKey())->where('m.company_code', $company)
            ->where('m.is_active', true)->where('c.is_active', true)
            ->where('r.is_active', true)->where('l.is_active', true)
            ->where('c.chamber_code', $chamber)->where('r.code', $chamber)
            ->where(fn ($q) => $q->whereNull('m.effective_from')->orWhereDate('m.effective_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('m.effective_to')->orWhereDate('m.effective_to', '>=', $today))
            ->first(['c.access_role_id', 'c.access_level_id']);
        if (!$assignment) throw new AuthorizationException('Role/level Chamber tidak aktif.');
        return $assignment;
    }

    private function matrixCanView(string $portalCode, string $menuCode, object $assignment): bool
    {
        $menu = DB::table('access_menus as m')->join('access_portals as p', 'p.id', '=', 'm.portal_id')
            ->where('m.code', $menuCode)->where('p.code', $portalCode)
            ->where('m.is_active', true)->where('p.is_active', true)
            ->first(['m.id as menu_id', 'p.id as portal_id']);
        if (!$menu) return false;
        $roleId = (string) $assignment->access_role_id;
        $levelId = $assignment->access_level_id ? (string)$assignment->access_level_id : null;
        foreach ([['access_role_portal_permissions', 'portal_id'], ['access_role_menu_permissions', 'menu_id']] as [$table, $idField]) {
            $column = $idField === 'portal_id' ? 'portal_id' : 'menu_id';
            $id = (string) $menu->{$idField};
            $base = DB::table($table)->where('access_role_id', $roleId)->where($column, $id);
            $exact = $levelId ? (clone $base)->where('access_level_id', $levelId)->first(['can_view']) : null;
            $effective = $exact ?: $base->whereNull('access_level_id')->first(['can_view']);
            if (!$effective || !$effective->can_view) return false;
        }
        return true;
    }

    private function globalAssignment(User $user): ?object
    {
        return DB::table('user_access_assignments')->where('user_id', $user->getKey())
            ->first(['access_role_id', 'access_level_id']);
    }

    public function list(User $user, string $company, string $chamber): array
    {
        // FnBPP-I02: legacy Chamber gateway is no longer a supported API.
        throw new AuthorizationException('Report & Request khusus Chamber telah dinonaktifkan.');
        $company = strtoupper(trim($company)); $chamber = strtoupper(trim($chamber));
        $chamberAssignment = $this->assertSelection($user, $company, $chamber);
        $slug = strtolower(str_replace('_', '-', $chamber));
        $portalCode = 'v17-report-'.$slug;
        $legacyAssignment = $this->globalAssignment($user);
        $items = [];
        if ($legacyAssignment) {
            $rows = DB::table('v17_chamber_report_request_items as i')
                ->join('access_menus as source', 'source.code', '=', 'i.source_menu_code')
                ->join('access_portals as source_portal', 'source_portal.id', '=', 'source.portal_id')
                ->where('i.chamber_code', $chamber)->where('i.is_active', true)
                ->where('source.is_active', true)->where('source_portal.code', 'report')
                ->where('source_portal.is_active', true)
                ->orderBy('source.sort_order')->get([
                    'i.chamber_menu_code', 'i.kind', 'source.code as source_code',
                    'source.name', 'source.path',
                ]);
            foreach ($rows as $row) {
                $path = (string) $row->path;
                if (!str_starts_with($path, '/report/') || str_contains($path, ':')) continue;
                // Intersection: V17 Chamber Access Matrix AND existing report matrix.
                if (!$this->matrixCanView($portalCode, $row->chamber_menu_code, $chamberAssignment)
                    || !$this->matrixCanView('report', $row->source_code, $legacyAssignment)) continue;
                $items[] = [
                    'code' => (string)$row->chamber_menu_code,
                    'source_code' => (string)$row->source_code,
                    'name' => (string)$row->name,
                    'path' => $path,
                    'kind' => (string)$row->kind,
                ];
            }
        }
        return [
            'contract' => 'v17.i07', 'unit_code' => 'TKJ', 'company_code' => $company,
            'chamber_code' => $chamber, 'title' => 'Report & Request',
            'items' => $items, 'cache_max_age_seconds' => 0,
            'data_scope_enforced_globally' => false,
        ];
    }

    public function open(User $user, string $company, string $chamber, string $menuCode): array
    {
        // FnBPP-I02: legacy Chamber gateway is no longer a supported API.
        throw new AuthorizationException('Report & Request khusus Chamber telah dinonaktifkan.');
        $result = $this->list($user, $company, $chamber);
        $item = collect($result['items'])->firstWhere('code', $menuCode);
        if (!$item) throw new AuthorizationException('Akses menu Report & Request ditolak.');
        return [
            'authorized' => true, 'company_code' => $result['company_code'],
            'chamber_code' => $result['chamber_code'], 'menu_code' => $menuCode,
            'path' => $item['path'], 'authorizes_data_query' => false,
        ];
    }
}
