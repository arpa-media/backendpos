<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** C03: compare frozen reconciliation with current canonical POS + closing evidence.
 * No GL writes, no refresh, no device completeness claim. Do not call on reversal.
 */
final class FinancePosFreshnessC03
{
    public function __construct(private readonly FinanceReconciliationSourceService $source) {}

    public static function compare(object $r, array $current): array
    {
        $stored = (string) ($r->source_fingerprint ?? '');
        $actual = (string) ($current['source_fingerprint'] ?? '');
        $issues = [];
        if (!preg_match('/^[a-f0-9]{64}$/D', $stored) || !preg_match('/^[a-f0-9]{64}$/D', $actual)) {
            $issues[] = 'FINGERPRINT_UNVERIFIED';
        } elseif (!hash_equals($stored, $actual)) {
            $issues[] = 'POS_OR_CLOSING_CHANGED';
        }
        foreach (['company_code','outlet_id','business_date'] as $key) {
            if (trim((string) ($r->$key ?? '')) === '' || (string) $r->$key !== (string) ($current[$key] ?? '')) {
                $issues[] = strtoupper($key).'_CHANGED';
            }
        }
        if ((string) ($r->overhandle_report_id ?? '') !== (string) ($current['overhandle']['report_id'] ?? '')) {
            $issues[] = 'CLOSING_REPORT_CHANGED';
        }
        return ['status'=>$issues ? 'STALE_OR_UNVERIFIED' : 'CURRENT', 'issues'=>$issues,
            'reconciliation_id'=>(string) ($r->id ?? ''), 'company_code'=>(string) ($r->company_code ?? ''),
            'outlet_id'=>(string) ($r->outlet_id ?? ''), 'business_date'=>(string) ($r->business_date ?? ''),
            'stored_fingerprint'=>$stored, 'current_fingerprint'=>$actual,
            'current_pos_total'=>$current['cashier_summary']['pos_total'] ?? null,
            'current_transaction_count'=>$current['cashier_summary']['transaction_count'] ?? null];
    }

    public function inspect(object $r): array
    {
        return self::compare($r, $this->source->build((string)$r->outlet_id, (string)$r->business_date));
    }

    public function assertCurrent(object $r): void
    {
        $e = $this->inspect($r);
        if ($e['status'] !== 'CURRENT') {
            throw new InvalidArgumentException('C03 SOURCE STALE: POS/VOID/Closing atau scope berubah. '.$e['business_date'].
                ' / '.$e['reconciliation_id'].'. '.implode(', ', $e['issues']).
                '. DRAFT: hapus draft terkait lalu Refresh Source dan review Actual. POSTED: review Finance untuk adjustment/reversal terkontrol; jangan posting ulang.');
        }
    }

    public function assertById(string $id, string $company, string $outlet, string $date, ?string $expectedFingerprint = null): void
    {
        $r = DB::table('finance_reconciliations')->where('id',$id)->first();
        if (!$r || (string)$r->company_code !== $company || (string)$r->outlet_id !== $outlet || (string)$r->business_date !== $date) {
            throw new InvalidArgumentException('C03: lineage Reconciliation PT/outlet/business date tidak cocok atau hilang.');
        }
        if ($expectedFingerprint !== null && !hash_equals((string)$r->source_fingerprint, $expectedFingerprint)) {
            throw new InvalidArgumentException('C03: fingerprint link Reconciliation berubah.');
        }
        $this->assertCurrent($r);
    }

    // Legacy GP source codes. Native I11/I12 retain their separate domain callbacks.
    public function assertLegacyGp(object $g): void
    {
        $code = (string) $g->source_code;
        if (!in_array($code,['RECONCILIATION','SETTLEMENT'],true)) return;
        $meta = json_decode((string)$g->metadata,true);
        if (!is_array($meta)) throw new InvalidArgumentException('C03: metadata GP legacy tidak valid.');
        if ($code === 'RECONCILIATION') {
            $this->assertById((string)($meta['source_identity'] ?? ''),(string)$g->company_code,(string)$g->outlet_id,(string)$g->business_date);
            return;
        }
        $ids = !empty($meta['bulk']) ? ($meta['source_ids'] ?? []) : [$meta['settlement_source_id'] ?? ''];
        if (!is_array($ids) || !$ids || count($ids)>100) throw new InvalidArgumentException('C03: lineage Settlement legacy tidak lengkap.');
        $seen=[];
        foreach (array_unique($ids) as $id) {
            $s=DB::table('finance_settlement_sources')->where('id',(string)$id)->first();
            if (!$s || (string)$s->company_code !== (string)$g->company_code || (string)$s->outlet_id !== (string)$g->outlet_id || (string)$s->business_date !== (string)$g->business_date) {
                throw new InvalidArgumentException('C03: lineage source Settlement legacy tidak cocok.');
            }
            if (!isset($seen[$s->reconciliation_id])) {
                $this->assertById((string)$s->reconciliation_id,(string)$s->company_code,(string)$s->outlet_id,(string)$s->business_date);
                $seen[$s->reconciliation_id]=true;
            }
        }
    }
}
