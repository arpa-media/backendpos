<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Cogs\V10;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Cogs\V10\I11MonthlyCogsGate;
use App\Services\Cogs\V10\I11MonthlyCogsReadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class I11MonthlyCogsController extends Controller
{
    private const ULID = ['required', 'string', 'size:26', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/Di'];

    public function __construct(
        private readonly I11MonthlyCogsGate $gate,
        private readonly I11MonthlyCogsReadService $read,
    ) {}

    public function outlets(Request $request): JsonResponse
    {
        $this->gate->assert($request);
        if ($error = $this->notReady()) return $error;
        return ApiResponse::ok(['items' => $this->read->outlets($this->gate->outletListScope($request))]);
    }

    public function categories(Request $request): JsonResponse
    {
        $this->gate->assert($request);
        if ($error = $this->notReady()) return $error;
        return ApiResponse::ok(['items' => $this->read->categories()]);
    }

    public function assignCategory(Request $request, string $categoryId): JsonResponse
    {
        $this->gate->assert($request, 'update');
        $request->merge(['category_id' => $categoryId]);
        $input = $request->validate([
            'category_id' => self::ULID,
            'division' => ['required', 'in:BAR,KITCHEN'],
            'expected_division' => ['present', 'nullable', 'in:BAR,KITCHEN'],
        ]);
        if ($error = $this->notReady()) return $error;
        $result = DB::transaction(static function () use ($input, $request): array {
            $category = DB::table('stk_categories')->where('id', $input['category_id'])
                ->whereNull('deleted_at')->lockForUpdate()->first();
            if (! $category) abort(404, 'Category not found.');
            $existing = DB::table('cogs_v10_i11_category_divisions')
                ->where('category_id', $input['category_id'])->lockForUpdate()->first();
            $old = $existing?->division;
            if ($old !== ($input['expected_division'] ?? null)) {
                abort(409, 'Classification was changed by another user. Refresh and try again.');
            }
            if ($old !== $input['division']) {
                $now = now();
                DB::table('cogs_v10_i11_category_divisions')->updateOrInsert(
                    ['category_id' => $input['category_id']],
                    ['division' => $input['division'], 'updated_by_user_id' => $request->user()->id,
                        'created_at' => $existing?->created_at ?? $now, 'updated_at' => $now]);
                DB::table('cogs_v10_i11_category_division_audits')->insert([
                    'id' => (string) Str::ulid(), 'category_id' => $input['category_id'],
                    'before_division' => $old, 'after_division' => $input['division'],
                    'actor_user_id' => $request->user()->id, 'created_at' => $now]);
            }
            return ['category_id' => $input['category_id'], 'division' => $input['division'], 'changed' => $old !== $input['division']];
        }, 3);
        return ApiResponse::ok($result);
    }

    public function preview(Request $request): JsonResponse
    {
        $this->gate->assert($request);
        $input = $request->validate([
            'outlet_id' => self::ULID, 'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'month' => ['required', 'integer', 'between:1,12'],
            'part' => ['required', 'integer', 'between:1,5'],
            'expected_classification_fingerprint' => ['sometimes', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ]);
        $outlet = $this->gate->outlet($request, $input['outlet_id']);
        if ($error = $this->notReady()) return $error;
        try {
            $result = $this->read->preview($outlet, (int) $input['year'], (int) $input['month'], (int) $input['part']);
        } catch (RuntimeException) {
            return ApiResponse::error('I11 source terlalu besar atau tidak tersedia; perlu read-model/audit.', 'I11_SOURCE_UNAVAILABLE', 503);
        }
        if (! empty($input['expected_classification_fingerprint'])
            && ! hash_equals($result['classification_fingerprint'] ?? '', $input['expected_classification_fingerprint'])) {
            return ApiResponse::error('Mapping BAR/KITCHEN berubah. Muat ulang semua bagian bulan.', 'I11_MAPPING_CHANGED', 409);
        }
        return ApiResponse::ok($result);
    }

    private function notReady(): ?JsonResponse
    {
        try { $this->read->assertReady(); }
        catch (RuntimeException) {
            return ApiResponse::error('Prerequisite ERP V10 I01–I10 atau migrasi I11 belum lengkap.', 'I11_PREREQUISITE_MISSING', 503);
        }
        return null;
    }
}
