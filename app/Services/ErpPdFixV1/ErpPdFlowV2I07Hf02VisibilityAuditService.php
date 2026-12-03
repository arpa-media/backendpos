<?php

declare(strict_types=1);

namespace App\Services\ErpPdFixV1;

use App\Models\User;
use App\Support\Auth\UserAuthContextResolver;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * Exact-request, read-only explanation for a PRv2 PO omitted by I25/I07.
 * This CLI never widens a user's HTTP scope and never posts GP/GL.
 */
final class ErpPdFlowV2I07Hf02VisibilityAuditService
{
    public const CONTRACT = 'ERP-PD-FLOW-V2-I07-HF02';

    private const REQUIRED = [
        'pur_v2_requests' => ['id', 'request_number', 'company_code', 'outlet_id', 'mode', 'status'],
        'pur_v2_purchase_orders' => ['id', 'request_id', 'company_code', 'status', 'currency', 'issued_at'],
        'pur_v2_ap_liabilities' => ['id', 'request_id'],
        'finance_v11_i14_events' => ['id', 'request_id', 'stage'],
        'finance_outlet_company_mappings' => ['outlet_id', 'company_code', 'is_active', 'effective_from', 'effective_to'],
        'outlets' => ['id', 'type'],
    ];

    public function audit(string $company, string $requestId, ?string $username = null): array
    {
        $company = strtoupper(trim($company));
        $requestId = trim($requestId);
        $username = $username === null ? null : trim($username);
        if (!in_array($company, ['BKJB', 'MDMF', 'APB'], true)) {
            throw new InvalidArgumentException('PT wajib BKJB, MDMF atau APB.');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{3,64}$/D', $requestId)) {
            throw new InvalidArgumentException('Request wajib ULID atau nomor PRv2 exact.');
        }
        if ($username !== null && ($username === '' || strlen($username) > 64)) {
            throw new InvalidArgumentException('Username tidak valid.');
        }

        $schemaGaps = [];
        foreach (self::REQUIRED as $table => $columns) {
            if (!Schema::hasTable($table)) {
                $schemaGaps[] = $table;
                continue;
            }
            foreach ($columns as $column) {
                if (!Schema::hasColumn($table, $column)) $schemaGaps[] = $table.'.'.$column;
            }
        }
        if ($schemaGaps !== []) {
            return $this->base($company, $requestId) + [
                'status' => 'SCHEMA_BLOCKED', 'schema_gaps' => $schemaGaps,
                'next_step' => 'Periksa migrasi PRv2/I14/I25; tidak ada aksi database dari audit.',
            ];
        }

        $requests = DB::table('pur_v2_requests')
            ->where('company_code', $company)
            ->where(static function ($q) use ($requestId): void {
                $q->where('id', $requestId)->orWhere('request_number', $requestId);
            })
            ->limit(2)->get(['id','request_number','company_code','outlet_id','mode','status']);
        if ($requests->count() !== 1) {
            return $this->base($company, $requestId) + [
                'status' => $requests->isEmpty() ? 'REQUEST_NOT_FOUND_IN_SELECTED_PT' : 'AMBIGUOUS_REQUEST',
                'request_count' => $requests->count(),
                'next_step' => 'Pastikan PT dan ULID/nomor PR lengkap. Tidak melakukan pencarian lintas PT.',
            ];
        }

        $r = $requests->first();
        $orders = DB::table('pur_v2_purchase_orders')->where('request_id', (string) $r->id)
            ->where('company_code', $company)->limit(3)
            ->get(['id','request_id','company_code','status','currency','issued_at']);
        $po = $orders->first();

        $isCorporate = $r->outlet_id === null || trim((string) $r->outlet_id) === '';
        $mappingValid = $isCorporate ? null : DB::table('finance_outlet_company_mappings')
            ->where('outlet_id', (string) $r->outlet_id)
            ->where('company_code', $company)->where('is_active', true)
            ->where(static function ($q): void {
                $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', now('Asia/Jakarta')->toDateString());
            })
            ->where(static function ($q): void {
                $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', now('Asia/Jakarta')->toDateString());
            })->exists();

        $gates = [
            'request_mode_pengajuan' => strtoupper((string) $r->mode) === 'PENGAJUAN',
            'po_exists_unique' => $orders->count() === 1,
            'po_status_issued_or_released' => $po !== null && in_array(strtoupper((string) $po->status), ['ISSUED','RELEASED'], true),
            'po_currency_idr' => $po !== null && strtoupper((string) $po->currency) === 'IDR',
            'outlet_pt_mapping_active' => $mappingValid ?? true,
        ];
        $sourceEligible = !in_array(false, $gates, true);

        $userProbe = ['status' => 'NOT_REQUESTED', 'note' => 'Gunakan --username=AKUN_LOGIN untuk memeriksa gate outlet akun yang dipakai pada browser.'];
        $scopeEligible = null;
        if ($username !== null) {
            $userProbe = $this->userScope($username, $company, $isCorporate, $r->outlet_id, $mappingValid);
            $scopeEligible = $userProbe['i25_outlet_scope_eligible'] ?? false;
        }

        $findings = [];
        foreach ($gates as $name => $passed) if (!$passed) $findings[] = 'I25_FILTER_EXCLUDES_'.strtoupper($name);
        if ($scopeEligible === false) $findings[] = 'I25_OUTLET_SCOPE_EXCLUDES_REQUEST';
        if ($username === null) $findings[] = 'USER_SCOPE_NOT_TESTED';
        $status = !$sourceEligible ? 'SOURCE_FILTER_BLOCKED'
            : ($scopeEligible === false ? 'OUTLET_SCOPE_BLOCKED'
                : ($scopeEligible === true ? 'SOURCE_AND_SCOPE_ELIGIBLE_HTTP_PENDING' : 'SOURCE_READY_USER_SCOPE_PENDING'));

        return $this->base($company, $requestId) + [
            'status' => $status,
            'request' => [
                'request_id' => (string) $r->id,
                'request_number' => (string) $r->request_number,
                'mode' => (string) $r->mode,
                'request_status' => (string) $r->status,
                'scope_type' => $isCorporate ? 'CORPORATE_OUTLET_NULL' : 'OUTLET_SCOPED',
            ],
            'po' => [
                'matched_count' => $orders->count(),
                'status' => $po ? (string) $po->status : 'NOT_FOUND',
                'currency' => $po ? (string) ($po->currency ?? '') : null,
                'issued_at_present' => $po !== null && $po->issued_at !== null,
            ],
            'i25_filter_gates' => $gates,
            'i25_source_eligible' => $sourceEligible,
            'user_scope_probe' => $userProbe,
            'findings' => $findings,
            'next_step' => $sourceEligible
                ? 'Jika scope eligible tetapi UI kosong, cek Network GET I07 status HTTP/response items (jangan kirim token). Jika scope blocked, periksa assignment/Access Matrix, jangan bypass filter.'
                : 'Perbaiki ketidaksesuaian mode/status/currency/mapping pada sumber dengan prosedur terotorisasi; audit ini tidak mengubah data.',
        ];
    }

