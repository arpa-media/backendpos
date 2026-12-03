<?php

namespace App\Services\Purchasing;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * V18-I03: additional identity restriction, NOT a replacement for Spatie/Access Matrix.
 * No writes; frontend and old Android API contracts remain intact.
 */
final class V18FundRequestChamberAccess
{
    private const ALLOWED_CHAMBERS = [
        'OPERATIONAL', 'OPERASIONAL', 'OPERATIONS', 'HUMAN_RESOURCE', 'HUMAN_RESOURCES',
        'HR', 'HRD', 'FINANCE', 'GENERAL_AFFAIR', 'GA', 'BRAND',
    ];
    private const DENIED_CODES = ['SQUAD', 'SQUAD_DEFAULT', 'CASHIER', 'BARISTA', 'KITCHEN', 'POS'];
    private const ADMIN_CODES = ['ADMIN', 'ADMINISTRATOR', 'SUPER_ADMIN', 'SUPERADMIN'];
    private array $decisions = [];

    public function allowed(User $user): bool
    {
        $key = (string) $user->getKey();
        if (array_key_exists($key, $this->decisions)) return $this->decisions[$key];
        return $this->decisions[$key] = $this->evaluate($user);
    }

    private function evaluate(User $user): bool
    {
        $user->loadMissing(['roles', 'accessAssignment.role.userType', 'employee.assignment']);
        $roles = $user->roles->pluck('name')->map(fn ($name) => self::normalize((string) $name))->all();
        $access = $user->accessAssignment?->role;
        $accessRole = self::normalize((string) ($access?->code ?? ''));
        $userType = self::normalize((string) ($access?->userType?->code ?? ''));

        // Fast deny: do not query HR for POS/Squad access roles.
        if (self::deniedRole($accessRole) || $userType === 'POS'
            || collect($roles)->contains(fn ($role) => self::deniedRole($role))) return false;

        $squad = $this->squadRow($user);
        $deniedFields = array_merge($roles, [
            $accessRole,
            $userType === 'POS' ? 'POS' : '',
            self::normalize((string) ($user->employee?->assignment?->role_title ?? '')),
            self::normalize((string) ($squad?->position_name ?? '')),
            self::normalize((string) ($squad?->role_name ?? '')),
        ]);

        foreach ($deniedFields as $field) {
            if (self::deniedRole($field)) return false;
        }

        // Explicitly privileged Backoffice administrators must still possess
        // the separately checked Spatie/Access Matrix permission.
        if (in_array($accessRole, self::ADMIN_CODES, true)
            || count(array_intersect($roles, self::ADMIN_CODES)) > 0) {
            return true;
        }

        $chamber = self::normalize((string) ($squad?->chamber_name ?? ''));
        if (self::isRecognizedChamber($chamber)) return true;

        // Explicit Chamber Access Role for personnel not yet linked to HR_squads.
        // Generic MANAGER, WAREHOUSE and STAKEHOLDER are deliberately insufficient.
        return self::isRecognizedChamber($accessRole)
            || collect($roles)->contains(fn ($role) => self::isRecognizedChamber($role));
    }

    /** Remove forbidden menu/permission entries from API auth snapshot only. */
    public function filterSessionSnapshot(User $user, array $snapshot): array
    {
        $fundMenuEnabled = collect(data_get($snapshot, 'access.menus', []))->contains(function ($menu): bool {
            if (! is_array($menu) || empty($menu['can_view'])) return false;
            return in_array(strtolower((string) ($menu['path'] ?? '')), ['/purchasing/fund-requests', '/report/fund-requests'], true);
        });
        $fundPermissionEnabled = collect($snapshot['permissions'] ?? [])->contains(
            fn ($name) => str_starts_with(strtolower((string) $name), 'purchasing.fund_request.')
        );
        if (! $fundMenuEnabled && ! $fundPermissionEnabled) return $snapshot;
        if ($this->allowed($user)) return $snapshot;

        $snapshot['permissions'] = array_values(array_filter(
            (array) ($snapshot['permissions'] ?? []),
            fn ($name) => ! str_starts_with(strtolower((string) $name), 'purchasing.fund_request.')
        ));
        $snapshot['access']['menus'] = array_values(array_filter(
            (array) data_get($snapshot, 'access.menus', []),
            function ($menu) {
                if (! is_array($menu)) return false;
                $path = strtolower(rtrim('/' . ltrim((string) ($menu['path'] ?? ''), '/'), '/'));
                return ! in_array($path, ['/purchasing/fund-requests', '/report/fund-requests'], true);
            }
        ));
        return $snapshot;
    }

    public static function deniedRole(string $value): bool
    {
        $code = self::normalize($value);
        if ($code === '') return false;
        foreach (self::DENIED_CODES as $denied) {
            if ($code === $denied || str_starts_with($code, $denied . '_')
                || str_ends_with($code, '_' . $denied)) return true;
        }
        // Composite operational titles can still be cashier/barista/kitchen.
        return preg_match('/(?:^|_)(?:SQUAD|CASHIER|BARISTA|KITCHEN)(?:_|$)/', $code) === 1;
    }

    public static function isRecognizedChamber(string $value): bool
    {
        $code = self::normalize($value);
        $code = (string) preg_replace('/^(?:CHAMBER|CHAMBERS)_|_(?:CHAMBER|CHAMBERS)$/', '', $code);
        return in_array($code, self::ALLOWED_CHAMBERS, true);
    }

    public static function normalize(string $value): string
    {
        return trim((string) preg_replace('/_+/', '_', (string) preg_replace('/[^A-Z0-9]+/', '_', strtoupper(trim($value)))), '_');
    }

    private function squadRow(User $user): ?object
    {
        if (! Schema::hasTable('HR_squads')) return null;
        $columns = Schema::getColumnListing('HR_squads');
        $select = array_values(array_intersect(['chamber_name', 'position_name', 'role_name', 'hr_is_non_squad'], $columns));
        if (! $select) return null;

        // Match the immutable account ID first, never a different user's NISJ.
        if (in_array('user_id', $columns, true)) {
            $byId = DB::table('HR_squads')->where('user_id', (string) $user->getKey());
            if (in_array('deleted_at', $columns, true)) $byId->whereNull('deleted_at');
            $row = $byId->first($select);
            if ($row) return $row;
        }

        $identifiers = [
            'nisj' => $user->nisj,
            'username' => $user->username,
            'email' => $user->email,
        ];
        $query = DB::table('HR_squads');
        if (in_array('deleted_at', $columns, true)) $query->whereNull('deleted_at');
        $hasKey = false;
        $query->where(function ($q) use ($identifiers, $columns, &$hasKey): void {
            foreach ($identifiers as $column => $value) {
                $value = trim((string) $value);
                if ($value === '' || ! in_array($column, $columns, true)) continue;
                $hasKey ? $q->orWhere($column, $value) : $q->where($column, $value);
                $hasKey = true;
            }
        });
        return $hasKey ? $query->first($select) : null;
    }
}
