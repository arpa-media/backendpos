<?php

namespace App\Http\Controllers\Api\V1\Warehouse\Transfer;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Security\ErpFixV1I10MatrixAuthority;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class WarehouseTransferBaseController extends Controller
{
    protected function warehouseId(Request $request): string|JsonResponse
    {
        $id = trim((string) $request->attributes->get('warehouse_scope_id', ''));
        return $id !== '' ? $id : ApiResponse::error('Pilih warehouse terlebih dahulu.', 'WAREHOUSE_SCOPE_REQUIRED', 422, ['warehouse_id' => ['Warehouse wajib dipilih.']]);
    }

    protected function canOverrideChecker(Request $request): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }
        return app(ErpFixV1I10MatrixAuthority::class)
            ->hasMatrixPermission($user, 'warehouse.transfer.checker.override');
    }
}
