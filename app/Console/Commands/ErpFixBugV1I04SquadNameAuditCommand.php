<?php

namespace App\Console\Commands;

use App\Support\HumanResource\ErpFixBugV1I04SquadName as Names;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ErpFixBugV1I04SquadNameAuditCommand extends Command
{
    protected $signature = 'erp:fix-bug:i04-squad-name-audit';
    protected $description = 'Read-only identity coverage for HR attendance display; aggregate counts only';

    public function handle(): int
    {
        $result = ['contract' => 'ERP-FIX-BUG-V1-I04-ATTENDANCE-SQUAD-NAME', 'mode' => 'READ_ONLY', 'database_writes' => 0];
        if (! Names::available() || ! Schema::hasTable('employees')) {
            $this->line(json_encode($result + ['status' => 'SCHEMA_MISSING'], JSON_PRETTY_PRINT));
            return self::FAILURE;
        }
        $query = DB::table('employees as e');
        Names::attach($query);
        $status = Names::status();
        $counts = $query->selectRaw("{$status} AS identity_status, COUNT(*) AS row_count")->groupByRaw($status)->get()->mapWithKeys(fn ($r) => [(string) $r->identity_status => (int) $r->row_count])->all();
        $result['employee_identity_counts'] = $counts;
        if (Schema::hasTable('HR_attendances') && Schema::hasTable('users')) {
            $attendance = DB::table('HR_attendances as a')->leftJoin('employees as e', 'e.id', '=', 'a.employee_id')->leftJoin('users as u', 'u.id', '=', 'a.user_id');
            Names::attach($attendance, true);
            $status = Names::status(true);
            $result['attendance_identity_counts'] = $attendance->selectRaw("{$status} AS identity_status, COUNT(*) AS row_count")->groupByRaw($status)->get()->mapWithKeys(fn ($r) => [(string) $r->identity_status => (int) $r->row_count])->all();
        }
        $this->line(json_encode($result + ['status' => 'AUDIT_COMPLETE_RUNTIME_UAT_PENDING'], JSON_PRETTY_PRINT));
        return self::SUCCESS;
    }
}
