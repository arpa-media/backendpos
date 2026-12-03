<?php

namespace App\Http\Middleware;

use App\Support\ErpV11\I24CutoverPolicy as Policy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Fail-closed ONLY for recognized ERP V11 HTTP mutations.
 * Never changes POS/Android, login, reads, or non-V11 legacy transactions.
 */
final class ErpV11I24CutoverGate
{
    public function handle(Request $request, Closure $next): Response
    {
        $rule = Policy::mutation($request->method(), $request->path());
        if ($rule === null) return $next($request);

        try {
            $post = $this->posting($rule['posting_id']);
            if ($rule['module'] === '_legacy_gp') {
                if ($post === null || !str_starts_with((string)$post->source_key, 'ERP11:')) {
                    return $next($request); // Legacy remains unchanged.
                }
            }
            // S02-HF02: the existing local F15-A writer may handle an exact,
            // preflight-approved I20B/C/D POST/UNPOST on disposable pos_jaya.
            // All other I24 module locks stay in force, including production.
            if (app(ErpBoSimplifyS02Hf02LocalI20ActionGate::class)
                ->permits($request, $rule, $post)) {
                return $next($request);
            }

            $needed = [];
            $needed['general_posting'] = $rule['module'] === '_legacy_gp' || $rule['module'] === 'general_posting' || $rule['general_posting'];
            if ($rule['module'] !== '_legacy_gp') $needed[$rule['module']] = true;

            $identity = $post ? $this->sourceIdentity($post->metadata ?? null) :
                (($rule['module'] === 'general_posting' && $request->path() === 'api/v1/finance/v11-general-posting/stage')
                    ? $request->input('source_identity') : null);
            $origin = Policy::moduleFromSource(is_string($identity) ? $identity : null);
            if ($origin !== null) $needed[$origin] = true;

            $flags = DB::table('finance_v11_i24_cutover_modules')
                ->whereIn('module_key', array_keys($needed))
                ->pluck('enabled', 'module_key')->all();
            foreach (array_keys($needed) as $module) {
                if (!Policy::moduleEnabled($module, array_map(static fn ($v) => (bool)$v, $flags))) {
                    return response()->json([
                        'message' => 'ERP V11 cutover terkunci untuk modul ini. Hubungi Finance/Technical.',
                        'code' => 'ERP_V11_CUTOVER_LOCKED',
                        'module' => $module,
                    ], 423, ['Cache-Control'=>'no-store']);
                }
            }
        } catch (Throwable $e) {
            // Fail closed if schema is not migrated, DB is down, or permissions fail.
            report($e);
            return response()->json([
                'message'=>'ERP V11 cutover gate tidak tersedia. Operasi diblokir sementara.',
                'code'=>'ERP_V11_CUTOVER_UNAVAILABLE',
            ],503,['Cache-Control'=>'no-store']);
        }
        return $next($request);
    }

    private function posting(?string $id): ?object
    {
        if ($id === null || strlen($id)>64 || !preg_match('/^[A-Za-z0-9_-]+$/',$id)) return null;
        return DB::table('finance_general_postings')->where('id',$id)->first(['source_key','metadata']);
    }

    private function sourceIdentity(mixed $metadata): ?string
    {
        $decoded = is_array($metadata) ? $metadata : json_decode((string)$metadata,true);
        return is_array($decoded) && is_array($decoded['v11_i10']??null)
            ? (string)($decoded['v11_i10']['source_identity']??'')
            : null;
    }
}
