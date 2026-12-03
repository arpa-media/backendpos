<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpRaV1\ErpRaV1I20fControlledPostingService;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class ErpRaV1I20fAccountingController extends Controller
{
    public function __construct(private readonly ErpRaV1I20fControlledPostingService $engine) {}

    public function preflight(Request $r, string $id)
    {
        $d = $r->validate(['company_code' => ['required','in:BKJB,MDMF']]);
        return $this->safe(fn () => ApiResponse::ok($this->engine->preflight($r, $d['company_code'], $id)));
    }

    public function signoff(Request $r, string $id)
    {
        $d = $r->validate([
            'company_code' => ['required','in:BKJB,MDMF'],
            'evidence_sha256' => ['required','regex:/^[a-f0-9]{64}$/'],
            'uat_reference' => ['required','string','min:6','max:150'],
            'controller_reference' => ['required','string','min:6','max:150'],
        ]);
        return $this->safe(fn () => ApiResponse::ok($this->engine->signoff($r, $d['company_code'],
            $id, $d['evidence_sha256'], hash('sha256', 'ERP_RA_V1_I20F_UAT:'.$d['uat_reference']), $d['controller_reference'])));
    }

    public function post(Request $r, string $id)
    {
        $d = $r->validate([
            'company_code' => ['required','in:BKJB,MDMF'],
            'evidence_sha256' => ['required','regex:/^[a-f0-9]{64}$/'],
        ]);
        return $this->safe(fn () => ApiResponse::ok($this->engine->post($r, $d['company_code'],
            $id, $d['evidence_sha256'])));
    }

    public function reverse(Request $r, string $id)
    {
        $d = $r->validate([
            'company_code' => ['required','in:BKJB,MDMF'],
            'reason' => ['required','string','min:10','max:2000'],
        ]);
        return $this->safe(fn () => ApiResponse::ok($this->engine->reverse($r,
            $d['company_code'], $id, $d['reason'])));
    }

    private function safe(callable $f)
    {
        try { return $f(); }
        catch (InvalidArgumentException $e) { return ApiResponse::error($e->getMessage(), 'ERP_RA_I20F_BLOCKED', 422); }
    }
}
