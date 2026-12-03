<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\PurchasingV2\FundRequestV2;
use App\Domain\PurchasingV2\FundRequestV2V7I06QueueContract as QueueContract;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2MatrixAccessService;
use App\Services\PurchasingV2\FundRequestV2MonitorService;
use App\Services\PurchasingV2\FundRequestV2SotI09Context;
use App\Support\PurchasingV2\FundRequestV2GrPdf;
use App\Support\PurchasingV2\FundRequestV2PoPdf;
use App\Support\PurchasingV2\FundRequestV2PrPdf;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/** Read-only I09 launcher monitor; every decision stays in existing workflow services. */
final class FundRequestV2SotI09Controller extends Controller
{
    public function __construct(
        private readonly FundRequestV2MonitorService $monitor,
        private readonly FundRequestV2SotI09Context $context,
        private readonly FundRequestV2MatrixAccessService $matrix,
    ) {}

    public function index(Request $request, string $chamberSlug)
    {
        return $this->safe(function () use ($request, $chamberSlug) {
            $actor = $this->actor($request);
            $chamber = $this->context->chamber($actor, $chamberSlug);
            $reviews = $this->context->reviewCompanies($actor, $chamber);
            $filter = $this->filters($request);
            // Scope NEVER taken from the browser; source_chamber forced by server route.
            $filter['source_chamber'] = $chamber;
            $canReview = $reviews === null || count($reviews) > 0;
            if (!$canReview) $filter['mine_only'] = true;
            $data = $this->monitor->listing($actor, $filter, true, $reviews);
            $data['can_view_others'] = $canReview;
            $data['source_chamber'] = $chamber;
            return ApiResponse::ok($data);
        });
    }

    public function show(Request $request, string $chamberSlug, string $id)
    {
        return $this->safe(function () use ($request, $chamberSlug, $id) {
            [$actor, $doc] = $this->authorizedRecord($request, $chamberSlug, $id);
            $detail = $this->monitor->detail($actor, $id, true);
            $detail['documents'] = array_map(static function (array $link) use ($chamberSlug): array {
                $link['path'] = str_replace('/purchasing-v2/i17/monitor/records/',
                    '/purchasing-v2/sot-i09/'.$chamberSlug.'/records/', (string) $link['path']);
                return $link;
            }, $detail['documents']);
            $approval = $this->approvalI02($actor, $doc);
            $detail['approval_i02'] = $approval;
            $detail['actions'] = $this->actions($actor, $doc, $approval);
            return ApiResponse::ok($detail);
        });
    }

    public function document(Request $request, string $chamberSlug, string $id, string $type,
        FundRequestV2PrPdf $pr, FundRequestV2PoPdf $po, FundRequestV2GrPdf $gr)
    {
        return $this->safe(function () use ($request, $chamberSlug, $id, $type, $pr, $po, $gr) {
            [$actor] = $this->authorizedRecord($request, $chamberSlug, $id);
            $doc = $this->monitor->document($actor, $id, $type, true);
            $bytes = match ($type) {
                'pr' => $pr->render($doc), 'po' => $po->render($doc), 'gr' => $gr->render($doc),
                default => throw new DomainException('Jenis dokumen tidak valid.'),
            };
            return response($bytes, 200, [
                'Content-Type' => 'application/pdf',
                // ERP_RA_V1_I19A: PR/PO carry business number and PT.
                'Content-Disposition' => in_array($type, ['pr', 'po'], true)
                    ? 'inline; filename="' . \App\Support\PurchasingV2\FundRequestV2PdfName::forType($type, $doc) . '"'
                    : 'attachment; filename="purchasing-v2-gr-' . $id . '.pdf"',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ]);
        });
    }

    /** @return array{0:User,1:FundRequestV2} */
    private function authorizedRecord(Request $request, string $slug, string $id): array
    {
        $actor = $this->actor($request);
        $chamber = $this->context->chamber($actor, $slug);
        $review = $this->context->reviewCompanies($actor, $chamber);
        $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->context->assertRecord($actor, $chamber, $doc, $review);
        $this->matrix->assertCanView($doc, $actor);
        return [$actor, $doc];
    }

