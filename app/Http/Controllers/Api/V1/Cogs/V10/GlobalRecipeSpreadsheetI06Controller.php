<?php

namespace App\Http\Controllers\Api\V1\Cogs\V10;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Cogs\V10\GlobalRecipeSpreadsheetI06Service;
use App\Services\Cogs\V10\RecipeMatrixGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** I06: access is scoped to the existing /portal/cogs/recipes matrix entry. */
final class GlobalRecipeSpreadsheetI06Controller extends Controller
{
    public function __construct(
        private readonly GlobalRecipeSpreadsheetI06Service $spreadsheets,
        private readonly RecipeMatrixGate $matrix,
    ) {}

    public function template(Request $request): Response
    {
        $this->matrix->assert($request, 'view');
        return $this->spreadsheets->template();
    }

    public function export(Request $request): Response
    {
        $this->matrix->assert($request, 'view');
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'include_archived' => ['nullable', 'boolean'],
        ]);
        return $this->spreadsheets->export($filters);
    }

    public function import(Request $request): JsonResponse
    {
        $this->matrix->assert($request, 'view');
        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx', 'max:20480'],
            'preview_only' => ['sometimes', 'boolean'],
        ]);
        $previewOnly = $request->boolean('preview_only');
        if (! $previewOnly) {
            // Upsert can create OR edit. Requiring both prevents bypass of Access Matrix.
            $this->matrix->assert($request, 'create');
            $this->matrix->assert($request, 'edit');
        }
        $result = $this->spreadsheets->import($validated['file'], (string) $request->user()->id, $previewOnly);
        return ApiResponse::ok($result, $previewOnly
            ? 'Preview XLSX Recipe Global selesai tanpa menulis data.'
            : 'Import upsert Recipe Global selesai. Hanya draft yang dibuat/diperbarui.');
    }
}