    private function userScope(string $username, string $company, bool $isCorporate, mixed $outletId, ?bool $mappingValid): array
    {
        if (!Schema::hasTable('users') || !Schema::hasColumn('users', 'username')) {
            return ['status' => 'USER_SCHEMA_UNAVAILABLE', 'i25_outlet_scope_eligible' => false];
        }
        $user = User::query()->where('username', $username)->first();
        if (!$user) return ['status' => 'USER_NOT_FOUND', 'i25_outlet_scope_eligible' => false];

        $context = app(UserAuthContextResolver::class)->resolve($user);
        $request = Request::create('/api/v1/finance/erp-pd-v2-i07/purchasing', 'GET');
        $request->setUserResolver(static fn () => $user);
        $request->attributes->set('outlet_scope_can_adjust', (bool) ($context['can_adjust_scope'] ?? false));
        $request->attributes->set('outlet_scope_locked', (bool) ($context['scope_locked'] ?? false));
        $request->attributes->set('outlet_scope_mode', (string) ($context['scope_mode'] ?? 'NONE'));
        $scopeId = app(UserAuthContextResolver::class)->resolveRequestedScopeOutletId($user, null);
        $request->attributes->set('outlet_scope_id', $scopeId);

        $corporateAllowed = (bool) $request->attributes->get('outlet_scope_can_adjust', false)
            && !OutletScope::isLocked($request);
        $scope = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        $outlets = array_values(array_unique(array_filter(array_map('strval', $scope['outlet_ids'] ?? []))));
        if (!$corporateAllowed && trim((string) ($user->outlet_id ?? '')) === '' && !OutletScope::id($request)) {
            $outlets = [];
        }
        $eligible = $isCorporate ? $corporateAllowed
            : (in_array((string) $outletId, $outlets, true) && $mappingValid === true);

        $spatie = 'NOT_TESTED';
        try {
            $spatie = $user->can('finance.purchasing_posting.view') ? 'YES' : 'NO';
        } catch (Throwable) {
            $spatie = 'UNKNOWN_PERMISSION_RESOLVER';
        }

        return [
            'status' => 'SIMULATED_NO_HTTP',
            'account_active' => (bool) ($user->is_active ?? false),
            'scope_classification' => (string) ($context['classification'] ?? 'unassigned'),
            'scope_mode' => (string) ($context['scope_mode'] ?? 'NONE'),
            'scope_locked' => (bool) ($context['scope_locked'] ?? false),
            'can_adjust_scope' => (bool) ($context['can_adjust_scope'] ?? false),
            'corporate_allowed_by_i25' => $corporateAllowed,
            'effective_outlet_count' => count($outlets),
            'i25_outlet_scope_eligible' => (bool) ($user->is_active ?? false) && $eligible,
            'spatie_permission_check' => $spatie,
            'snapshot_permission_http_verified' => false,
            'company_code' => $company,
            'note' => 'Simulasi tanpa header X-Outlet-Id; HTTP Sanctum/Access Matrix harus dites terpisah pada akun login yang sama.',
        ];
    }

    private function base(string $company, string $requestId): array
    {
        return [
            'contract' => self::CONTRACT,
            'mode' => 'READ_ONLY',
            'company_code' => $company,
            'exact_request' => $requestId,
            'is_database_wide' => false,
            'database_writes' => 0,
            'gp_drafts_created' => 0,
            'runtime_http_verified' => false,
        ];
    }
}
