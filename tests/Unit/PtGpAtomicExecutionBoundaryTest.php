<?php

namespace Tests\Unit;

use App\Services\Finance\PtGpAtomicExecutionBoundary;
use LogicException;
use PHPUnit\Framework\TestCase;

final class PtGpAtomicExecutionBoundaryTest extends TestCase
{
    public function test_execution_is_denied_without_any_database_action(): void
    {
        $this->expectException(LogicException::class);
        (new PtGpAtomicExecutionBoundary())->execute('BKJB', '01M82B3DBZX0M1QR7WN9KC5VEM', null);
    }

    public function test_boundary_exposes_no_enable_or_disable_switch(): void
    {
        $this->assertSame(['execute'], array_map(static fn ($method) => $method->getName(),
            (new \ReflectionClass(PtGpAtomicExecutionBoundary::class))->getMethods()));
    }
}
