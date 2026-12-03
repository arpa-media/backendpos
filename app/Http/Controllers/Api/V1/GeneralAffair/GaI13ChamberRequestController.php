<?php

namespace App\Http\Controllers\Api\V1\GeneralAffair;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Backoffice\V17NavigationContextResolver;
use App\Services\UserManagementService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * I13 bounded requester gateway. It NEVER exposes GA manager actions.
 * Source chamber, company and outlet are validated on every request.
 * Existing requester controllers still own validation, photos, ownership and state.
 */
final class GaI13ChamberRequestController extends Controller
{
    private const CHAMBERS = [
        'operational', 'human-resources', 'finance', 'general-affair',
        'purchasing-procurement', 'brand', 'executive',
    ];
    private const KINDS = ['ticketing', 'cctv'];

    public function __construct(
        private readonly V17NavigationContextResolver $navigation,
        private readonly UserManagementService $users,
        private readonly GeneralAffairTicketController $ticketing,
        private readonly GeneralAffairCctvRequestController $cctv,
    ) {}

    private function scope(Request $request, string $chamber, string $kind, string $action = 'view'): array
    {
        if (!in_array($chamber, self::CHAMBERS, true) || !in_array($kind, self::KINDS, true)) {
            throw new AuthorizationException('Konteks GA tidak valid.');
        }
        $user = $request->user();
        if (!$user || !(bool) $user->is_active) throw new AuthorizationException('Akun tidak aktif.');
        $token = strtolower((string) ($user->currentAccessToken()?->name ?? ''));
        if ($token === 'pos' || str_starts_with($token, 'pos:')) {
            throw new AuthorizationException('Hanya sesi Backoffice yang diizinkan.');
        }
        $company = strtoupper(trim((string) $request->query('company', '')));
        if (!in_array($company, ['BKJB', 'MDMF'], true)) throw new AuthorizationException('PT TKJ belum dipilih.');

        $context = $this->navigation->resolve($user);
        $group = collect($context['company_groups'] ?? [])->firstWhere('code', 'tkj');
        $permittedCompany = collect($context['companies'] ?? [])->firstWhere('code', $company);
        $permittedChamber = collect($context['chambers'] ?? [])->firstWhere('code', $chamber);
        if (empty($group['can_select']) || empty($permittedCompany['can_select']) || empty($permittedChamber['can_view'])) {
            throw new AuthorizationException('Konteks PT/Chamber tidak terotorisasi.');
        }

        $access = $this->users->currentSessionSnapshot($user)['access'] ?? [];
        $portal = collect($access['portals'] ?? [])->firstWhere('code', 'ga-report-request');
        $launcher = collect($access['menus'] ?? [])->firstWhere('code', 'ga-i13-'.$chamber.'-launcher');
        $menu = collect($access['menus'] ?? [])->firstWhere('code', 'ga-i13-'.$chamber.'-'.$kind);
        $field = match ($action) {
            'create' => 'can_create',
            'edit' => 'can_edit',
            default => 'can_view',
        };
        if (($portal['can_view'] ?? false) !== true || ($launcher['can_view'] ?? false) !== true
            || ($menu['can_view'] ?? false) !== true || ($menu[$field] ?? false) !== true) {
            throw new AuthorizationException('Access Matrix GA menolak tindakan pada Chamber ini.');
        }

        if (!Schema::hasTable('ga_i13_request_origins')) {
            throw new AuthorizationException('Migration GA I13 belum dijalankan.');
        }
        $outlets = array_values(array_unique(array_filter(array_map('strval',
            (array) ($context['company_scope']['outlet_ids_by_company'][$company] ?? [])
        ))));
        if (!$outlets) throw new AuthorizationException('Tidak ada outlet terotorisasi pada PT ini.');

        return [
            'company' => $company, 'chamber' => $chamber, 'kind' => $kind,
            'user_id' => (string) $user->getKey(), 'outlet_ids' => $outlets,
        ];
    }

