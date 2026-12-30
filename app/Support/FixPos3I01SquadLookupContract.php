<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeZone;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Throwable;

/** Request and response contract shared by the endpoint and read-only audit. */
final class FixPos3I01SquadLookupContract
{
    public const PERMISSION = 'discount.view';
    public const CACHE = 'private, no-store, max-age=0';

    /** Keep deployed aliases; blank earlier aliases may not mask a valid later one. */
    public static function parse(array $input): array
    {
        $query = '';
        foreach (['q', 'query', 'search', 'nisj', 'keyword', 'term'] as $alias) {
            if (!array_key_exists($alias, $input) || $input[$alias] === null) continue;
            $raw = $input[$alias];
            if (!is_string($raw) && !is_int($raw)) {
                throw new InvalidArgumentException('Invalid search parameter.');
            }
            $candidate = trim((string) $raw);
            if ($candidate !== '') {
                // Do not cast to number: leading zero is part of the NISJ.
                if (mb_strlen($candidate, 'UTF-8') > 180) {
                    throw new InvalidArgumentException('Search parameter too long.');
                }
                $query = $candidate;
                break;
            }
        }

        $rawLimit = $input['limit'] ?? 10;
        if ((!is_int($rawLimit) && !is_string($rawLimit))
            || !preg_match('/^-?\d+$/D', (string) $rawLimit)) {
            throw new InvalidArgumentException('Invalid limit.');
        }
        return ['q' => $query, 'limit' => max(1, min(10, (int) $rawLimit))];
    }

    /** Match the existing User Management permission metadata (including policy rows). */
    public static function matrixAllows(array $access): bool
    {
        $flags = [
            'can_view' => 'permission_view',
            'can_create' => 'permission_create',
            'can_edit' => 'permission_update',
            'can_delete' => 'permission_delete',
        ];
        foreach (($access['menus'] ?? []) as $menu) {
            if (!is_array($menu)) continue;
            foreach ($flags as $flag => $permission) {
                if (($menu[$flag] ?? false) === true
                    && ($menu[$permission] ?? null) === self::PERMISSION) return true;
            }
        }
        return false;
    }

    /** Use server-resolved middleware timezone, never re-read an invalid raw value. */
    public static function timezone(mixed $resolved, mixed $fallback = 'Asia/Jakarta'): string
    {
        foreach ([$resolved, $fallback, 'Asia/Jakarta'] as $candidate) {
            if (!is_string($candidate) || trim($candidate) === '') continue;
            try {
                return (new DateTimeZone(trim($candidate)))->getName();
            } catch (\Exception) {
                // Invalid configured value is not an identity lookup error.
            }
        }
        return 'Asia/Jakarta';
    }

    /** Never include exception messages, SQL text, bindings, IDs or credentials. */
    public static function failureMeta(Throwable $error): array
    {
        $meta = ['error_type' => get_class($error)];
        if ($error instanceof QueryException) {
            $state = (string) ($error->errorInfo[0] ?? '');
            $code = (string) ($error->errorInfo[1] ?? '');
            if (preg_match('/^[0-9A-Z]{5}$/D', $state)) $meta['sqlstate'] = $state;
            if (preg_match('/^\d{1,8}$/D', $code)) $meta['driver_code'] = (int) $code;
        }
        return $meta;
    }
}
