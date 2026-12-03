<?php

namespace App\Http\Controllers\Api\V1\Spv;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Support\Finance\FinanceScopeResolver;
use App\Support\TransactionDate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ERP V5 I04: SPV adapter for the canonical Finance I18 petty-cash balance
 * request table. It NEVER approves, fulfils, changes cash balances or journals.
 * Finance I18 (approval) and I20 (fulfilment) remain the only decision paths.
 */
final class SpvPettyCashRequestV5I04Controller extends Controller
{
    private const TABLE = 'finance_petty_cash_balance_requests_i18';

    public function __construct(
        private readonly SpvI12Controller $spv,
        private readonly FinanceScopeResolver $financeScope,
    ) {}

    public function mine(Request $request)
    {
        // View-only accounts can still follow up their previously submitted requests.
        $scope = $this->spv->viewContext($request, 'petty-cash');
        $validated = $request->validate(['outlet_id' => ['required', 'string', 'max:40']]);
        $this->assertOutlet($scope, (string) $validated['outlet_id']);
        $this->assertRequestTable();

        $items = DB::table(self::TABLE)
            ->where('outlet_id', $scope['selected'])
            ->where('requested_by', (string) $request->user()->getAuthIdentifier())
            ->orderByDesc('created_at')
            ->limit(40)
            ->get(['id', 'business_date', 'amount', 'reason', 'status',
                'finance_note', 'reviewed_at', 'created_at', 'updated_at']);

        return ApiResponse::ok(['items' => $items]);
    }

    public function store(Request $request)
    {
        // SPV create requires BOTH portal+menu View AND explicit Create matrix grant.
        $scope = $this->spv->inputContext($request, 'petty-cash');
        $values = $request->validate([
            'outlet_id' => ['required', 'string', 'max:40'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:1000000000'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'request_key' => ['required', 'uuid'],
        ]);
        $outletId = $this->assertOutlet($scope, (string) $values['outlet_id']);
        $this->assertRequestTable();
        $actor = (string) $request->user()->getAuthIdentifier();
        $requestKey = (string) $values['request_key'];
        $today = TransactionDate::businessTodayDateString($scope['timezone']);

        $result = DB::transaction(function () use ($outletId, $actor, $requestKey, $today, $values) {
            // Same serialization strategy as Finance I18: one pending request per
            // requester/outlet and idempotency across repeated HTTP submissions.
            DB::table('outlets')->where('id', $outletId)->lockForUpdate()->first(['id']);
            $replay = DB::table(self::TABLE)->where('request_key', $requestKey)->first();
            if ($replay) {
                abort_unless((string) $replay->requested_by === $actor
                    && (string) $replay->outlet_id === $outletId,
                    409, 'Kunci permintaan sudah digunakan oleh pengajuan lain.');
                return $replay;
            }

            $pending = DB::table(self::TABLE)
                ->where('outlet_id', $outletId)
                ->where('requested_by', $actor)
                ->whereIn('status', ['PENDING', 'APPROVED'])
                ->lockForUpdate()->first(['id']);
            if ($pending) {
                throw ValidationException::withMessages([
                    'amount' => 'Masih ada Request Petty Cash yang menunggu review atau pencairan Finance di outlet ini.',
                ]);
            }

            $id = (string) Str::ulid();
            DB::table(self::TABLE)->insert([
                'id' => $id,
                'outlet_id' => $outletId,
                'company_code' => $this->financeScope->companyForOutlet($outletId),
                'business_date' => $today,
                'amount' => round((float) $values['amount'], 2),
                'reason' => trim((string) $values['reason']),
                'status' => 'PENDING',
                'requested_by' => $actor,
                'request_key' => $requestKey,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            return DB::table(self::TABLE)->where('id', $id)->first();
        }, 3);

        // The response is not an approval or a cash balance update.
        return ApiResponse::ok($result, 'Request Petty Cash dikirim ke Finance. Saldo belum berubah.', 201);
    }

    private function assertRequestTable(): void
    {
        abort_unless(Schema::hasTable(self::TABLE), 409,
            'Tabel Request Petty Cash belum tersedia. Jalankan migrasi Finance I18 terlebih dahulu.');
    }

    private function assertOutlet(array $scope, string $outletId): string
    {
        // The selected SPV outlet has already been server-authorized by I12.
        abort_unless($outletId !== '' && $outletId === (string) $scope['selected'],
            403, 'Request Petty Cash di luar outlet terotorisasi.');
        return $outletId;
    }
}
