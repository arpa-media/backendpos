<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2GaContract as Ga;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Requester identity remains unchanged. The GA executor is explicitly delegated after GA review. */
final class FundRequestV2GaDelegationGuard
{
    public function __construct(private readonly FundRequestV2MatrixAccessService $matrix) {}

    public function isAssignedExecutor(FundRequestV2 $doc, string $actorId): bool
    {
        if (!Ga::eligible((string)$doc->mode,(string)$doc->category_code)
            || config('purchasing_v2_i15.ga_enabled')!==true
            || config('purchasing_v2_i15.ga_delegated_realization_enabled')!==true) return false;
        return DB::table('pur_v2_ga_reviews')->where('request_id',(string)$doc->getKey())
            ->where('company_code',(string)$doc->company_code)
            ->where('category_code',(string)$doc->category_code)
            ->where('ga_executor_user_id',$actorId)->whereIn('status',['SUBMITTED','CONFIRMED'])
            ->whereNotNull('submit_event_id')->exists();
    }

    public function canExecute(FundRequestV2 $doc,User $actor,string $action='REALIZATION_SUBMIT'): bool
    {
        try { $this->assertExecutor($doc,$actor,$action); return true; }
        catch (AuthorizationException|\DomainException) { return false; }
    }

    public function assertExecutor(FundRequestV2 $doc,User $actor,string $action='REALIZATION_SUBMIT'):void
    {
        if (!$actor->is_active || !$this->isAssignedExecutor($doc,(string)$actor->getKey())) {
            throw new AuthorizationException('Hanya executor GA yang ditunjuk dan telah disetujui dapat bertindak.');
        }
        $this->matrix->assertCanView($doc,$actor);
        $this->matrix->authorize($doc,$action,(string)$actor->getKey());
    }
}