    /**
     * I02 read-only capability for the current record; never trusted by POST I06.
     * Avoid publishing sensitive account/mapping internals to the browser.
     * @return array{can_decide:bool,reason:string}
     */
    private function approvalI02(User $actor, FundRequestV2 $doc): array
    {
        $unavailable = static fn (string $reason): array => ['can_decide' => false, 'reason' => $reason];
        if (!in_array((string) $doc->mode, ['PENGAJUAN', 'REIMBURSE'], true)) return $unavailable('Bukan transaksi PRv2.');
        if ((string) $doc->status !== 'SUBMITTED') return $unavailable('Status PR tidak sedang menunggu persetujuan Executive.');
        $allowSelf = app(\App\Services\PurchasingV2\FundRequestV2V7I03DataScopeService::class)->isAdmin($actor)
            && (bool) config('erp_v11_i02.admin_self_approval_enabled', false);
        if ((string) $doc->requester_user_id === (string) $actor->getKey() && !$allowSelf) {
            return $unavailable('Pengaju tidak dapat menyetujui pengajuannya sendiri.');
        }
        if (((string) $doc->mode === 'PENGAJUAN' && config('purchasing_v2_i06.executive_decisions_enabled') !== true)
            || ((string) $doc->mode === 'REIMBURSE' && config('purchasing_v2_i16.enabled') !== true)) {
            return $unavailable('Fitur persetujuan Executive sedang nonaktif.');
        }
        try {
            // Exact same Matrix + Spatie, PT/chamber and separation-of-duties guard as I06 POST.
            $this->matrix->authorize($doc, 'EXECUTIVE_APPROVE', (string) $actor->getKey());
        } catch (AuthorizationException|DomainException) {
            return $unavailable('Akun belum memiliki akses persetujuan untuk PT/chamber ini.');
        }
        // Validate against I04 V7 + historical task formats; fail closed on
        // duplicate, wrong mapping, assigned_user_id mismatch or self-approval.
        $tasks = $doc->approvalTasks()->where('step_code',
            (string) $doc->mode === 'REIMBURSE' ? 'REIMBURSE_EXECUTIVE' : 'EXECUTIVE')
            ->where('status', 'PENDING')->limit(2)->get();
        if (QueueContract::pendingForActor($doc, $tasks, (string) $actor->getKey(), $allowSelf) === null) {
            return $unavailable('Task Executive tidak valid, duplikat, atau ditugaskan ke akun lain.');
        }
        return (string) $doc->mode === 'REIMBURSE'
            ? ['can_decide' => false, 'can_open_reimburse' => true,
                'reason' => 'Persetujuan Reimburse dilakukan di halaman Reimburse Executive.',
                'decision_path' => QueueContract::decisionPath($doc)]
            : ['can_decide' => true, 'reason' => '', 'decision_path' => QueueContract::decisionPath($doc)];
    }

    /** @param array{can_decide:bool,reason:string} $approval
     *  @return list<array<string,string>>
     */
    private function actions(User $actor, FundRequestV2 $doc, array $approval): array
    {
        $owner = (string) $doc->requester_user_id === (string) $actor->getKey();
        if ($owner && (string) $doc->mode === 'REIMBURSE') {
            return [['code' => 'OPEN_REIMBURSE', 'label' => 'Buka Reimburse']];
        }
        if ($owner && (string) $doc->mode === 'PENGAJUAN') {
            return [['code' => 'OPEN_OWN_REQUEST', 'label' => $doc->status === 'DRAFT' ? 'Lanjutkan Draft' : 'Lihat Pengajuan']];
        }
        if ($approval['can_decide'] || ($approval['can_open_reimburse'] ?? false)) {
            return (string) $doc->mode === 'REIMBURSE'
                ? [['code' => 'OPEN_REIMBURSE', 'label' => 'Buka Reimburse Executive']]
                : [['code' => 'OPEN_EXECUTIVE_QUEUE', 'label' => 'Buka Halaman Executive']];
        }
        return [];
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d',
            'page_size' => 'nullable|integer|between:1,40',
            'mine_only' => 'nullable|boolean',
            'company_code' => 'nullable|in:BKJB,MDMF,APB',
            'mode' => 'nullable|in:PENGAJUAN,REIMBURSE',
            'status' => 'nullable|string|max:48|regex:/^[A-Z_]+$/',
            'scope_type' => 'nullable|in:COMPANY,OUTLET',
            'outlet_id' => 'nullable|string|max:26|regex:/^[0-9A-HJKMNP-TV-Z]+$/',
            'search' => 'nullable|string|max:64|regex:/^[A-Za-z0-9_\-\/\.]+$/',
            'cursor' => 'nullable|string|max:2048',
        ]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        if (!$actor || !(bool) $actor->is_active) throw new AuthorizationException('Akun Backoffice tidak aktif.');
        $name = strtolower((string) ($actor->currentAccessToken()?->name ?? ''));
        if ($name === 'pos' || str_starts_with($name, 'pos:')) {
            throw new AuthorizationException('Token Android POS tidak diizinkan.');
        }
        return $actor;
    }

    private function safe(callable $fn)
    {
        try { return $fn(); }
        catch (DomainException $e) { return ApiResponse::error($e->getMessage(), 'PUR_V2_I09_VALIDATION', 422); }
    }
}
