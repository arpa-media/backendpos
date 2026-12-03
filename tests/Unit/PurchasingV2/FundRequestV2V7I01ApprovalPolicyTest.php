<?php

declare(strict_types=1);

namespace Tests\Unit\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as Policy;
use PHPUnit\Framework\TestCase;

final class FundRequestV2V7I01ApprovalPolicyTest extends TestCase
{
    /** @return array{matrix_view:bool,matrix_process:bool,spatie_view:bool,spatie_process:bool} */
    private function grants(): array
    {
        return ['matrix_view' => true, 'matrix_process' => true, 'spatie_view' => true, 'spatie_process' => true];
    }

    public function test_every_chamber_is_mapped_to_the_correct_executive_level(): void
    {
        foreach (Policy::CHAMBER_LEVEL as $chamber => $level) {
            self::assertSame($level, Policy::expectedExecutiveLevel($chamber));
            self::assertTrue(Policy::permits(
                ['role' => 'EXECUTIVE', 'level' => $level, 'active' => true],
                $chamber, $this->grants(), true, 'reviewer-id', 'requester-id'
            ), $chamber);
        }
    }

    public function test_ga_approval_must_use_ga_level_not_brand_level(): void
    {
        self::assertTrue(Policy::isExecutiveLevelForChamber('GA', 'GENERAL_AFFAIR'));
        self::assertTrue(Policy::isExecutiveLevelForChamber('GENERAL_AFFAIR', 'GENERAL_AFFAIR'));
        self::assertFalse(Policy::isExecutiveLevelForChamber('BRAND', 'GENERAL_AFFAIR'));
        self::assertFalse(Policy::isExecutiveLevelForChamber('GA', 'BRAND'));
        self::assertTrue(Policy::isExecutiveLevelForChamber('BRAND', 'BRAND'));
    }

    public function test_process_requires_both_current_matrix_and_spatie_permissions(): void
    {
        foreach (array_keys($this->grants()) as $flag) {
            $grants = $this->grants();
            $grants[$flag] = false;
            self::assertFalse(Policy::permits(
                ['role' => 'EXECUTIVE', 'level' => 'HR', 'active' => true],
                'HUMAN_RESOURCE', $grants, true, 'e', 'r'
            ), $flag);
        }
    }

    public function test_admin_requires_default_level_grants_and_separation_of_duties(): void
    {
        $admin = ['role' => 'ADMIN', 'level' => 'DEFAULT', 'active' => true];
        self::assertTrue(Policy::permits($admin, 'PURCHASING', $this->grants(), true, 'admin', 'owner'));
        self::assertFalse(Policy::permits($admin, 'PURCHASING', $this->grants(), true, 'owner', 'owner'));
        self::assertFalse(Policy::permits($admin, 'PURCHASING', [], true, 'admin', 'owner'));
        self::assertFalse(Policy::permits(['role'=>'ADMIN','level'=>'ALL','active'=>true],
            'PURCHASING', $this->grants(), true, 'admin', 'owner'));
    }

    public function test_wrong_role_level_or_unknown_source_denied(): void
    {
        $grants = $this->grants();
        self::assertFalse(Policy::permits(['role'=>'FINANCE','level'=>'HR','active'=>true],
            'HUMAN_RESOURCE', $grants, true, 'a', 'b'));
        self::assertFalse(Policy::permits(['role'=>'EXECUTIVE','level'=>'FINANCE','active'=>true],
            'HUMAN_RESOURCE', $grants, true, 'a', 'b'));
        self::assertFalse(Policy::permits(['role'=>'EXECUTIVE','level'=>'BRAND','active'=>true],
            'EXECUTIVE', $grants, true, 'a', 'b'));
        self::assertFalse(Policy::permits(['role'=>'EXECUTIVE','level'=>'ALL','active'=>true],
            'GENERAL_AFFAIR', $grants, true, 'a', 'b'));
    }
}