    private function assertOutlet(Request $request, array $scope): string
    {
        $outlet = trim((string) $request->input('outlet_id', ''));
        if ($outlet === '' || !in_array($outlet, $scope['outlet_ids'], true)) {
            throw ValidationException::withMessages(['outlet_id' => ['Outlet tidak termasuk scope PT yang terotorisasi.']]);
        }
        return $outlet;
    }

    private function assertOwnOrigin(array $scope, string $id): object
    {
        $row = DB::table('ga_i13_request_origins')
            ->where('kind', $scope['kind'])->where('request_id', $id)
            ->where('created_by_user_id', $scope['user_id'])
            ->where('company_code', $scope['company'])
            ->where('chamber_code', $scope['chamber'])->first();
        if (!$row || !in_array((string) $row->outlet_id, $scope['outlet_ids'], true)) abort(404, 'Request tidak tersedia dalam konteks Chamber ini.');
        return $row;
    }

    private function withOrigin(Request $request, array $scope): void
    {
        $request->attributes->set('ga_i13_origin', $scope);
    }

    private function requesterController(array $scope): object
    {
        return $scope['kind'] === 'ticketing' ? app(GeneralAffairTicketChecklistV19I06Controller::class) : $this->cctv;
    }

    public function launcher(Request $request, string $chamber): JsonResponse
    {
        // Launcher permitted if any child menu is viewable; no implicit permission grant.
        $options = [];
        foreach (self::KINDS as $kind) {
            try {
                $scope = $this->scope($request, $chamber, $kind);
                $options[] = ['code' => $kind, 'label' => $kind === 'ticketing' ? 'Ticketing Request' : 'Request CCTV'];
            } catch (AuthorizationException $e) {
                // Caller may see one option but not the other.
            }
        }
        if (!$options) throw new AuthorizationException('Tidak ada jenis permintaan GA yang diizinkan di Chamber ini.');
        return ApiResponse::ok([
            'company_code' => $scope['company'], 'chamber_code' => $chamber,
            'options' => $options, 'scope_locked' => true,
        ]);
    }

    public function meta(Request $request, string $chamber, string $kind): JsonResponse
    {
        $scope = $this->scope($request, $chamber, $kind);
        $controller = $this->requesterController($scope);
        $result = $controller->requesterMeta($request)->getData(true);
        $payload = (array) ($result['data'] ?? []);
        $payload['outlets'] = array_values(array_filter((array) ($payload['outlets'] ?? []),
            fn ($row) => in_array((string) ($row['id'] ?? ''), $scope['outlet_ids'], true)));
        if (!in_array((string) ($payload['requester']['outlet_id'] ?? ''), $scope['outlet_ids'], true)) {
            $payload['requester']['outlet_id'] = (string) ($payload['outlets'][0]['id'] ?? '');
        }
        $payload['ga_i13_context'] = [
            'company_code' => $scope['company'], 'chamber_code' => $scope['chamber'], 'locked' => true,
        ];
        return ApiResponse::ok($payload);
    }

    public function index(Request $request, string $chamber, string $kind): JsonResponse
    {
        $scope = $this->scope($request, $chamber, $kind);
        $this->withOrigin($request, $scope);
        if (filled($request->query('outlet_id')) && !in_array((string) $request->query('outlet_id'), $scope['outlet_ids'], true)) {
            throw new AuthorizationException('Filter outlet di luar scope PT.');
        }
        return $this->requesterController($scope)->requesterIndex($request);
    }

    public function show(Request $request, string $chamber, string $kind, string $id): JsonResponse
    {
        $scope = $this->scope($request, $chamber, $kind);
        $this->assertOwnOrigin($scope, $id);
        return $this->requesterController($scope)->requesterShow($request, $id);
    }

