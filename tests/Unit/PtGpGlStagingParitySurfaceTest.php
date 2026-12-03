<?php

namespace Tests\Unit;

use App\Services\Finance\PtGpGlStagingParityService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class PtGpGlStagingParitySurfaceTest extends TestCase
{
    public function test_staging_service_exposes_only_read_only_inspection(): void
    {
        $methods = array_map(
            static fn ($method): string => $method->getName(),
            (new ReflectionClass(PtGpGlStagingParityService::class))->getMethods()
        );
        self::assertContains('inspect', $methods);
        foreach (['create', 'stage', 'post', 'reverse', 'delete', 'import', 'commit'] as $unsafe) {
            self::assertNotContains($unsafe, $methods);
        }
    }
}
