<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\Commands\ErpPdFixV1I04FinanceReviewerGuardCommand;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/** Pure command-policy regression; no production DB or role pivot required. */
final class ErpPdFixV1I04RoleGuardContractTest extends TestCase
{
    private function invokePrivate(string $name, mixed ...$args): mixed
    {
        $method = new ReflectionMethod(ErpPdFixV1I04FinanceReviewerGuardCommand::class, $name);
        return $method->invoke(new ErpPdFixV1I04FinanceReviewerGuardCommand(), ...$args);
    }

    public function test_role_id_list_is_exact_and_sorted(): void
    {
        self::assertSame(['2', '7', '9'], $this->invokePrivate('parseIds', '9,2,7'));
        self::assertSame([], $this->invokePrivate('parseIds', ''));
    }

    public function test_duplicate_role_id_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->invokePrivate('parseIds', '3,3');
    }

    public function test_malformed_role_id_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->invokePrivate('parseIds', '3, 4');
    }

    public function test_pivot_delta_never_changes_assignment_or_direct_grants(): void
    {
        $before = [
            'assignment' => ['id' => 'A', 'access_role_id' => 'R', 'access_level_id' => 'L'],
            'roles' => ['1', '3', '7'],
            'direct_permissions' => ['15', '22'],
        ];
        $after = $this->invokePrivate('withoutRoles', $before, ['3', '7']);
        self::assertSame(['1'], $after['roles']);
        self::assertSame($before['assignment'], $after['assignment']);
        self::assertSame($before['direct_permissions'], $after['direct_permissions']);
        self::assertSame(['1', '3', '7'], $before['roles']);
    }
}
