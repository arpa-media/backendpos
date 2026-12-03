<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\User;
// ERP V7 I03: V17 navigation import retired from this PRv2 service.
use App\Support\PurchasingV2\FundRequestV2Contract;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only PRv2 launcher. Matrix admits; HR assignment limits PT/outlet data. */
final class FundRequestV2LauncherContextService
{
    private const SLUG_TO_CHAMBER = [
        'operasional' => 'OPERASIONAL',
        'human-resource' => 'HUMAN_RESOURCE',
        'finance' => 'FINANCE',
        'general-affair' => 'GENERAL_AFFAIR',
        'purchasing' => 'PURCHASING',
        'brand' => 'BRAND',
        'executive' => 'EXECUTIVE',
        'warehouse' => 'WAREHOUSE',
    ];

    public function __construct(
        private readonly FundRequestV2V7I03DataScopeService $v7Scope,
        private readonly FundRequestV2LauncherPermissionService $permissions,
        private readonly FundRequestV2I02OperationalOutletCatalog $i02Outlets,
    ) {}

    /** @return array<string,mixed> */
    public function resolve(User $actor, string $slug): array
    {
        if (!(bool) $actor->is_active || !isset(self::SLUG_TO_CHAMBER[$slug])) {
            throw new AuthorizationException('Akses Pengajuan Dana tidak tersedia.');
        }
        $chamber = self::SLUG_TO_CHAMBER[$slug];
        $grant = $this->permissions->capabilities($actor, $chamber);
        if (!$grant['can_view']) {
            throw new AuthorizationException('Akses menu Pengajuan Dana belum diberikan pada Access Matrix.');
        }

        // Company scope is data filtering, not a second, unrelated menu grant.
        // APB is Warehouse; the existing TKJ launcher must never expose APB.
        $scope = $this->v7Scope->scopeForActor($actor);
        $codes = array_values(array_intersect(
            $chamber === 'WAREHOUSE' ? ['APB'] : ['BKJB', 'MDMF'],
            (array) ($scope['company_codes'] ?? [])
        ));
        if ($codes && Schema::hasTable('finance_companies')) {
            $active = DB::table('finance_companies')->whereIn('code', $codes)
                ->where('is_active', true)->pluck('code')->all();
            $codes = array_values(array_intersect($codes, $active));
        } else {
            $codes = []; // No active company table -> no authorized data.
        }
        $outletsByCompany = $chamber === 'OPERASIONAL'
            ? $this->i02Outlets->forCompanies($codes, $grant['can_create'])
            : [];
        $companies = [];
        foreach ($codes as $code) {
            $company = [
                'code' => $code,
                'name' => 'PT ' . $code,
                'can_view' => true,
                'can_create' => $grant['can_create'],
                'outlets' => [],
            ];
            if ($chamber === 'OPERASIONAL') {
                $company['outlets'] = $outletsByCompany[$code] ?? [];
            }
            $companies[] = $company;
        }

        $employee = $actor->employee()->first(['nisj', 'full_name']);
        return [
            'contract_version' => 'pur-v2-i04',
            'feature_enabled' => false, // Remains compatible with existing launcher UI.
            'requester' => [
                'user_id' => (string) $actor->getKey(),
                'name' => (string) ($employee?->full_name ?: $actor->name ?: $actor->username ?: '-'),
                'nisj' => (string) ($employee?->nisj ?: $actor->nisj ?: '-'),
            ],
            'source_chamber' => $chamber,
            'filter_chamber' => $chamber === 'HUMAN_RESOURCE' ? 'OPERASIONAL' : $chamber,
            'approval_chamber' => $chamber,
            'company_locked' => $chamber === 'WAREHOUSE',
            'scope_locked' => $chamber !== 'OPERASIONAL',
            'companies' => $companies,
            'scope_empty' => count($companies) === 0,
            'scope_message' => count($companies) === 0
                ? 'Tidak ada PT aktif untuk Pengajuan Dana. Periksa status BKJB/MDMF dan izin Access Matrix.'
                : null,
            'modes' => FundRequestV2Contract::MODES,
        ];
    }

}
