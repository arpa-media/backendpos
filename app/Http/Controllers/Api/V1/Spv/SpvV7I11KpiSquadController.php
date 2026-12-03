<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Spv;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\HumanResource\HrKpiSquadService;
use App\Services\UserManagementService;
use App\Support\Spv\ErpV7I11KpiAccessPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * ERP V7 I11: SPV-only facade for the existing HR KPI engine.
 * No HR report endpoints are called by the SPV UI, and no master mutation / import
 * endpoints are exposed. Both menu authority and the chosen outlet are server-verified.
 */
final class SpvV7I11KpiSquadController extends Controller
{
    private const MENU = 'spv-i12-kpi-squad';

    public function __construct(
        private readonly SpvI12Controller $spv,
        private readonly UserManagementService $users,
        private readonly HrKpiSquadService $kpi,
    ) {}

    /** Shared boundary; use the same authenticated SPV context as /spv/i12. */
    private function boundary(Request $request): array
    {
        $scope = $this->spv->viewContext($request, 'kpi-squad');
        $snapshot = $this->users->currentSessionSnapshot($request->user());
        $menu = collect(data_get($snapshot, 'access.menus', []))->first(static fn ($row) =>
            ($row['portal_code'] ?? '') === 'spv' && ($row['code'] ?? '') === self::MENU
        );
        if (!$menu || empty($menu['can_view'])) {
            throw new AccessDeniedHttpException('Access Matrix SPV KPI Squad: View diperlukan.');
        }
        $user = $request->user();
        return [
            'scope' => $scope,
            'caps' => ErpV7I11KpiAccessPolicy::capabilities(
                (array) $menu,
                $user->can('hr.kpi.squad.lock'),
                $user->can('hr.kpi.squad.reopen'),
                $user->can('hr.kpi.squad.violation.create'),
            ),
        ];
    }

    private function selected(Request $request, array $boundary, ?string $payloadOutlet = null): string
    {
        $selected = (string) data_get($boundary, 'scope.selected', '');
        $allowed = array_column($boundary['scope']['outlets'] ?? [], 'id');
        if (!ErpV7I11KpiAccessPolicy::validSelectedOutlet($selected, $allowed)) {
            throw new AccessDeniedHttpException('Outlet SPV belum terotorisasi.');
        }
        if ($payloadOutlet !== null && $selected !== $payloadOutlet) {
            throw new AccessDeniedHttpException('Outlet payload tidak sesuai dengan scope SPV yang dipilih.');
        }
        return $selected;
    }

    private function allow(array $boundary, string $capability): void
    {
        if (empty($boundary['caps'][$capability])) {
            throw new AccessDeniedHttpException('Access Matrix/permission SPV tidak mengizinkan aksi '.$capability.'.');
        }
    }

    private function reviewInSelectedOutlet(string $reviewId, string $outletId): void
    {
        // Always constrain lookup to selected, server-verified outlet: no IDOR by ULID.
        if (!DB::table('HR_kpi_daily_reviews')->where('id', $reviewId)->where('outlet_id', $outletId)->exists()) {
            abort(404, 'Review KPI tidak ditemukan pada outlet ini.');
        }
    }

