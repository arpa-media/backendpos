<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * No account provisioning, outlet restriction or HR data mutation.
 * Both POS lookup and checkout consume this single eligibility contract.
 */
final class DiscountSquadIdentityResolver
{
    private ?string $resolvedTable = null;

    public function squadTable(): string
    {
        if ($this->resolvedTable !== null) {
            return $this->resolvedTable;
        }

        // FIX-POS-3 I01: resolve only the physical HR master in the SELECTED DB.
        // Avoid enumerating all schemas/tables. A case-sensitive Linux server
        // may have HR_squads, hr_squads, or both; two masters remain ambiguous.
        $connection = DB::connection();
        $prefix = $connection->getTablePrefix();
        $physicalKey = strtolower($prefix . 'hr_squads');
        $matches = [];
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            // BINARY schema comparison prevents selecting another DB that
            // differs only in casing. DB metadata is read-only.
            $rows = $connection->select(
                "SELECT TABLE_NAME AS physical_name FROM information_schema.TABLES
                 WHERE BINARY TABLE_SCHEMA = BINARY DATABASE()
                   AND LOWER(TABLE_NAME) = ? AND TABLE_TYPE = 'BASE TABLE'",
                [$physicalKey]
            );
            foreach ($rows as $row) {
                $name = (string) ($row->physical_name ?? '');
                if (strtolower($name) === $physicalKey) $matches[] = substr($name, strlen($prefix));
            }
        } else {
            // Non-production/SQLite tooling: preserve the supported Laravel introspection path.
            foreach (Schema::getTables() as $table) {
                $name = (string) ($table['name'] ?? '');
                if (strtolower($name) === $physicalKey) $matches[] = substr($name, strlen($prefix));
            }
        }
        $matches = array_values(array_unique($matches));

        if (count($matches) !== 1 || !Schema::hasColumns($matches[0], [
            'id', 'nisj', 'full_name', 'status', 'deleted_at',
        ])) {
            throw new RuntimeException('DISCOUNT_SQUAD_MASTER_MISSING_OR_AMBIGUOUS: audit schema HR_squads.');
        }

