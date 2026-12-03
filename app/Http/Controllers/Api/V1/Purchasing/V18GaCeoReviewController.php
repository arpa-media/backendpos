<?php
namespace App\Http\Controllers\Api\V1\Purchasing;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Purchasing\V18FundRequestGaReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
class V18GaCeoReviewController extends Controller {
    public function __construct(private readonly V18FundRequestGaReviewService $service) {}
    public function queue(Request $request): JsonResponse {
        return ApiResponse::ok(['items' => $this->service->queue($request->user())]);
    }
    public function show(Request $request, string $id): JsonResponse {
        $root = $this->service->reviewableRequest($request->user(), $id);
        return ApiResponse::ok($this->service->view($request->user(), $root));
    }
    public function decide(Request $request, string $id, string $step): JsonResponse {
        $data = $request->validate([
            'action'=>['required','in:APPROVE,REJECT'],
            'idempotency_key'=>['required','string','min:8','max:120'],
            'notes'=>['nullable','string','max:5000'],
            'costing_category_id'=>['nullable','ulid'], 'linked_kind'=>['nullable','in:ASSET,INVENTORY,NEW_ASSET'],
            'linked_id'=>['nullable','ulid'], 'vendor_name'=>['nullable','string','max:200'],
            'unit_price_quote'=>['nullable','numeric','min:0','max:999999999999999'],
        ]);
        return ApiResponse::ok($this->service->decide($request->user(),$id,$step,$data),'Tahapan review berhasil diproses.');
    }
}
