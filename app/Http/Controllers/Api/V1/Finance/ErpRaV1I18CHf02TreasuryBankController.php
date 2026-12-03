<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpRaV1\I18CHf02TreasuryBankAuthority;
use App\Services\ErpRaV1\I18CHf02TreasuryBankMasterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ErpRaV1I18CHf02TreasuryBankController extends Controller
{
    public function __construct(
        private readonly I18CHf02TreasuryBankAuthority $rights,
        private readonly I18CHf02TreasuryBankMasterService $master,
    ) {}

    private function result(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])
            ->header('Cache-Control', 'private, no-store');
    }

    private function fields(Request $request, bool $create): array
    {
        $rules = [
            'company_code' => 'required|in:BKJB,MDMF',
            'name' => 'nullable|string|max:160',
            'bank_name' => 'required|string|max:120',
            'account_name' => 'required|string|max:160',
            'account_number' => 'nullable|string|max:30',
            'company_coa_id' => ['nullable', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'general_posting_account_id' => ['nullable', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
        ];
        if ($create) $rules['company_coa_id'][0] = 'required';
        return $request->validate($rules);
    }

    public function index(Request $request): JsonResponse
    {
        $this->rights->actor($request, 'view');
        $input = $request->validate(['company_code' => 'required|in:BKJB,MDMF']);
        return $this->result($this->master->catalog($input['company_code']));
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $this->rights->actor($request, 'create');
        return $this->result($this->master->create($this->fields($request, true), (string) $actor->getKey()));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $actor = $this->rights->actor($request, 'update');
        $input = $this->fields($request, false);
        return $this->result($this->master->update($input['company_code'], $id, $input,
            (string) $actor->getKey()));
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $actor = $this->rights->actor($request, 'delete');
        $input = $request->validate(['company_code' => 'required|in:BKJB,MDMF']);
        return $this->result($this->master->deactivate($input['company_code'], $id,
            (string) $actor->getKey()));
    }

    public function reactivate(Request $request, string $id): JsonResponse
    {
        $actor = $this->rights->actor($request, 'update');
        $input = $request->validate(['company_code' => 'required|in:BKJB,MDMF']);
        return $this->result($this->master->reactivate($input['company_code'], $id,
            (string) $actor->getKey()));
    }
}
