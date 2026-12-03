<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2ExecutiveService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Read-only diagnostics; never repairs task data or grants permissions. */
final class Prv2ApprovalI01AuditCommand extends Command
{
    protected $signature = 'prv2:approval-i01-audit
        {--user= : ULID akun Executive/Admin Backoffice}
        {--request= : ULID pengajuan spesifik untuk diagnosis}
        {--company= : Filter BKJB/MDMF/APB}
        {--chamber= : Filter chamber PRv2}';

    protected $description = 'PRv2 I01 read-only: submitted tasks, grants, Executive queue and per-request eligibility';

    public function handle(FundRequestV2ExecutiveService $service): int
    {
        foreach (['pur_v2_requests', 'pur_v2_approval_tasks', 'user_access_assignments',
            'access_roles', 'access_levels', 'v17_company_chamber_executives',
            'access_portals', 'access_menus', 'access_role_portal_permissions',
            'access_role_menu_permissions'] as $table) {
            if (!Schema::hasTable($table)) {
                $this->error('Tabel belum tersedia: ' . $table);
                return self::FAILURE;
            }
        }
        $company = strtoupper(trim((string) $this->option('company')));
        $chamber = strtoupper(trim((string) $this->option('chamber')));
        if ($company !== '' && !in_array($company, ['BKJB', 'MDMF', 'APB'], true)) {
            $this->error('Company tidak valid (BKJB / MDMF / APB).');
            return self::FAILURE;
        }
        if ($chamber !== '' && !in_array($chamber, array_keys(\App\Support\PurchasingV2\FundRequestV2PermissionCatalog::CHAMBERS), true)) {
            $this->error('Chamber tidak valid.');
            return self::FAILURE;
        }

        // Each aggregate is deliberately limited to the selected PT/chamber.
        $requests = DB::table('pur_v2_requests as r')
            ->where('r.mode', 'PENGAJUAN')->where('r.status', 'SUBMITTED');
        if ($company !== '') $requests->where('r.company_code', $company);
        if ($chamber !== '') $requests->where('r.source_chamber', $chamber);
        $pending = static fn ($sub) => $sub->selectRaw('1')
            ->from('pur_v2_approval_tasks as t')->whereColumn('t.request_id', 'r.id')
            ->where('t.step_code', 'EXECUTIVE')->where('t.status', 'PENDING');
        $total = (clone $requests)->count();
        $missing = (clone $requests)->whereNotExists($pending)->count();
        $this->info('PRv2 SUBMITTED: ' . $total);
        $this->line('Tanpa task EXECUTIVE/PENDING: ' . $missing . ' (diagnostik, TIDAK diperbaiki otomatis)');
        $this->line('Dengan minimal satu task pending: ' . ($total - $missing));

        $requestId = trim((string) $this->option('request'));
        if ($requestId !== '') {
            $document = FundRequestV2::query()->whereKey($requestId)->first();
            if (!$document) {
                $this->error('PR ID tidak ditemukan.');
                return self::FAILURE;
            }
            $taskCount = $document->approvalTasks()
                ->where('step_code', 'EXECUTIVE')->where('status', 'PENDING')->count();
            $this->line('Request: ' . $requestId);
            $this->line('Mode/status: ' . $document->mode . '/' . $document->status);
            $this->line('Scope: ' . $document->company_code . '/' . $document->source_chamber);
            $this->line('Jumlah task EXECUTIVE/PENDING: ' . $taskCount);
            if ($taskCount !== 1 && $document->status === 'SUBMITTED') {
                $this->warn('Task approval tidak tunggal. Periksa histori DB live; tidak ada mutasi.');
            }
        }

        $userId = trim((string) $this->option('user'));
        if ($userId === '') {
            $this->comment('Untuk periksa permission akun: tambahkan --user=ULID; opsional --request=ULID.');
            return self::SUCCESS;
        }
        $user = User::query()->whereKey($userId)->first();
        if (!$user) {
            $this->error('Akun tidak ditemukan.');
            return self::FAILURE;
        }
        $this->line('User aktif: ' . ((bool)$user->is_active ? 'YA' : 'TIDAK'));
        foreach (['executive','admin_override'] as $capability) {
            foreach (['view', 'process'] as $action) {
                $permission = 'purchasing_v2.approval.' . $capability . '.' . $action;
                $this->line('Spatie ' . $permission . ': ' . ($user->can($permission) ? 'YA' : 'TIDAK'));
            }
        }
        $assignment = DB::table('user_access_assignments as ua')
            ->join('access_roles as ar','ar.id','=','ua.access_role_id')
            ->leftJoin('access_levels as al','al.id','=','ua.access_level_id')
            ->where('ua.user_id',$user->getKey())
            ->first(['ar.code as role', 'al.code as level', 'ua.access_role_id', 'ua.access_level_id']);
        $this->line('Role Matrix: ' . (string) ($assignment?->role ?? '-') . '/' . (string) ($assignment?->level ?? '-'));
        // Show effective *matrix* rows independently of Spatie; this is the
        // most common reason two accounts with the same visible checkboxes
        // get different PRv2 approval results.
        if ($assignment && $assignment->access_role_id) {
            $levelId = (string) ($assignment->access_level_id ?? '');
            $effective = static function ($rows) use ($levelId) {
                $specific = $levelId === '' ? null : $rows->first(fn ($r) => (string) ($r->access_level_id ?? '') === $levelId);
                return $specific ?? $rows->first(fn ($r) => $r->access_level_id === null);
            };
            $portal = DB::table('access_portals')->where('code', 'pur-v2-fund-requests')
                ->where('is_active', true)->first(['id']);
            if ($portal) {
                $portalRows = DB::table('access_role_portal_permissions')
                    ->where('portal_id', $portal->id)->where('access_role_id', $assignment->access_role_id)
                    ->where(fn ($q) => $q->whereNull('access_level_id')
                        ->when($levelId !== '', fn ($inner) => $inner->orWhere('access_level_id', $levelId)))
                    ->get(['access_level_id','can_view']);
                $portalEffective = $effective($portalRows);
                $this->line('Matrix portal PRv2 view: ' . ($portalEffective && $portalEffective->can_view ? 'YA' : 'TIDAK'));
                $menus = DB::table('access_menus')->where('portal_id', $portal->id)
                    ->whereIn('code', ['pur-v2-approval-executive', 'pur-v2-approval-admin-override'])
                    ->get(['id','code']);
                foreach ($menus as $menu) {
                    $rows = DB::table('access_role_menu_permissions')
                        ->where('menu_id', $menu->id)->where('access_role_id', $assignment->access_role_id)
                        ->where(fn ($q) => $q->whereNull('access_level_id')
                            ->when($levelId !== '', fn ($inner) => $inner->orWhere('access_level_id', $levelId)))
                        ->get(['access_level_id','can_view','can_edit']);
                    $entry = $effective($rows);
                    $this->line('Matrix ' . $menu->code . ' view/process: '
                        . ($entry && $entry->can_view ? 'YA' : 'TIDAK') . '/'
                        . ($entry && $entry->can_edit ? 'YA' : 'TIDAK'));
                }
            } else {
                $this->warn('Portal Access Matrix PRv2 belum terdaftar/aktif.');
            }
        }
        $mappings = DB::table('v17_company_chamber_executives')->where('user_id', $user->getKey())
            ->where('is_active', true)->get(['company_code','chamber_code']);
        $this->line('Mapping Executive V17 aktif: ' . $mappings->map(fn ($m) => $m->company_code . '/' . $m->chamber_code)->implode(', '));
        try {
            $queue = $service->queue($user, $company ?: null, $chamber ?: null);
            $this->line('PR yang tampil di antrean: ' . count($queue['items']));
            $this->line('has_more: ' . (!empty($queue['has_more']) ? 'YA' : 'TIDAK'));
            $this->line('scan_truncated: ' . (!empty($queue['scan_truncated']) ? 'YA' : 'TIDAK'));
        } catch (Throwable $e) {
            $this->warn('Antrean gagal dievaluasi: ' . get_class($e) . ' — ' . $e->getMessage());
        }
        if ($requestId !== '') {
            try {
                $detail = $service->show($user, $requestId);
                $this->info('Akses detail + approval: DIIZINKAN');
                $this->line('Pending task detail: ' . (!empty($detail['pending_task']) ? 'ADA' : 'TIDAK ADA'));
            } catch (Throwable $e) {
                $this->warn('Akses detail + approval: DITOLAK (' . get_class($e) . ')');
            }
        }
        $this->comment('Audit ini hanya SELECT: tidak membuat task, grant, atau keputusan.');
        return self::SUCCESS;
    }
}
