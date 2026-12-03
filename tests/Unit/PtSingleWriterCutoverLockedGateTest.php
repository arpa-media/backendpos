<?php

namespace Tests\Unit;

use App\Services\Finance\PtSingleWriterCutoverLockedGate;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class PtSingleWriterCutoverLockedGateTest extends TestCase
{
    public function test_production_writer_gate_is_permanently_locked(): void
    {
        $this->expectException(LogicException::class);
        (new PtSingleWriterCutoverLockedGate())->assertCanSwitchWriter();
    }

    public function test_gate_exposes_no_arm_or_post_method(): void
    {
        $methods = array_map(static fn ($method) => $method->getName(),
            (new ReflectionClass(PtSingleWriterCutoverLockedGate::class))->getMethods());
        $this->assertSame(['assertCanSwitchWriter'], $methods);
    }
}
