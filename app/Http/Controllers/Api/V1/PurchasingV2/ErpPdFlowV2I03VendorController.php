<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\ErpPdFlowV2I03VendorService;
use App\Services\UserManagementService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/** Sanitized global vendor endpoints. Matrix action middleware is route-level. */
final class ErpPdFlowV2I03VendorController extends Controller
{
    public function __construct(private readonly ErpPdFlowV2I03VendorService $vendors) {}

    public function index(Request $request)
    {
        $this->actor($request, 'view');
        $input = $request->validate([
            'search' => 'sometimes|nullable|string|max:120',
            'status' => 'sometimes|in:active,inactive,all',
            'per_page' => 'sometimes|integer|min:1|max:50',
            'page' => 'sometimes|integer|min:1',
        ]);
        return ApiResponse::ok($this->vendors->index(
            trim((string)($input['search'] ?? '')),
            (string)($input['status'] ?? 'active'),
            (int)($input['per_page'] ?? 20),
        ));
    }

    public function show(Request $request, string $vendorId)
    {
        $this->actor($request, 'view');
        return ApiResponse::ok($this->vendors->show($vendorId));
    }

    public function store(Request $request)
    {
        $actor = $this->actor($request, 'create');
        $input = $this->fields($request, true);
        return ApiResponse::ok($this->vendors->store($actor, $input), 'Vendor global tersimpan.', 201);
    }

    public function update(Request $request, string $vendorId)
    {
        $actor = $this->actor($request, 'edit');
        $input = $this->fields($request, false);
        $version = $request->validate(['expected_version' => 'required|integer|min:1'])['expected_version'];
        return ApiResponse::ok($this->vendors->update($actor, $vendorId, $input, (int)$version), 'Vendor diperbarui.');
    }

    public function archive(Request $request, string $vendorId)
    {
        $actor = $this->actor($request, 'delete');
        $version = $request->validate(['expected_version' => 'required|integer|min:1'])['expected_version'];
        return ApiResponse::ok($this->vendors->archive($actor, $vendorId, (int)$version), 'Vendor diarsipkan.');
    }

    public function restore(Request $request, string $vendorId)
    {
        $actor = $this->actor($request, 'delete');
        $version = $request->validate(['expected_version' => 'required|integer|min:1'])['expected_version'];
        return ApiResponse::ok($this->vendors->restore($actor, $vendorId, (int)$version), 'Vendor diaktifkan kembali.');
    }

    private function fields(Request $request, bool $create): array
    {
        $input = $request->validate([
            'name' => ($create ? 'required' : 'sometimes|required').'|string|min:2|max:180',
            'address' => 'sometimes|nullable|string|max:4000',
            'pic_name' => 'sometimes|nullable|string|max:120',
            'whatsapp' => 'sometimes|nullable|string|max:32',
            'email' => 'sometimes|nullable|email:rfc|max:190',
            // ERP_RA_V1_I04_VENDOR_INPUT_RULES: NPWP can be supplied/cleared, never logged in plain DTO.
            'notes' => 'sometimes|nullable|string|max:2000',
            'npwp_pin' => 'sometimes|nullable|string|max:40',
            'clear_npwp' => 'sometimes|boolean',
            'bank_name' => 'sometimes|nullable|string|max:120',
            // The transport key intentionally contains "pin" so the existing
            // centralized Axios development logger redacts the complete body.
            'bank_account_pin' => 'sometimes|nullable|string|max:64',
            'bank_account_holder' => 'sometimes|nullable|string|max:180',
            'clear_bank_account' => 'sometimes|boolean',
        ]);
        if (array_key_exists('bank_account_pin', $input)) {
            $input['bank_account_number'] = $input['bank_account_pin'];
            unset($input['bank_account_pin']);
        }
        if (array_key_exists('npwp_pin', $input)) {
            $input['npwp_number'] = $input['npwp_pin'];
            unset($input['npwp_pin']);
        }
        return $input;
    }

    private function actor(Request $request, string $action): User
    {
        $user = $request->user();
        if (!$user || !(bool)$user->is_active) throw new AuthorizationException('Akun Backoffice tidak aktif.');
        $token = strtolower((string)($user->currentAccessToken()?->name ?? ''));
        if ($token === 'pos' || str_starts_with($token, 'pos:')) {
            throw new AuthorizationException('Master Vendor hanya menerima sesi Backoffice.');
        }
        // Defense in depth: a stale direct Spatie grant cannot overrule a
        // revoked Access Matrix permission for this newly introduced module.
        $snapshot = app(UserManagementService::class)->currentSessionSnapshot($user);
        $portals = data_get($snapshot, 'access.portals', []);
        $portalAllowed = false;
        foreach (is_array($portals) ? $portals : [] as $portal) {
            if (!is_array($portal)) continue;
            if (strtolower((string)($portal['code'] ?? '')) === 'purchasing'
                && in_array($portal['can_view'] ?? false, [true, 1, '1'], true)) {
                $portalAllowed = true;
                break;
            }
        }
        if (!$portalAllowed) throw new AuthorizationException('Portal Purchasing tidak diberikan oleh Access Matrix.');
        $field = match ($action) {
            'view' => 'can_view', 'create' => 'can_create',
            'edit' => 'can_edit', 'delete' => 'can_delete',
            default => throw new AuthorizationException('Aksi vendor tidak dikenali.'),
        };
        $allowed = false;
        $menus = data_get($snapshot, 'access.menus', []);
        foreach (is_array($menus) ? $menus : [] as $menu) {
            if (!is_array($menu)) continue;
            if (strtolower((string)($menu['portal_code'] ?? '')) !== 'purchasing'
                || (string)($menu['path'] ?? '') !== '/purchasing/vendors'
                || in_array($menu['is_active'] ?? true, [false, 0, '0'], true)
                || !in_array($menu[$field] ?? false, [true, 1, '1'], true)) continue;
            $allowed = true;
            break;
        }
        if (!$allowed) throw new AuthorizationException('Access Matrix tidak memberikan aksi vendor ini.');
        return $user;
    }
}
