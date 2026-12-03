<?php

namespace App\Http\Controllers\Api\V1\OutletShopping;

use App\Http\Controllers\Api\V1\StockInventory\StockInventoryBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\OutletShopping\OutletShoppingAutoPostingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class OutletShoppingAutoPostingSettingController extends StockInventoryBaseController
{
    public function __construct(private readonly OutletShoppingAutoPostingService $autoPosting)
    {
    }

    public function update(Request $request): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $data = $request->validate(['auto_post_on_transition' => ['required', 'boolean']]);
        try {
            return ApiResponse::ok($this->autoPosting->saveSetting(
                $outletId, (bool) $data['auto_post_on_transition'], $request->user()?->id
            ), 'Pengaturan Auto Post Finance outlet tersimpan.');
        } catch (InvalidArgumentException $error) {
            return ApiResponse::error($error->getMessage(), 'FINANCE_AUTO_POST_MAPPING_REQUIRED', 422);
        }
    }
}
