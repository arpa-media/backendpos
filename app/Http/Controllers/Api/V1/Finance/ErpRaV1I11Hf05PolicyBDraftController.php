<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpRaV1\ErpRaV1I11Hf05PolicyBDraftService;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Validation\ValidationException;

final class ErpRaV1I11Hf05PolicyBDraftController extends Controller
{
    public function __construct(private readonly ErpRaV1I11Hf05PolicyBDraftService $drafts) {}

    public function queue(Request $request): JsonResponse
    {
        $d = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'exact' => ['nullable', 'string', 'max:100'],
        ]);
        return response()->json(['data' => $this->drafts->queue($request, $d['company_code'], $d['exact'] ?? null)]);
    }

    public function preview(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['company_code' => 'required|in:BKJB,MDMF']);
        return response()->json(['data' => $this->drafts->preview($request, $d['company_code'], $id)]);
    }

    public function stage(Request $request, string $id): JsonResponse
    {
        $d = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'fingerprint' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'confirm_evidence' => 'required|accepted',
            'confirm_no_double_post' => 'required|accepted',
        ]);
        if (!$d['confirm_evidence'] || !$d['confirm_no_double_post']) {
            throw ValidationException::withMessages(['confirmation' => ['Verifikasi bukti dan jurnal existing wajib.']]);
        }
        return response()->json(['data' => $this->drafts->stage($request, $d['company_code'], $id, $d['fingerprint'])]);
    }
}
