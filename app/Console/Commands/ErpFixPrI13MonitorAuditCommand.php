<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\PurchasingV2\FundRequestV2I13EvidenceReleasePolicy;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only data integrity check; no personal or bank information in stdout. */
final class ErpFixPrI13MonitorAuditCommand extends Command
{
    protected $signature = 'erp-fix-pr:i13-monitor-audit {--company=BKJB : BKJB, MDMF, atau APB}';

    protected $description = 'Read-only audit of release state and private realization documents (I13)';

    public function handle(): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        if (! in_array($company, ['BKJB', 'MDMF', 'APB'], true)) {
            $this->line(json_encode([
                'contract' => 'ERP-FIX-PR-I13', 'mode' => 'READ_ONLY',
                'status' => 'SAFE_STOP', 'reason' => 'INVALID_COMPANY_CODE', 'database_writes' => 0,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return self::FAILURE;
        }

        $required = [
            'pur_v2_requests', 'pur_v2_disbursements',
            'pur_v2_realizations', 'pur_v2_realization_documents',
        ];
        $missing = array_values(array_filter($required, static fn (string $table): bool => ! Schema::hasTable($table)));
        if ($missing !== []) {
            $this->line(json_encode([
                'contract' => 'ERP-FIX-PR-I13', 'mode' => 'READ_ONLY',
                'status' => 'BLOCKED_SCHEMA', 'company_code' => $company,
                'missing_tables' => $missing, 'database_writes' => 0,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return self::FAILURE;
        }

        $statuses = FundRequestV2I13EvidenceReleasePolicy::POST_RELEASE_STATES;
        $hasMatchingRelease = static function (Builder $query): void {
            $query->selectRaw('1')->from('pur_v2_disbursements as pay')
                ->whereColumn('pay.request_id', 'q.id')
                ->whereColumn('pay.company_code', 'q.company_code')
                ->where('pay.status', 'RELEASED');
        };
        $documents = static fn (): Builder => DB::table('pur_v2_realization_documents as evidence')
            ->join('pur_v2_realizations as realization', 'realization.id', '=', 'evidence.realization_id')
            ->join('pur_v2_requests as q', 'q.id', '=', 'realization.request_id')
            ->where('q.company_code', $company)->where('q.mode', 'PENGAJUAN');

        // Historical evidence before a genuine release is an integrity anomaly,
        // never a reason to bypass the I13 server read guard.
        $inconsistent = $documents()->where(static function (Builder $query) use ($statuses, $hasMatchingRelease): void {
            $query->whereNotIn('q.status', $statuses)
                ->orWhereNotExists($hasMatchingRelease);
        })->count();
        $legitimate = $documents()->whereIn('q.status', $statuses)
            ->whereExists($hasMatchingRelease)->count();

        $this->line(json_encode([
            'contract' => 'ERP-FIX-PR-I13', 'mode' => 'READ_ONLY',
            'status' => $inconsistent === 0 ? 'READY_FOR_HTTP_UAT' : 'REVIEW_REQUIRED_DATA',
            'company_code' => $company,
            'post_release_document_rows' => $legitimate,
            'inconsistent_pre_release_document_rows' => $inconsistent,
            'fund_release_policy' => 'POST_RELEASE_STATE_AND_SAME_PT_RELEASED_DISBURSEMENT',
            'http_auth_negative_test_required' => true,
            'database_writes' => 0, 'permission_changes' => 0,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $inconsistent === 0 ? self::SUCCESS : self::FAILURE;
    }
}