        return $this->resolvedTable = $matches[0];
    }

    private function nonDeletedSquads(): Builder
    {
        return DB::table($this->squadTable())->whereNull('deleted_at')
            ->whereNotNull('nisj')->whereRaw("TRIM(nisj) <> ''");
    }

    private function eligibleSquads(): Builder
    {
        // I01-HF01: avoid MySQL's grouped IN/HAVING semijoin rewrite
        // (production SQLSTATE 42000 / 1055 under ONLY_FULL_GROUP_BY).
        // An active row is eligible only if no OTHER non-deleted HR row
        // (including an inactive row) has the same normalized NISJ.
        // HR_squads.id is the existing primary key; never guess an identity.
        $table = $this->squadTable();

        return DB::table($table . ' as s')
            ->whereNull('s.deleted_at')
            ->whereRaw("LOWER(TRIM(s.status)) = 'active'")
            ->whereNotNull('s.nisj')
            ->whereRaw("TRIM(s.nisj) <> ''")
            ->whereNotExists(function (Builder $duplicate) use ($table) {
                $duplicate->selectRaw('1')
                    ->from($table . ' as d')
                    ->whereNull('d.deleted_at')
                    ->whereRaw('LOWER(TRIM(d.nisj)) = LOWER(TRIM(s.nisj))')
                    ->whereColumn('d.id', '<>', 's.id');
            })
            ->select(['s.id', 's.nisj', 's.full_name']);
    }

    public function find(?string $nisj): ?DiscountSquadIdentity
    {
        $key = DiscountSquadIdentity::key($nisj);
        if ($key === '') {
            return null;
        }
        $rows = $this->eligibleSquads()
            ->whereRaw('LOWER(TRIM(s.nisj)) = ?', [$key])
            ->limit(2)->get();
        if ($rows->count() !== 1) {
            return null;
        }
        return $this->identities($rows)->first();
    }

    private function escapedLike(string $term): string
    {
        // Treat SQL wildcard characters as literal search input.
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
    }

    public function search(string $term, int $limit): Collection
    {
        $key = DiscountSquadIdentity::key($term);
        if ($key === '') {
            return collect();
        }

        $like = $this->escapedLike($key);
        $query = $this->eligibleSquads()
            ->where(function (Builder $q) use ($like) {
                $q->whereRaw("LOWER(TRIM(s.nisj)) LIKE ? ESCAPE '!'", ['%' . $like . '%'])
                    ->orWhereRaw("LOWER(TRIM(s.full_name)) LIKE ? ESCAPE '!'", ['%' . $like . '%']);
            })
            ->orderByRaw('CASE WHEN LOWER(TRIM(s.nisj)) = ? THEN 0 ELSE 1 END', [$key])
            ->orderByRaw("CASE WHEN LOWER(TRIM(s.nisj)) LIKE ? ESCAPE '!' THEN 0 ELSE 1 END", [$like . '%'])
            ->orderByRaw("CASE WHEN LOWER(TRIM(s.full_name)) LIKE ? ESCAPE '!' THEN 0 ELSE 1 END", [$like . '%'])
            ->orderBy('s.full_name')->orderBy('s.id')
            ->limit(max(1, min(20, $limit)));

        return $this->identities($query->get());
    }

    private function identities(Collection $rows): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }

        // A users reference is optional. Resolve by canonical NISJ only,
        // not HR_squads.user_id (which may be stale), and only if unambiguous.
        $usersByKey = collect();
        if (Schema::hasColumns('users', ['id', 'nisj', 'is_active'])) {
            $columns = ['id', 'nisj', 'is_active'];
            $retired = Schema::hasColumn('users', 'hr_retired_at');
            if ($retired) {
                $columns[] = 'hr_retired_at';
            }
            $keys = $rows->map(fn ($row) => DiscountSquadIdentity::key($row->nisj))->unique()->values()->all();
            $usersByKey = DB::table('users')
                ->whereIn(DB::raw('LOWER(TRIM(nisj))'), $keys)
                ->get($columns)
                ->groupBy(fn ($row) => DiscountSquadIdentity::key($row->nisj));
        }

        return $rows->map(function ($row) use ($usersByKey) {
            $nisj = trim((string) $row->nisj);
            $matches = $usersByKey->get(DiscountSquadIdentity::key($nisj), collect());
            $user = $matches->count() === 1 ? $matches->first() : null;
            $userId = $user !== null
                && ($user->is_active === null || (bool) $user->is_active)
                && empty($user->hr_retired_at)
                && trim((string) $user->id) !== ''
                    ? (string) $user->id : null;

            return new DiscountSquadIdentity(
                (string) $row->id,
                $nisj,
                trim((string) $row->full_name),
                $userId,
            );
        })->values();
    }

    // Aggregate diagnostic only; does not expose NISJ or names.
    public function diagnostics(): array
    {
        $nonDeleted = $this->nonDeletedSquads();
        // Strict-mode-safe diagnostic: select only the aggregate, then filter
        // its count in the outer derived query. No HAVING or grouped IN.
        $duplicates = (clone $nonDeleted)->selectRaw('COUNT(*) AS identity_count')
            ->groupByRaw('LOWER(TRIM(nisj))');

        return [
            'table' => $this->squadTable(),
            'active_with_nisj' => (clone $nonDeleted)->whereRaw("LOWER(TRIM(status)) = 'active'")->count(),
            'eligible_unique' => $this->eligibleSquads()->count(),
            'duplicate_nisj_groups' => DB::query()->fromSub($duplicates, 'duplicate_keys')->where('identity_count', '>', 1)->count(),
            'active_without_nisj' => DB::table($this->squadTable())
                ->whereNull('deleted_at')->whereRaw("LOWER(TRIM(status)) = 'active'")
                ->where(function (Builder $q) {
                    $q->whereNull('nisj')->orWhereRaw("TRIM(nisj) = ''");
                })->count(),
        ];
    }
}
