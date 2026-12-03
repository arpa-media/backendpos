<?php

declare(strict_types=1);
namespace App\Http\Controllers\Api\V1\Cogs\V10;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Cogs\V10\I14HppValueGate;
use App\Services\Cogs\V10\I14HppValueReadService;
use App\Services\Cogs\V10\I14PostingPreparationService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class I14HppValueController extends Controller
{
    private const ID=['required','string','size:26','regex:/^[0-9A-HJKMNP-TV-Z]{26}$/Di'];
    private const FP=['required','string','regex:/^[a-f0-9]{64}$/D'];
    public function __construct(
        private readonly I14HppValueGate $gate,
        private readonly I14HppValueReadService $read,
        private readonly I14PostingPreparationService $preparations,
    ) {}
    private function ready(): ?JsonResponse
    {
        try { $this->read->assertReady(); }
        catch (RuntimeException $e) { return ApiResponse::error('Prasyarat I14 belum lengkap: '.$e->getMessage(),'I14_PREREQUISITE_MISSING',503); }
        return null;
    }
    public function outlets(Request $request): JsonResponse
    {
        $this->gate->assert($request);
        if ($failure=$this->ready()) return $failure;
        return ApiResponse::ok(['items'=>$this->read->outlets($this->gate->outletListScope($request))]);
    }
    private function filters(Request $request): array
    {
        $v=$request->validate(['outlet_id'=>self::ID,'business_date'=>['required','date_format:Y-m-d']]);
        $actual=CarbonImmutable::createFromFormat('!Y-m-d',$v['business_date']);
        if (!$actual || $actual->format('Y-m-d')!==$v['business_date']) abort(422,'Tanggal bisnis tidak valid');
        return [$this->gate->outlet($request,(string)$v['outlet_id']),(string)$v['business_date']];
    }
    public function preview(Request $request): JsonResponse
    {
        $this->gate->assert($request);
        [$outlet,$date]=$this->filters($request);
        if ($failure=$this->ready()) return $failure;
        try { return ApiResponse::ok($this->read->preview($outlet,$date)); }
        catch (RuntimeException $e) { return ApiResponse::error('Sumber valuasi/alokasi tidak tersedia. Audit I09/I13: '.$e->getMessage(), 'I14_SOURCE_UNAVAILABLE',503); }
    }
    public function prepare(Request $request): JsonResponse
    {
        $this->gate->assert($request,true);
        [$outlet,$date]=$this->filters($request);
        $v=$request->validate([
            'expected_source_fingerprint'=>self::FP,
            'expected_idempotency_key'=>self::FP,
        ]);
        if ($failure=$this->ready()) return $failure;
        try {
            $prepared=$this->preparations->prepare($outlet,$date,
                $v['expected_source_fingerprint'],$v['expected_idempotency_key'],(string)$request->user()->id);
            return ApiResponse::ok($prepared,'Persiapan disimpan. Tidak ada jurnal yang diposting.');
        } catch (DomainException $e) {
            return ApiResponse::error('Persiapan ditolak: '.$e->getMessage(),'I14_PREPARATION_CONFLICT',409);
        } catch (RuntimeException $e) {
            return ApiResponse::error('Sumber belum siap: '.$e->getMessage(),'I14_SOURCE_UNAVAILABLE',503);
        }
    }
}
