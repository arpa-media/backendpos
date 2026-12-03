<?php

namespace App\Http\Middleware;

use App\Services\Finance\FinanceF15ALocalGpWriterService;
use Illuminate\Http\Request;
use Throwable;

/**
 * S02-HF02: one narrow, read-only I24 compatibility check for existing
 * F15-A local dummy I20 GP actions. Never enables an I24 production module.
 *
 * Passing this check only continues the normal HTTP pipeline. Sanctum,
 * Spatie/Access Matrix, outlet scope, F15-A eligible(), and atomic F03
 * POST/reversal checks are not changed or bypassed.
 */
final class ErpBoSimplifyS02Hf02LocalI20ActionGate
{
    public function permits(Request $request, array $rule, ?object $gp): bool
    {
        if (($rule['module'] ?? null) !== '_legacy_gp'
            || $request->method() !== 'POST' || !$gp
            || !preg_match('~^api/v1/finance/general-posting/([0-9A-HJKMNP-TV-Z]{26})/(post|reopen)$~D',
                trim($request->path(), '/'), $matches)
            || strtoupper((string) ($rule['posting_id'] ?? '')) !== $matches[1]
            || !str_starts_with((string) $gp->source_key, 'ERP11:')) {
            return false;
        }
        $meta = json_decode((string) $gp->metadata, true);
        $identity = is_array($meta) ? (string) ($meta['source_identity'] ?? '') : '';
        if (!preg_match('/^ERP_RA_I20(B:PO_ACCRUAL|C:PREPAYMENT_TRANSFER|D:ADVANCE_CLEARING):[0-9A-HJKMNP-TV-Z]{26}$/D',
            $identity)) {
            return false;
        }
        try {
            $writer = app(FinanceF15ALocalGpWriterService::class);
            $lane = $writer->laneStatus();
            if (($lane['enabled'] ?? false) !== true
                || ($lane['i20_dummy_enabled'] ?? false) !== true
                || ($lane['environment_is_local'] ?? false) !== true
                || ($lane['database_is_local_pos_jaya'] ?? false) !== true
                || ($lane['mysql_loopback'] ?? false) !== true
                || ($lane['production_writer_switched'] ?? true) !== false) {
                return false;
            }
            $action = $matches[2] === 'post' ? 'post' : 'reverse';
            $date = $action === 'reverse' ? $request->input('journal_date') : null;
            $preflight = $writer->preflight($matches[1], $action,
                is_string($date) ? $date : null);
            return ($preflight['status'] ?? '') === 'ELIGIBLE_FOR_EXPLICIT_LOCAL_ACTION';
        } catch (Throwable $error) {
            // Never turn a preflight failure into an I24 cutover bypass.
            return false;
        }
    }
}
