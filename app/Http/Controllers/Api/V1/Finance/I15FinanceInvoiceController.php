<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpRaV1\{I15FinanceInvoiceAuthority, I15FinanceInvoiceService};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class I15FinanceInvoiceController extends Controller
{
    public function __construct(
        private readonly I15FinanceInvoiceAuthority $rights,
        private readonly I15FinanceInvoiceService $invoices,
    ) {}

    private static function direction(string $direction): string
    {
        $code = strtoupper($direction);
        if (!in_array($code, ['INCOMING', 'OUTGOING'], true)) abort(404);
        return $code;
    }

    private function context(Request $r, string $direction, string $action,
        ?string $outlet = null): array
    {
        $company = strtoupper((string) $r->input('company_code', ''));
        if (!in_array($company, ['BKJB', 'MDMF'], true)) {
            throw ValidationException::withMessages(['company_code' => ['Pilih BKJB atau MDMF.']]);
        }
        $actor = $this->rights->actor($r, $direction, $action);
        $scope = $this->rights->scope($r, $company, $outlet);
        return [$company, (string) $actor->getKey(), $scope];
    }

    private function reply(callable $fn): JsonResponse
    {
        try { return response()->json(['data' => $fn()])->header('Cache-Control', 'no-store'); }
        catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['invoice' => [$e->getMessage()]]);
        }
    }

    public function options(Request $r, string $direction): JsonResponse
    {
        $d = self::direction($direction);
        $data = $r->validate(['company_code' => 'required|in:BKJB,MDMF',
            'outlet_id' => ['nullable', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D']]);
        return $this->reply(function () use ($r, $d, $data) {
            [$c, , $scope] = $this->context($r, $d, 'view', $data['outlet_id'] ?? null);
            return $this->invoices->options($c, $data['outlet_id'] ?? null, $d,
                $scope['outlet_ids'], $scope['corporate']);
        });
    }

    public function index(Request $r, string $direction): JsonResponse
    {
        $d = self::direction($direction);
        $data = $r->validate(['company_code' => 'required|in:BKJB,MDMF',
            'outlet_id' => ['nullable', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'search' => 'nullable|string|max:100', 'status' => 'nullable|in:DRAFT,ISSUED',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:10|max:50']);
        return $this->reply(function () use ($r, $d, $data) {
            [$c, , $scope] = $this->context($r, $d, 'view', $data['outlet_id'] ?? null);
            return $this->invoices->listing($c, $d, $data,
                $scope['outlet_ids'], $scope['corporate']);
        });
    }

    public function show(Request $r, string $direction, string $id): JsonResponse
    {
        $d = self::direction($direction);
        return $this->reply(function () use ($r, $d, $id) {
            [$company] = $this->context($r, $d, 'view');
            $doc = $this->invoices->detail($id, $company, $d);
            $this->rights->scope($r, $company, $doc['invoice']['outlet_id'], true);
            return $doc;
        });
    }

    private function saveData(Request $r): array
    {
        return $r->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'outlet_id' => ['nullable', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'invoice_number' => 'required|string|min:2|max:100',
            'counterparty_name' => 'required|string|max:180',
            'invoice_date' => 'required|date_format:Y-m-d', 'due_date' => 'required|date_format:Y-m-d',
            'notes' => 'nullable|string|max:2000',
            'discount_amount' => ['nullable', 'regex:/^\d{1,12}(?:\.\d{1,2})?$/D'],
            'tax_amount' => ['nullable', 'regex:/^\d{1,12}(?:\.\d{1,2})?$/D'],
            'withholding_amount' => ['nullable', 'regex:/^\d{1,12}(?:\.\d{1,2})?$/D'],
            'lines' => 'required|array|min:1|max:50',
            'lines.*.description' => 'required|string|max:220',
            'lines.*.quantity' => ['required', 'regex:/^\d{1,8}(?:\.\d{1,3})?$/D'],
            'lines.*.unit_price' => ['required', 'regex:/^\d{1,12}(?:\.\d{1,2})?$/D'],
        ]);
    }

    public function store(Request $r, string $direction): JsonResponse
    {
        $d = self::direction($direction);
        $data = $this->saveData($r);
        return $this->reply(function () use ($r, $d, $data) {
            [$c, $actor] = $this->context($r, $d, 'create', $data['outlet_id'] ?? null);
            $this->rights->scope($r, $c, $data['outlet_id'] ?? null, true);
            return $this->invoices->save($data, $d, $actor);
        });
    }

    public function update(Request $r, string $direction, string $id): JsonResponse
    {
        $d = self::direction($direction);
        $data = $this->saveData($r);
        return $this->reply(function () use ($r, $d, $id, $data) {
            [$c, $actor] = $this->context($r, $d, 'update', $data['outlet_id'] ?? null);
            $old = $this->invoices->detail($id, $c, $d);
            $this->rights->scope($r, $c, $old['invoice']['outlet_id'], true);
            $this->rights->scope($r, $c, $data['outlet_id'] ?? null, true);
            return $this->invoices->save($data, $d, $actor, $id);
        });
    }

    public function issue(Request $r, string $direction, string $id): JsonResponse
    {
        $d = self::direction($direction);
        $data = $r->validate(['company_code' => 'required|in:BKJB,MDMF',
            'ap_ar_coa_id' => 'required|ulid', 'base_coa_id' => 'required|ulid',
            'tax_coa_id' => 'nullable|ulid', 'withholding_coa_id' => 'nullable|ulid',
            'evidence_reference' => 'required|string|min:4|max:160',
            'recognition_evidence_verified' => 'required|accepted']);
        return $this->reply(function () use ($r, $d, $id, $data) {
            [$c, $actor] = $this->context($r, $d, 'issue');
            $old = $this->invoices->detail($id, $c, $d);
            $this->rights->scope($r, $c, $old['invoice']['outlet_id'], true);
            return $this->invoices->issue($id, $c, $d, $data, $actor);
        });
    }

    public function treasuryOptions(Request $r, string $direction, string $id): JsonResponse
    {
        $d = self::direction($direction);
        return $this->reply(function () use ($r, $d, $id) {
            [$c] = $this->context($r, $d, 'view');
            $old = $this->invoices->detail($id, $c, $d);
            $this->rights->scope($r, $c, $old['invoice']['outlet_id'], true);
            return ['items' => $this->invoices->eligibleTreasury($id, $c, $d)];
        });
    }

    public function settle(Request $r, string $direction, string $id): JsonResponse
    {
        $d = self::direction($direction);
        $data = $r->validate(['company_code' => 'required|in:BKJB,MDMF',
            'treasury_transaction_id' => 'required|ulid']);
        return $this->reply(function () use ($r, $d, $id, $data) {
            [$c, $actor] = $this->context($r, $d, 'settle');
            $old = $this->invoices->detail($id, $c, $d);
            $this->rights->scope($r, $c, $old['invoice']['outlet_id'], true);
            return $this->invoices->linkPayment($id, $c, $d,
                $data['treasury_transaction_id'], $actor);
        });
    }
}
