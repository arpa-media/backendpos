<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\PurchasingV2\FundRequestV2V7I05ChamberApprovalGate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * ERP V8 I03 — read-only Executive approval entrypoint context.
 * The SAME backend V7 I05 gate used by the I06 queue determines allowed pairs.
 * Never infer grants from the browser's cached /auth/me snapshot or role label.
 * This API never changes permissions, tasks, requests, journals, or payments.
 */
final class ErpV8I03ExecutiveContextController extends Controller
{
    public function __invoke(Request $request, FundRequestV2V7I05ChamberApprovalGate $gate)
    {
        $actor = $request->user();
        if (!$actor || !(bool) $actor->is_active) {
            throw new AuthorizationException('Akun Backoffice tidak aktif.');
        }
        $tokenName = strtolower((string) ($actor->currentAccessToken()?->name ?? ''));
        if ($tokenName === 'pos' || str_starts_with($tokenName, 'pos:')) {
            throw new AuthorizationException('Token POS tidak dapat membaca konteks Executive.');
        }

        $viewPairs = $gate->candidatePairs($actor, false);
        $processPairs = $gate->candidatePairs($actor, true)
            ->mapWithKeys(static fn (object $pair): array => [
                (string) $pair->company_code . '/' . (string) $pair->chamber_code => true,
            ]);
        $pairs = $viewPairs->map(static function (object $pair) use ($processPairs): array {
            $company = (string) $pair->company_code;
            $chamber = (string) $pair->chamber_code;
            return [
                'company_code' => $company,
                'chamber_code' => $chamber,
                'can_view' => true,
                'can_process' => $processPairs->has($company . '/' . $chamber),
            ];
        })->unique(static fn (array $pair): string =>
            $pair['company_code'] . '/' . $pair['chamber_code'])
            ->values()->all();

        return ApiResponse::ok([
            // ERP V8 I03 HF01: show the authenticated API actor to diagnose
            // CLI-vs-browser token mismatches; only the actor can fetch this.
            'actor_id' => (string) $actor->getKey(),
            'pairs' => $pairs,
            'reimburse_enabled' => config('purchasing_v2_i16.enabled') === true,
        ], 'Executive approval scope — read only');
    }
}