    public function store(Request $request, string $chamber, string $kind): JsonResponse
    {
        $scope = $this->scope($request, $chamber, $kind, 'create');
        $outletId = $this->assertOutlet($request, $scope);
        if ($kind === 'ticketing') {
            $request->attributes->set('ga_i14_ticketing', true);
            $request->validate([
                'issue_photo_descriptions' => ['nullable', 'array', 'max:5'],
                'issue_photo_descriptions.*' => ['nullable', 'string', 'max:500'],
            ]);
            if ($request->exists('issue_photo_descriptions')
                && count((array) $request->input('issue_photo_descriptions', [])) !== count((array) $request->file('issue_photos', []))) {
                throw ValidationException::withMessages(['issue_photo_descriptions' => [
                    'Setiap foto harus mempunyai kolom keterangannya, meski boleh kosong.',
                ]]);
            }
        }
        return DB::transaction(function () use ($request, $scope, $outletId): JsonResponse {
            $response = $this->requesterController($scope)->requesterStore($request);
            $id = (string) data_get($response->getData(true), 'data.id', '');
            if ($id === '') throw new \RuntimeException('Request GA tidak mengembalikan ID transaksi.');
            if ($scope['kind'] === 'ticketing') {
                app(GaI14TicketMediaController::class)->persistInitialPhotoNotes(
                    $request, $id, (array) data_get($response->getData(true), 'data.issue_photos', [])
                );
            }
            DB::table('ga_i13_request_origins')->insert([
                'id' => (string) Str::ulid(),
                'kind' => $scope['kind'], 'request_id' => $id,
                'company_code' => $scope['company'], 'chamber_code' => $scope['chamber'],
                'outlet_id' => $outletId, 'created_by_user_id' => $scope['user_id'],
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return $response;
        });
    }

    public function update(Request $request, string $chamber, string $kind, string $id): JsonResponse
    {
        $scope = $this->scope($request, $chamber, $kind, 'edit');
        $origin = $this->assertOwnOrigin($scope, $id);
        if ($request->exists('outlet_id') && (string) $request->input('outlet_id') !== (string) $origin->outlet_id) {
            throw ValidationException::withMessages(['outlet_id' => ['Outlet request terkunci sesuai konteks awal.']]);
        }
        if ($kind === 'ticketing') $request->attributes->set('ga_i14_ticketing', true);
        return $this->requesterController($scope)->requesterUpdate($request, $id);
    }

    /** Shared by I14 media endpoints: same Matrix, PT, Chamber, outlet and requester ownership. */
    public function assertI14TicketScope(Request $request, string $chamber, string $id, bool $write = false, bool $allowPostCreateUpload = false): array
    {
        // Create-only permission may upload evidence for the first 30 minutes.
        $createOnly = false;
        try {
            $scope = $this->scope($request, $chamber, 'ticketing', $write ? 'edit' : 'view');
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            if (!$write || !$allowPostCreateUpload) throw $e;
            $scope = $this->scope($request, $chamber, 'ticketing', 'create');
            $createOnly = true;
        }
        $this->assertOwnOrigin($scope, $id);
        $ticket = \App\Models\GeneralAffair\Ticket::query()
            ->where('requester_user_id', $scope['user_id'])->find($id);
        if (!$ticket) abort(404, 'Ticket tidak ditemukan.');
        if ($write) {
            if ($createOnly && (!$ticket->created_at || $ticket->created_at->lt(now()->subMinutes(30)))) {
                throw new AuthorizationException('Batas upload dengan izin Create sudah berakhir; diperlukan izin Edit.');
            }
            $resume = app(\App\Services\GeneralAffair\TicketWorkflowService::class)->resumeStatus($ticket);
            $canWrite = (string) $ticket->status === 'PENINJAUAN'
                || ((string) $ticket->status === 'PENDING' && $resume === 'PENINJAUAN');
            if (!$canWrite) throw \Illuminate\Validation\ValidationException::withMessages([
                'ticket' => ['Dokumentasi pemohon hanya bisa diubah saat Peninjauan/Pending yang dapat diedit.'],
            ]);
        }
        return $scope;
    }

    public function attachments(Request $request, string $chamber, string $kind, string $id): JsonResponse
    {
        $scope = $this->scope($request, $chamber, $kind, 'edit');
        $this->assertOwnOrigin($scope, $id);
        return $scope['kind'] === 'ticketing'
            ? $this->ticketing->requesterUploadAttachment($request, $id)
            : $this->cctv->requesterUploadAttachment($request, $id);
    }
}
