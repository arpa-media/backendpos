<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\PurchasingV2\FundRequestV2V6I05HandoffGate;
use PHPUnit\Framework\TestCase;

/** No DB required: active-cycle Executive -> Finance proof must stay strict. */
final class ErpPdFixV1I05HandoffGateTest extends TestCase
{
    /** @return array{0:array,1:array,2:array} */
    private function validDirectHandoff(): array
    {
        $request = [
            'mode' => 'PENGAJUAN', 'status' => 'FINANCE_REVIEW', 'category_code' => 'PURCHASE',
            'company_code' => 'BKJB', 'source_chamber' => 'HUMAN_RESOURCE', 'lock_version' => 3,
        ];
        $tasks = [
            ['id' => 'TASK_EXEC', 'step_code' => 'EXECUTIVE', 'round_no' => 1, 'status' => 'APPROVED',
                'decision' => 'APPROVE', 'decided_at' => '2026-11-23 09:00:00'],
            ['id' => 'TASK_FIN', 'step_code' => 'FINANCE_REVIEW', 'round_no' => 1, 'status' => 'PENDING',
                'assigned_role' => 'FINANCE', 'assigned_access_level' => 'REVIEWER', 'assigned_user_id' => null,
                'metadata' => ['company_code' => 'BKJB', 'source_chamber' => 'HUMAN_RESOURCE',
                    'origin_executive_event_id' => 'EVT_APPROVE']],
        ];
        $events = [
            ['id' => 'EVT_SUBMIT', 'sequence_no' => 1, 'action_code' => 'SUBMIT',
                'from_status' => 'DRAFT', 'to_status' => 'SUBMITTED'],
            ['id' => 'EVT_APPROVE', 'sequence_no' => 2, 'action_code' => 'EXECUTIVE_APPROVE',
                'from_status' => 'SUBMITTED', 'to_status' => 'EXECUTIVE_APPROVED',
                'metadata' => ['approval_task_id' => 'TASK_EXEC']],
            ['id' => 'EVT_ROUTE', 'sequence_no' => 3, 'action_code' => 'ROUTE_TO_FINANCE',
                'from_status' => 'EXECUTIVE_APPROVED', 'to_status' => 'FINANCE_REVIEW',
                'metadata' => ['approval_task_id' => 'TASK_FIN']],
        ];
        return [$request, $tasks, $events];
    }

    public function test_valid_direct_executive_finance_handoff(): void
    {
        [$request, $tasks, $events] = $this->validDirectHandoff();
        $result = FundRequestV2V6I05HandoffGate::inspect($request, $tasks, $events);
        self::assertTrue($result['ready'], $result['reason']);
        self::assertSame('EXECUTIVE', $result['path']);
    }

    public function test_duplicate_pending_finance_tasks_are_denied(): void
    {
        [$request, $tasks, $events] = $this->validDirectHandoff();
        $tasks[] = [...$tasks[1], 'id' => 'TASK_FIN_DUP'];
        self::assertFalse(FundRequestV2V6I05HandoffGate::inspect($request, $tasks, $events)['ready']);
    }

    public function test_wrong_company_in_finance_task_is_denied(): void
    {
        [$request, $tasks, $events] = $this->validDirectHandoff();
        $tasks[1]['metadata']['company_code'] = 'MDMF';
        self::assertFalse(FundRequestV2V6I05HandoffGate::inspect($request, $tasks, $events)['ready']);
    }

    public function test_unapproved_executive_task_is_denied(): void
    {
        [$request, $tasks, $events] = $this->validDirectHandoff();
        $tasks[0]['status'] = 'PENDING';
        self::assertFalse(FundRequestV2V6I05HandoffGate::inspect($request, $tasks, $events)['ready']);
    }

    public function test_asset_requires_ga_handoff_not_direct_finance(): void
    {
        [$request, $tasks, $events] = $this->validDirectHandoff();
        $request['category_code'] = 'ASSET';
        self::assertFalse(FundRequestV2V6I05HandoffGate::inspect($request, $tasks, $events)['ready']);
    }

    public function test_wrong_finance_assignee_is_denied(): void
    {
        [$request, $tasks, $events] = $this->validDirectHandoff();
        $tasks[1]['assigned_user_id'] = 'SOMEONE_ELSE';
        self::assertFalse(FundRequestV2V6I05HandoffGate::inspect($request, $tasks, $events, 'REVIEWER_USER')['ready']);
    }

    public function test_replayed_old_event_does_not_match_active_version(): void
    {
        [$request, $tasks, $events] = $this->validDirectHandoff();
        $request['lock_version'] = 4;
        self::assertFalse(FundRequestV2V6I05HandoffGate::inspect($request, $tasks, $events)['ready']);
    }
}
