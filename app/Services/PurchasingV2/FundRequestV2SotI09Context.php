<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Isolated I09 authorization: chamber is inferred ONLY from server route slug. */
final class FundRequestV2SotI09Context
{
    public function __construct(private readonly FundRequestV2LauncherPermissionService $permissions) {}

    public function chamber(User $actor, string $slug): string
    {
        foreach (Catalog::CHAMBERS as $code => $item) {
            if ((string) $item['slug'] !== $slug) continue;
            // Existing Access Matrix is authoritative. This does not auto-grant any user.
            // ERP_V5_I01_CHAMBER_MONITOR_SCOPE: a scoped Executive reviewer may open this
            // chamber without acquiring requester CREATE/VIEW permission.
            // Record access remains in MatrixAccessService per PR.
            if (!$this->permissions->capabilities($actor, $code)['can_view']
                && !(new FundRequestV2V5I01ExecutiveScopeService())->canEnterReview($actor, $code)) {
                throw new AuthorizationException('Chamber Pengajuan Dana tidak diizinkan.');
            }
            return $code;
        }
        throw new AuthorizationException('Chamber Pengajuan Dana tidak valid.');
    }

    /**
     * @return list<string>|null  null = ADMIN DEFAULT with view grant, [] = requester only.
     * Executive needs an assigned PT + matching Access Matrix level + Spatie View.
     */
    public function reviewCompanies(User $actor, string $chamber): ?array
    {
        return (new FundRequestV2V5I01ExecutiveScopeService())->reviewCompanies($actor, $chamber);
    }

    public function assertRecord(User $actor, string $chamber, FundRequestV2 $doc, ?array $reviewCompanies): void
    {
        if ((string) $doc->source_chamber !== $chamber) {
            throw new AuthorizationException('Dokumen bukan dari chamber ini.');
        }
        if ((string) $doc->requester_user_id === (string) $actor->getKey()) return;
        if ($reviewCompanies !== null && !in_array((string) $doc->company_code, $reviewCompanies, true)) {
            throw new AuthorizationException('Dokumen tidak diizinkan untuk ditinjau pada chamber ini.');
        }
        // FundRequestV2MonitorService::detail/document still applies matrix
        // per-document, company/outlet scope and membership checks.
    }
}
