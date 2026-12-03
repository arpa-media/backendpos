<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Backoffice\V17NavigationContextResolver;
use App\Support\Auth\UserAuthContextResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Safe investigation on the user's CURRENT database; this command never repairs mappings. */
final class ErpBoS06Hf01ScopeAuditCommand extends Command
{
    protected $signature = 'erp-bo:s06-hf01-scope-audit {--user= : User ID or NISJ} {--json : Machine-readable output}';
    protected $description = 'Read-only Housemade SPV HR-assignment versus active APB mapping audit';

    public function handle(UserAuthContextResolver $resolver, V17NavigationContextResolver $navigation): int
    {
        $lookup = trim((string) $this->option('user'));
        if ($lookup === '') {
            $this->error('Wajib --user=NISJ atau --user=ULID. Tidak ada data berubah.');
            return self::FAILURE;
        }
        $user = User::query()->where('id', $lookup)->orWhere('nisj', $lookup)->first();
        if (! $user) {
            $this->error('User tidak ditemukan. Tidak ada data berubah.');
            return self::FAILURE;
        }
        $required = ['assignments', 'outlets', 'finance_companies', 'finance_outlet_company_mappings'];
        $missing = array_values(array_filter($required, fn ($name) => ! Schema::hasTable($name)));
        if ($missing !== []) {
            return $this->printResult([
                'status' => 'MISSING_TABLES_SAFE_STOP', 'missing_tables' => $missing,
                'user_id' => (string) $user->id,
            ]);
        }

        $actor = $resolver->resolve($user);
        $outletId = (string) ($actor['resolved_outlet_id'] ?? '');
        $employeeId = (string) ($user->employee?->id ?? '');
        $today = today('Asia/Jakarta')->toDateString();
        $assignment = $outletId === '' || $employeeId === '' ? null : DB::table('assignments')
            ->where('employee_id', $employeeId)->where('outlet_id', $outletId)
            ->where(fn ($q) => $q->whereNull('start_date')->orWhereDate('start_date', '<=', $today))
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $today))
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['inactive', 'cancelled']))
            ->first(['id', 'outlet_id', 'status', 'start_date', 'end_date']);
        $outlet = $outletId === '' ? null : DB::table('outlets')->where('id', $outletId)
            ->first(['id', 'code', 'name', 'type', 'is_active']);
        $mapping = $outletId === '' ? null : DB::table('finance_outlet_company_mappings')
            ->where('outlet_id', $outletId)->first([
                'company_code', 'is_active', 'effective_from', 'effective_to',
            ]);
        $companyActive = $mapping ? DB::table('finance_companies')
            ->where('code', (string) $mapping->company_code)->where('is_active', true)->exists() : false;
        $mappingCurrent = $mapping && (bool) $mapping->is_active && $companyActive
            && (! $mapping->effective_from || (string) $mapping->effective_from <= $today)
            && (! $mapping->effective_to || (string) $mapping->effective_to >= $today);
        $resolved = $navigation->resolveAssignedCompanyScope($user);
        $navApbIds = array_map('strval', (array) ($resolved['outlet_ids_by_company']['APB'] ?? []));
        $assigned = ! empty($actor['has_assignment']) && ($actor['auth_source'] ?? '') === 'hr' && $assignment !== null;
        $typeAllowed = $outlet && ($outlet->type === null
            || in_array(strtolower((string) $outlet->type), ['outlet', 'warehouse'], true));
        $isApb = $assigned && $mappingCurrent && strtoupper((string) $mapping->company_code) === 'APB'
            && (bool) ($outlet->is_active ?? false) && $typeAllowed;
        $reason = match (true) {
    ! $assigned => 'NO_ACTIVE_HR_ASSIGNMENT',
    ! $outlet || ! (bool) $outlet->is_active => 'OUTLET_INACTIVE_OR_MISSING',
    ! $typeAllowed => 'OUTLET_TYPE_NOT_HOUSEMADE_SPV',
    ! $mapping => 'NO_FINANCE_OUTLET_PT_MAPPING',
    ! $mappingCurrent => 'PT_MAPPING_NOT_ACTIVE_OR_OUTSIDE_DATE',
    strtoupper((string) $mapping->company_code) !== 'APB' => 'OUTLET_MAPPED_TO_OTHER_PT',
    default => 'APB_OUTLET_MAPPING_VALID',
};

        return $this->printResult([
            'status' => $isApb ? 'APB_SCOPE_ELIGIBLE_SUBJECT_TO_HTTP_MATRIX' : 'BLOCKED_REVIEW_CONFIG',
            'reason' => $reason, 'user_id' => (string) $user->id, 'nisj' => (string) ($user->nisj ?? ''),
            'assignment' => ['auth_source' => $actor['auth_source'] ?? null,
                'resolved_outlet_id' => $outletId ?: null,
                'hr_assignment_active' => $assigned,
                'assignment_id' => $assignment?->id,
            ],
            'outlet' => $outlet ? ['id' => $outlet->id, 'code' => $outlet->code,
                'name' => $outlet->name, 'type' => $outlet->type, 'is_active' => (bool) $outlet->is_active] : null,
            'finance_mapping' => $mapping ? ['company_code' => $mapping->company_code,
                'is_active' => (bool) $mapping->is_active,
                'company_active' => $companyActive,
                'effective_from' => $mapping->effective_from,
                'effective_to' => $mapping->effective_to,
                'effective_today' => (bool) $mappingCurrent] : null,
            'navigation_assignment_scope' => [
                'source' => $resolved['source'] ?? null,
                'company_codes' => $resolved['company_codes'] ?? [],
                'apb_outlet_ids' => $navApbIds,
                'apb_outlet_in_navigation' => in_array($outletId, $navApbIds, true),
            ],
            'next' => $isApb
                ? 'Uji halaman Housemade SPV dengan akun dan izin Matrix aktual.'
                : 'Review penugasan HR atau Finance → Mapping PT Outlet; tidak ada auto-mapping/auto-grant.',
        ]);
    }

    private function printResult(array $result): int
    {
        $result = [
            'contract' => 'ERP-BO-SIMPLIFY-S06-HF01',
            'mode' => 'READ_ONLY_APB_SCOPE_DIAGNOSIS',
            'database_writes' => 0,
            'permission_grants' => 0,
            'http_sanctum_verified' => false,
            ...$result,
        ];
        $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->line($json ?: '{}');
        return self::SUCCESS;
    }
}
