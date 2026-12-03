<?php

namespace App\Http\Controllers\Api\V1\OutletShopping;

use App\Http\Controllers\Api\V1\StockInventory\StockInventoryBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\OutletShopping\OutletShoppingSupplierService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OutletShoppingSupplierController extends StockInventoryBaseController
{
    public function __construct(private readonly OutletShoppingSupplierService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['active', 'inactive', 'all'])],
            'q' => ['nullable', 'string', 'max:180'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        return ApiResponse::ok($this->service->paginate('GLOBAL', $filters));
    }

    public function options(Request $request): JsonResponse
    {
        return ApiResponse::ok($this->service->options('GLOBAL'));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return ApiResponse::ok($this->service->show($id, 'GLOBAL'));
    }

    public function store(Request $request): JsonResponse
    {
        return ApiResponse::ok(
            $this->service->create('GLOBAL', $request->validate($this->supplierRules(false)), $request->user()),
            'Supplier Outlet Shopping berhasil dibuat.', 201
        );
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return ApiResponse::ok(
            $this->service->update($id, 'GLOBAL', $request->validate($this->supplierRules(true)), $request->user()),
            'Supplier berhasil diperbarui; transaksi lama tetap memakai snapshot.'
        );
    }

    public function deactivate(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['lock_version' => ['required', 'integer', 'min:1']]);
        return ApiResponse::ok(
            $this->service->deactivate($id, 'GLOBAL', (int) $data['lock_version'], $request->user()),
            'Supplier dinonaktifkan tanpa menghapus riwayat.'
        );
    }

    public function reactivate(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['lock_version' => ['required', 'integer', 'min:1']]);
        return ApiResponse::ok(
            $this->service->reactivate($id, 'GLOBAL', (int) $data['lock_version'], $request->user()),
            'Supplier diaktifkan kembali.'
        );
    }

    private function supplierRules(bool $updating): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:180'],
            'address_or_notes' => ['nullable', 'string', 'max:2000'],
            'pic_name' => ['required', 'string', 'max:150'],
            'whatsapp' => ['required', 'string', 'max:64'],
            'email' => ['nullable', 'email:rfc', 'max:190'],
        ];
        if ($updating) {
            $rules['lock_version'] = ['required', 'integer', 'min:1'];
        } else {
            $rules['client_create_key'] = ['required', 'string', 'min:16', 'max:64'];
        }
        return $rules;
    }
}
