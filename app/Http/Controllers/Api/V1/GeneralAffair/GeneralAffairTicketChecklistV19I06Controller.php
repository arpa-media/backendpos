<?php

namespace App\Http\Controllers\Api\V1\GeneralAffair;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\GeneralAffair\Ticket;
use App\Services\GeneralAffair\GaTicketImpactV19I06Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Additive I06 adapter: routes override V10 I03/I04; neither controller is edited. */
class GeneralAffairTicketChecklistV19I06Controller extends Controller
{
    public function __construct(private readonly GaTicketImpactV19I06Service $impact)
    {
    }

    public function managerMeta(Request $request): JsonResponse
    {
        return $this->withContract(app(GeneralAffairTicketController::class)->managerMeta($request));
    }

    public function requesterMeta(Request $request): JsonResponse
    {
        return $this->withContract(app(GeneralAffairTicketController::class)->requesterMeta($request));
    }

    public function managerIndex(Request $request): JsonResponse
    {
        return $this->withClassifications(app(GeneralAffairTicketController::class)->managerIndex($request));
    }

    public function requesterIndex(Request $request): JsonResponse
    {
        return $this->withClassifications(app(GeneralAffairTicketController::class)->requesterIndex($request));
    }

    public function managerShow(Request $request, string $id): JsonResponse
    {
        return $this->withClassifications(app(GeneralAffairTicketWorkflowController::class)->managerShow($request, $id));
    }

    public function requesterShow(Request $request, string $id): JsonResponse
    {
        return $this->withClassifications(app(GeneralAffairTicketWorkflowController::class)->requesterShow($request, $id));
    }

    public function managerStore(Request $request): JsonResponse
    {
        $classification = $this->impact->classify($request, false);
        if ($classification) $request->merge(['impact_priority' => $classification['priority']]);

        return DB::transaction(function () use ($request, $classification): JsonResponse {
            $response = app(GeneralAffairTicketWorkflowController::class)->managerStore($request);
            if ($response->status() >= 400 || ! $classification) return $response;
            $id = (string) data_get($response->getData(true), 'data.id', '');
            $ticket = Ticket::query()->findOrFail($id);
            $this->impact->persist($ticket, $classification, $request->user());
            return $this->withClassifications($response);
        });
    }

    public function requesterStore(Request $request): JsonResponse
    {
        $classification = $this->impact->classify($request, true);
        if ($classification) $request->merge(['impact_priority' => $classification['priority']]);

        return DB::transaction(function () use ($request, $classification): JsonResponse {
            $response = app(GeneralAffairTicketController::class)->requesterStore($request);
            if ($response->status() >= 400 || ! $classification) return $response;
            $id = (string) data_get($response->getData(true), 'data.id', '');
            $ticket = Ticket::query()->findOrFail($id);
            $this->impact->persist($ticket, $classification, $request->user());
            return $this->withClassifications($response);
        });
    }

    public function managerUpdate(Request $request, string $id): JsonResponse
    {
        return DB::transaction(function () use ($request, $id): JsonResponse {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($id);
            $classification = $this->impact->classify($request, false, $ticket);
            $this->assertExistingAssetScope($request, $ticket, $classification);
            if ($classification) $request->merge(['impact_priority' => $classification['priority']]);
            else {
                // Old clients may still edit ticket details; once classified,
                // their impact_priority cannot silently overwrite server Q→P.
                $persisted = $this->impact->lookup((string) $ticket->id);
                if ($persisted) $request->merge(['impact_priority' => $persisted['priority']]);
            }

            $response = app(GeneralAffairTicketWorkflowController::class)->managerUpdate($request, $id);
            if ($response->status() >= 400) return $response;
            if ($classification) $this->impact->persist($ticket->fresh(), $classification, $request->user());
            return $this->withClassifications($response);
        });
    }

    public function requesterUpdate(Request $request, string $id): JsonResponse
    {
        return DB::transaction(function () use ($request, $id): JsonResponse {
            $ticket = Ticket::query()->where('requester_user_id', (string) $request->user()->id)
                ->lockForUpdate()->findOrFail($id);
            $classification = $this->impact->classify($request, true, $ticket);
            $this->assertExistingAssetScope($request, $ticket, $classification);
            if ($classification) $request->merge(['impact_priority' => $classification['priority']]);
            else {
                $persisted = $this->impact->lookup((string) $ticket->id);
                if ($persisted) $request->merge(['impact_priority' => $persisted['priority']]);
            }

            $response = app(GeneralAffairTicketWorkflowController::class)->requesterUpdate($request, $id);
            if ($response->status() >= 400) return $response;
            if ($classification) $this->impact->persist($ticket->fresh(), $classification, $request->user());
            return $this->withClassifications($response);
        });
    }

    public function availableAssets(Request $request): JsonResponse
    {
        $data = $request->validate(['outlet_id' => [
            'required', 'ulid', Rule::exists('outlets', 'id')->where(fn ($query) => $query->where('is_active', true)),
        ]]);
        return ApiResponse::ok($this->impact->assetsForOutlet((string) $data['outlet_id']));
    }

    private function assertExistingAssetScope(Request $request, Ticket $ticket, ?array $classification): void
    {
        if ($classification !== null || ! $request->filled('outlet_id')) return;
        if ((string) $ticket->outlet_id === (string) $request->input('outlet_id')) return;
        $previous = $this->impact->lookup((string) $ticket->id);
        if (! empty($previous['linked_asset_id'])) {
            throw ValidationException::withMessages(['outlet_id' => [
                'Ubah/hapus tautan kartu asset pada checklist sebelum memindahkan ticket ke outlet lain.',
            ]]);
        }
    }

    private function withContract(JsonResponse $response): JsonResponse
    {
        if ($response->status() >= 400) return $response;
        $payload = $response->getData(true);
        if (is_array($payload['data'] ?? null)) {
            $payload['data']['impact_contract'] = $this->impact->contract();
            // New forms offer P1–P4 only; legacy P5 tickets stay readable.
            $payload['data']['priorities'] = array_values(array_filter(
                (array) ($payload['data']['priorities'] ?? []),
                fn ($row) => ($row['code'] ?? '') !== 'P5',
            ));
        }
        return response()->json($payload, $response->status());
    }

    private function withClassifications(JsonResponse $response): JsonResponse
    {
        if ($response->status() >= 400) return $response;
        $payload = $response->getData(true);
        $data = $payload['data'] ?? null;
        if (! is_array($data)) return $response;

        if (is_array($data['items'] ?? null)) {
            $ids = array_values(array_filter(array_map(fn ($row) => (string) ($row['id'] ?? ''), $data['items'])));
            $lookups = $this->impact->lookupMany($ids);
            foreach ($data['items'] as &$row) {
                $row['impact_classification'] = $lookups[(string) ($row['id'] ?? '')] ?? null;
            }
            unset($row);
        } elseif (! empty($data['id'])) {
            $data['impact_classification'] = $this->impact->lookup((string) $data['id']);
        }
        $payload['data'] = $data;
        return response()->json($payload, $response->status());
    }
}