    private function periodFilters(Request $request): array
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'outlet_id' => ['required', 'string', 'max:26'],
            'include_draft' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:180'],
        ]);
        $days = CarbonImmutable::parse($data['from'])->diffInDays(CarbonImmutable::parse($data['to']));
        if ($days > 366) {
            throw ValidationException::withMessages(['to' => ['Rentang maksimal 366 hari.']]);
        }
        return $data;
    }

    public function context(Request $request)
    {
        $boundary = $this->boundary($request);
        $refs = $this->kpi->references($request);
        // Never reveal the HR-wide outlet list through SPV references.
        $refs['outlets'] = collect($boundary['scope']['outlets'] ?? [])->map(static fn ($row) => [
            'id' => (string) $row['id'], 'name' => (string) $row['name'],
        ])->values()->all();
        return ApiResponse::ok(['scope' => $boundary['scope'], 'capabilities' => $boundary['caps'], 'references' => $refs]);
    }

    public function daily(Request $request)
    {
        $data = $request->validate(['outlet_id' => ['required','string','max:26'], 'date' => ['required','date_format:Y-m-d']]);
        $b = $this->boundary($request);
        return ApiResponse::ok($this->kpi->daily($request, $this->selected($request, $b, $data['outlet_id']), $data['date']));
    }

    public function period(Request $request)
    {
        $data = $this->periodFilters($request);
        $b = $this->boundary($request);
        $id = $this->selected($request, $b, $data['outlet_id']);
        return ApiResponse::ok($this->kpi->period($request, $data['from'], $data['to'], $id, $request->boolean('include_draft'), trim((string)($data['search'] ?? '')) ?: null));
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'outlet_id' => ['required','string','max:26'], 'date' => ['required','date_format:Y-m-d'],
            'notes' => ['nullable','string','max:3000'],
            'entries' => ['required','array','min:1','max:1000'],
            'entries.*.employee_id' => ['required','string','max:26'],
            'entries.*.note' => ['nullable','string','max:1000'],
            'entries.*.scores' => ['nullable','array','max:30'],
            'entries.*.scores.*.criterion_code' => ['required','string','max:80'],
            'entries.*.scores.*.score' => ['required','numeric','min:0','max:1000'],
            'entries.*.scores.*.note' => ['nullable','string','max:500'],
        ]);
        $b = $this->boundary($request);
        $id = $this->selected($request, $b, $data['outlet_id']);
        $exists = DB::table('HR_kpi_daily_reviews')->where('outlet_id', $id)->whereDate('review_date', $data['date'])->exists();
        if (!ErpV7I11KpiAccessPolicy::canSave($b['caps'], $exists)) {
            throw new AccessDeniedHttpException('Aksi simpan draft tidak diizinkan Access Matrix.');
        }
        return ApiResponse::ok($this->kpi->saveDaily($request, $id, $data['date'], $data, $request->user()), 'Draft KPI SPV tersimpan.');
    }

    public function lock(Request $request, string $id)
    {
        $request->validate(['outlet_id' => ['required','string','max:26']]);
        $b = $this->boundary($request);
        $this->allow($b, 'lock');
        $this->reviewInSelectedOutlet($id, $this->selected($request, $b, (string)$request->query('outlet_id')));
        return ApiResponse::ok($this->kpi->lockDaily($request, $id, $request->user()), 'Daily KPI berhasil dikunci.');
    }

    public function reopen(Request $request, string $id)
    {
        $data = $request->validate(['outlet_id' => ['required','string','max:26'], 'reason' => ['required','string','min:5','max:2000']]);
        $b = $this->boundary($request);
        $this->allow($b, 'reopen');
        $this->reviewInSelectedOutlet($id, $this->selected($request, $b, $data['outlet_id']));
        return ApiResponse::ok($this->kpi->reopenDaily($request, $id, $data['reason'], $request->user()), 'Daily KPI dibuka kembali.');
    }

    public function violation(Request $request)
    {
        $data = $request->validate([
            'outlet_id' => ['required','string','max:26'], 'review_date' => ['required','date_format:Y-m-d'],
            'employee_id' => ['required','string','max:26'], 'criterion_code' => ['nullable','string','max:80'],
            'title' => ['required','string','max:200'], 'description' => ['nullable','string','max:4000'],
            'severity' => ['required', Rule::in(['low','medium','high','critical'])],
        ]);
        $b = $this->boundary($request);
        $this->allow($b, 'violation');
        $this->selected($request, $b, $data['outlet_id']);
        return ApiResponse::ok($this->kpi->reportViolation($request, $data, $request->user()), 'Draft pelanggaran dibuat.');
    }

    public function exportDaily(Request $request)
    {
        $data = $request->validate(['outlet_id' => ['required','string','max:26'], 'date' => ['required','date_format:Y-m-d']]);
        $b = $this->boundary($request);
        return $this->kpi->exportDaily($request, $this->selected($request, $b, $data['outlet_id']), $data['date']);
    }

    public function exportPeriod(Request $request)
    {
        $data = $this->periodFilters($request);
        $b = $this->boundary($request);
        return $this->kpi->exportPeriod($request, $data['from'], $data['to'], $this->selected($request, $b, $data['outlet_id']), $request->boolean('include_draft'));
    }
}
