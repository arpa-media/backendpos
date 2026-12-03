<?php

namespace Tests\Unit;

use App\Services\Finance\PtGpAtomicWriterDenyGate;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class PtGpAtomicWriterDenyGateTest extends TestCase
{
    public function test_atomic_writer_remains_denied_by_default(): void
    {
        $this->expectException(LogicException::class);
        (new PtGpAtomicWriterDenyGate())->assertPostingAllowed();
    }

    public function test_no_arm_or_post_method_is_exposed(): void
    {
        $methods = array_map(static fn ($m) => $m->getName(),
            (new ReflectionClass(PtGpAtomicWriterDenyGate::class))->getMethods());
        $this->assertSame(['assertPostingAllowed'], $methods);
    }
}
