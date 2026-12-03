<?php

declare(strict_types=1);

// Minimal test stubs, intentionally no Laravel/DB bootstrap.
namespace App\Models\PurchasingV2 {
    class FundRequestV2 {}
}
namespace {
    require dirname(__DIR__, 2) . '/app/Domain/PurchasingV2/FundRequestV2StateMachine.php';
    require dirname(__DIR__, 2) . '/app/Services/PurchasingV2/TransitionAuthorizer.php';
    require dirname(__DIR__, 2) . '/app/Services/PurchasingV2/DenyAllTransitionAuthorizer.php';
    require dirname(__DIR__, 2) . '/app/Services/PurchasingV2/TransitionEvidenceGuard.php';
    require dirname(__DIR__, 2) . '/app/Services/PurchasingV2/DenyFinancialTransitionEvidenceGuard.php';
    require dirname(__DIR__, 2) . '/app/Services/PurchasingV2/FundRequestV2WorkflowService.php';

    function config(string $key, mixed $default = null): mixed { return $default; }

    $expectBlock = static function (callable $action, string $label): void {
        try { $action(); } catch (LogicException) { return; }
        throw new RuntimeException('FAIL: not denied by default (' . $label . ')');
    };
    $fake = new \App\Models\PurchasingV2\FundRequestV2();
    $authorizer = new \App\Services\PurchasingV2\DenyAllTransitionAuthorizer();
    $evidence = new \App\Services\PurchasingV2\DenyFinancialTransitionEvidenceGuard();
    $service = new \App\Services\PurchasingV2\FundRequestV2WorkflowService();
    $expectBlock(static fn () => $authorizer->authorize($fake, 'SUBMIT', 'actor'), 'authorization');
    $expectBlock(static fn () => $evidence->assertSatisfied($fake, 'RECORD_RELEASE', []), 'financial evidence');
    $expectBlock(static fn () => $service->transition('request', 'SUBMIT', 'actor', 'key-unique-123', 0), 'feature flag');
    echo "PASS Purchasing V2 I02 fail-closed safety (no Laravel/DB writes).\n";
}
