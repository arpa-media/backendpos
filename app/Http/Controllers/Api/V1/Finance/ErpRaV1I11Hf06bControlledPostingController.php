<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpRaV1\ErpRaV1I11Hf06bControlledPostingService;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class ErpRaV1I11Hf06bControlledPostingController extends Controller
{
    public function __construct(private readonly ErpRaV1I11Hf06bControlledPostingService $posting) {}

    public function preview(Request $request, string $id): JsonResponse
    {
        $args = $request->validate(['company_code' => 'required|in:BKJB,MDMF']);
        return $this->respond(fn () => $this->posting->preview($request, $args['company_code'], $id));
    }

    public function sign(Request $request, string $id): JsonResponse
    {
        $args = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'evidence_sha256' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'controller_reference' => 'required|string|min:3|max:120',
            'confirm_cutoff_tax_coa' => 'required|accepted',
        ]);
        return $this->respond(fn () => $this->posting->sign($request, $args['company_code'],
            $id, $args['evidence_sha256'], $args['controller_reference']));
    }

    public function post(Request $request, string $id): JsonResponse
    {
        $args = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'evidence_sha256' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'confirm_atomic_post' => 'required|accepted',
        ]);
        return $this->respond(fn () => $this->posting->post($request, $args['company_code'],
            $id, $args['evidence_sha256']));
    }

    private function respond(callable $action): JsonResponse
    {
        try {
            return response()->json(['data' => $action()]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['review' => [$exception->getMessage()]]);
        }
    }
}
