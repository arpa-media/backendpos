<?php

namespace App\Http\Middleware;

use App\Services\Reporting\OutletMaterializationInitializer;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Only attached to POST /human-resource/outlets. Avoid rewriting a customized
 * HrOutletController::store(). On successful creation, confirm the returned
 * ID and the submitted code against the created row before queuing I03.
 */
final class HrOutletMaterializationAfterCreate
{
    public function handle(Request $request, Closure $next)
    {
        $input = $request->input('code');
        $code = is_string($input) ? strtoupper(trim($input)) : '';
        if ($code === '' || strlen($code) > 200) return $next($request);

        // Do not queue update/upsert of an old outlet, including inactive ones.
        // This is a read-only check. It is not a substitute for the original
        // controller's permission, validation, or unique-code constraints.
        try {
            $existed = DB::table('outlets')->where('code', $code)->exists();
        } catch (Throwable $e) {
            Log::warning('I03 cannot verify pre-create outlet code', ['exception' => get_class($e)]);
            return $next($request);
        }

        $response = $next($request);
        if ($existed || !($response instanceof JsonResponse)
            || $response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            return $response;
        }

        $body = $response->getData(true);
        if (!is_array($body) || ($body['success'] ?? false) !== true || !is_array($body['data'] ?? null)) {
            return $response;
        }
        $id = $body['data']['id'] ?? null;
        if (!is_string($id) || trim($id) === '') {
            Log::warning('I03 successful outlet create lacks exact response ID; use scoped audit');
            return $response;
        }

        try {
            // Match the successful controller response to the submitted code,
            // never broaden a missing/ambiguous ID to all outlets.
            $row = DB::table('outlets')->where('id', $id)->first(['id', 'code']);
            if (!$row || (string)$row->id !== $id || strtoupper(trim((string)$row->code)) !== $code) {
                Log::warning('I03 new outlet response identity mismatch; use scoped audit', ['outlet_id' => $id]);
                return $response;
            }
            $userId = $request->user()?->getAuthIdentifier();
            $result = app(OutletMaterializationInitializer::class)->afterCreate(
                $id, $userId === null ? null : (string)$userId
            );
        } catch (Throwable $e) {
            Log::error('I03 outlet initialization hook failed', ['outlet_id' => $id, 'exception' => get_class($e)]);
            $result = ['status' => 'SAFE_STOP_ENQUEUE_FAILED', 'request_id' => null];
        }

        // Retain an existing custom response field if present.
        $field = array_key_exists('materialization', $body['data']) ? 'materialization_i03' : 'materialization';
        if (!array_key_exists($field, $body['data'])) {
            $body['data'][$field] = $result;
            $response->setData($body);
        }
        return $response;
    }
}
