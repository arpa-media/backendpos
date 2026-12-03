<?php

declare(strict_types=1);
namespace App\Services\Cogs\V10;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Shared outlet-row lock serializes V10 and the existing FinanceCogsPostingService::post. */
final class I15LegacyPostingGuard
{
    public function lockOutlet(string $outletId): void
    {
        $row=DB::table('outlets')->where('id',$outletId)->lockForUpdate()->first(['id']);
        if (!$row) throw new DomainException('OUTLET_NOT_FOUND_FOR_FINANCE_LOCK');
    }
    public function assertLegacyPostAllowed(string $outletId,string $from,string $to): void
    {
        // Deployment may install PHP before migration. Keep legacy POS compatible then.
        if (!Schema::hasTable('cogs_v10_i15_hpp_postings')) return;
        $this->lockOutlet($outletId);
        $exists=DB::table('cogs_v10_i15_hpp_postings')
            ->where('outlet_id',$outletId)->where('business_date','>=',$from)
            ->where('business_date','<=',$to)->where('status','POSTED')->exists();
        if ($exists) throw new DomainException('ERP_V10_I15_ALREADY_POSTED_OVERLAPPING_LEGACY_COGS');
    }
    public function assertNoLegacyOverlap(string $outletId,string $date,string $allowedSourceKey): void
    {
        $legacy=DB::table('finance_cogs_postings as p')
            ->join('cogs_calculation_runs as r','r.id','=','p.cogs_calculation_run_id')
            ->where('r.outlet_id',$outletId)->where('r.period_from','<=',$date)
            ->where('r.period_to','>=',$date)->whereIn('p.status',['DRAFT','POSTED'])->exists();
        if ($legacy) throw new DomainException('LEGACY_COGS_DRAFT_OR_POSTED_OVERLAP');
        $general=DB::table('finance_general_postings')->where('outlet_id',$outletId)
            ->where('business_date',$date)->whereIn('status',['DRAFT','POSTED'])
            ->whereIn('source_code',['COGS','HPP_V10'])->where('source_key','<>',$allowedSourceKey)->exists();
        if ($general) throw new DomainException('GENERAL_COGS_SOURCE_ALREADY_EXISTS');
        $direct=DB::table('finance_journal_entries')->where('outlet_id',$outletId)
            ->where('business_date',$date)->whereIn('status',['DRAFT','POSTED'])
            ->whereIn('source_type',['COGS','HPP','HPP_V10'])->whereNull('reversal_of_journal_id')->exists();
        if ($direct) throw new DomainException('DIRECT_COGS_JOURNAL_ALREADY_EXISTS');
    }
}
