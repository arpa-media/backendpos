<?php

declare(strict_types=1);
namespace App\Http\Controllers\Api\V1\Cogs\V10;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Cogs\V10\I15HppPostingGate;
use App\Services\Cogs\V10\I15HppPostingService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class I15HppPostingController extends Controller
{
    private const ID=['required','string','size:26','regex:/^[0-9A-HJKMNP-TV-Z]{26}$/Di'];
    private const HASH=['required','string','regex:/^[a-f0-9]{64}$/D'];
    public function __construct(private readonly I15HppPostingGate $gate,private readonly I15HppPostingService $service) {}
    private function filters(Request $request): array
    {
        $v=$request->validate(['outlet_id'=>self::ID,'business_date'=>['required','date_format:Y-m-d']]);
        $date=CarbonImmutable::createFromFormat('!Y-m-d',(string)$v['business_date']);
        if (!$date || $date->format('Y-m-d')!==(string)$v['business_date']) abort(422,'Invalid business date');
        return [$this->gate->outlet($request,(string)$v['outlet_id']),(string)$v['business_date']];
    }
    public function outlets(Request $request): JsonResponse
    {
        $this->gate->assert($request);
        try { $this->service->assertReady(); return ApiResponse::ok(['items'=>$this->service->outlets($this->gate->outletListScope($request))]); }
        catch (RuntimeException $e) { return ApiResponse::error($e->getMessage(),'I15_PREREQUISITE_MISSING',503); }
    }
    public function status(Request $request): JsonResponse
    {
        $this->gate->assert($request);
        [$outlet,$date]=$this->filters($request);
        try { return ApiResponse::ok($this->service->status($outlet,$date)); }
        catch (DomainException $e) { return ApiResponse::error($e->getMessage(),'I15_DATA_INTEGRITY_BLOCKED',409); }
        catch (RuntimeException $e) { return ApiResponse::error($e->getMessage(),'I15_DEPENDENCY_UNAVAILABLE',503); }
    }
    public function post(Request $request): JsonResponse
    {
        $this->gate->assert($request,'create');
        [$outlet,$date]=$this->filters($request);
        $v=$request->validate(['preparation_id'=>self::ID,'expected_source_fingerprint'=>self::HASH,'expected_idempotency_key'=>self::HASH]);
        try { return ApiResponse::ok($this->service->post($outlet,$date,$v['preparation_id'],
            $v['expected_source_fingerprint'],$v['expected_idempotency_key'],(string)$request->user()->id),
            'HPP diposting lewat Finance General Posting dan terhubung ke GL.'); }
        catch (DomainException|\InvalidArgumentException $e) { return ApiResponse::error($e->getMessage(),'I15_POST_BLOCKED',409); }
        catch (RuntimeException $e) { return ApiResponse::error($e->getMessage(),'I15_DEPENDENCY_UNAVAILABLE',503); }
    }
    public function reverse(Request $request): JsonResponse
    {
        $this->gate->assert($request,'update');
        [$outlet,$date]=$this->filters($request);
        $v=$request->validate(['posting_id'=>self::ID,'reason'=>['required','string','min:12','max:500']]);
        try { return ApiResponse::ok($this->service->reverse($outlet,$date,$v['posting_id'],$v['reason'],(string)$request->user()->id),
            'Reversal GL dicatat. Posting I15 menjadi REVERSED (terminal).'); }
        catch (DomainException|\InvalidArgumentException $e) { return ApiResponse::error($e->getMessage(),'I15_REVERSAL_BLOCKED',409); }
        catch (RuntimeException $e) { return ApiResponse::error($e->getMessage(),'I15_DEPENDENCY_UNAVAILABLE',503); }
    }
}
