<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;

/**
 * F15-A local-only single GP writer pilot. Reuses F03-HF06's locked,
 * SHA-verified, transaction-revalidated PT journal writer and period control.
 * Source allowlist is extended by separate F15-A-HF01..HF04 LOCAL-only
 * opt-ins; never a blanket permission to write legacy or production GL.
 */
final class FinanceF15ALocalGpWriterService
{
    public function __construct(private readonly FinanceF03Hf06StagingPtWriter $writer) {}

    public function laneStatus(): array
    {
        $connection = DB::connection();
        $environment = (string) app()->environment();
        $host = strtolower(trim((string) $connection->getConfig('host')));
        $database = (string) $connection->getDatabaseName();
        $optIn = config('finance_f15a.enabled', false) === true;
        $local = $environment === 'local' && $database === 'pos_jaya'
            && $connection->getDriverName() === 'mysql'
            && in_array($host, ['127.0.0.1','localhost','::1'], true);
        $pettyEnabled = $optIn && $local
            && config('finance_f15a_hf01.petty_cash_enabled', false) === true;
        $salesSettlementEnabled = $optIn && $local
            && config('finance_f15a_hf02.sales_settlement_enabled', false) === true;
        $payrollPurchasingEnabled = $optIn && $local
            && config('finance_f15a_hf03.payroll_purchasing_enabled', false) === true;
        $stockHppEnabled = $optIn && $local
            && config('finance_f15a_hf04.stock_hpp_enabled', false) === true;
        $i20DummyEnabled = $optIn && $local
            && config('finance_f15a_hf07_hf01.i20_dummy_enabled', false) === true;
        return [
            'enabled' => $optIn && $local,
            'petty_cash_domain_enabled' => $pettyEnabled,
            'sales_settlement_domain_enabled' => $salesSettlementEnabled,
            'payroll_purchasing_domain_enabled' => $payrollPurchasingEnabled,
            'stock_hpp_domain_enabled' => $stockHppEnabled,
            'i20_dummy_enabled' => $i20DummyEnabled,
            'opt_in_configured' => $optIn,
            'environment_is_local' => $environment === 'local',
            'database_is_local_pos_jaya' => $database === 'pos_jaya',
            'mysql_loopback' => $connection->getDriverName() === 'mysql'
                && in_array($host, ['127.0.0.1','localhost','::1'], true),
            'scope' => 'F12C_MANUAL'.($pettyEnabled ? '_I18_PETTY_CASH' : '')
                .($salesSettlementEnabled ? '_I11_SALES_I12_SETTLEMENT' : '')
                .($payrollPurchasingEnabled ? '_I13_PAYROLL_I14_PURCHASING' : '')
                .($stockHppEnabled ? '_I16_GR_I17_HPP' : '')
                .($i20DummyEnabled ? '_I20B_C_D_DUMMY' : ''),
            'i15_intercompany_local_callback_armed' => false,
            'i16_i17_local_callback_armed' => $stockHppEnabled,
            'production_writer_switched' => false,
            'domain_callbacks_switched' => false,
            'i18_local_callback_armed' => $pettyEnabled,
            'i11_i12_local_callback_armed' => $salesSettlementEnabled,
            'i13_i14_local_callback_armed' => $payrollPurchasingEnabled,
            'period_approval_required' => true,
            'source' => 'FINANCE_F15A_LOCAL_ENABLED',
            'message' => $optIn && $local
                ? 'Uji POST dan UNPOST jurnal manual V11 tersedia pada database lokal.'
                : 'Pilot lokal belum aktif. Atur APP_ENV=local dan FINANCE_F15A_LOCAL_ENABLED=true pada MySQL loopback pos_jaya, lalu php artisan optimize:clear.',
        ];
    }

    public function isActive(): bool { return $this->laneStatus()['enabled']; }

    public function assertNoLegacyJournalWriter(): void
    {
        if ($this->isActive()) {
            throw new InvalidArgumentException(
                'F15-A: penulisan jurnal legacy diblokir pada lane lokal V11. Gunakan General Posting native yang memenuhi syarat.'
            );
        }
    }

    /**
     * F15-A-HF07: exact, read-only readiness preview for the SAME allowlist
     * and F03-HF06 period/snapshot/typed-domain checks used by POST/UNPOST.
     * This method does not unlock I15/APB, repost v2+, or production traffic.
     */
    public function preflight(string $id, string $action = 'post', ?string $reversalDate = null): array
    {
        $action = strtolower(trim($action));
        if (!in_array($action, ['post', 'reverse'], true)) {
            throw new InvalidArgumentException('Preflight hanya menerima post atau reverse.');
        }
        $this->assertActive();
        $gp = $this->eligible($id, $action === 'post' ? 'DRAFT' : 'POSTED');
        $domain = $this->domainOptions($gp);
        $i20V2 = !empty($domain['f15a_hf07_hf01_i20_dummy']) && (int)$gp->posting_version === 1;
        if ($action === 'post' && (int)$gp->posting_version !== 0 && !$i20V2) {
            throw new InvalidArgumentException('POST ulang hanya didukung untuk GP I20B/C/D dummy yang sudah direversal tepat satu kali.');
        }
        if ($action === 'reverse' && (int)$gp->posting_version !== 1
            && !(!empty($domain['f15a_hf07_hf01_i20_dummy']) && (int)$gp->posting_version === 2)) {
            throw new InvalidArgumentException('UNPOST hanya untuk jurnal lokal versi 1, atau I20 dummy versi 2.');
        }
        $opts = ['posting' => $id, 'expected_db' => 'pos_jaya', 'allow_local_pos_jaya' => true]
            + $domain;
        if ($action === 'reverse') {
            if (!$reversalDate || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $reversalDate)) {
                throw new InvalidArgumentException('Preview reversal membutuhkan tanggal YYYY-MM-DD.');
            }
            $opts['journal_date'] = $reversalDate;
        }
        $plan = $this->writer->plan((string)$gp->company_code, $action, $opts);
        return [
            'contract' => 'ERP-FIX-FINANCE-F15-A-HF07', 'mode' => 'LOCAL_READ_ONLY_GP_PREFLIGHT',
            'general_posting_id' => (string)$gp->id, 'company_code' => (string)$gp->company_code,
            'action' => $action, 'source_code' => (string)$gp->source_code,
            'status' => ($plan['blockers'] ?? []) === []
                && ($plan['status'] ?? '') === 'LOCAL_PLAN_READY_NOT_APPLIED'
                ? 'ELIGIBLE_FOR_EXPLICIT_LOCAL_ACTION' : 'BLOCKED',
            'blockers' => $plan['blockers'] ?? [],
            'plan_sha256' => $plan['plan_sha256'] ?? null,
            'plan_status' => $plan['status'] ?? 'UNKNOWN',
            'approval_and_http_permission_still_required' => true,
            'does_not_execute_action' => true, 'database_writes' => 0,
            'production_writer_armed' => false,
        ];
    }

    public function postOne(string $id, ?string $actorId, ?string $expectedFingerprint): array
    {
        $this->assertActive();
        if (!$actorId || !$expectedFingerprint || !preg_match('/^[a-f0-9]{64}$/iD',$expectedFingerprint)) {
            throw new InvalidArgumentException('Aktor dan fingerprint draft wajib untuk POST lokal. Muat ulang daftar terlebih dahulu.');
        }
        $gp = $this->eligible($id, 'DRAFT');
        $domain = $this->domainOptions($gp);
        if ((int) $gp->posting_version !== 0
            && !(!empty($domain['f15a_hf07_hf01_i20_dummy']) && (int)$gp->posting_version === 1)) {
            throw new InvalidArgumentException('Pilot POST ulang hanya untuk I20 dummy V1 yang telah direversal dan lulus F03 V2 proof.');
        }
        if (!hash_equals((string) $gp->source_fingerprint, $expectedFingerprint)) {
            throw new InvalidArgumentException('Draft berubah setelah ditampilkan. Muat ulang sebelum POST.');
        }
        $opts = ['posting' => $id, 'expected_db' => 'pos_jaya', 'allow_local_pos_jaya' => true]
            + $domain;
        $plan = $this->writer->plan((string) $gp->company_code, 'post', $opts);
        $this->assertPlanReady($plan);
        $result = $this->writer->apply((string) $gp->company_code, 'post',
            $opts + ['approval'=>'F15A-LOCAL-POST-'.(string)$gp->posting_no],
            (string)$plan['plan_sha256'], 'POST_LOCAL_POS_JAYA_PT_JOURNAL_ONLY', $actorId);
        return ['id'=>$id,'status'=>'POSTED','posting_version'=>(int)$result['posting_version'],
            'journal_entry_id'=>$result['journal_entry_id'], 'journal_no'=>$result['journal_no'],
            'idempotent'=>false,'ledger_system'=>'PT_V11_LOCAL_TEST','test_only'=>true];
    }

    public function reopen(string $id, string $reason, ?string $actorId, string $journalDate): void
    {
        $this->assertActive();
        if (!$actorId || mb_strlen(trim($reason)) < 10 || mb_strlen(trim($reason)) > 180) {
            throw new InvalidArgumentException('Aktor dan alasan UNPOST lokal 10–180 karakter wajib.');
        }
        $gp = $this->eligible($id, 'POSTED');
        $domain = $this->domainOptions($gp);
        if ((int) $gp->posting_version !== 1
            && !(!empty($domain['f15a_hf07_hf01_i20_dummy']) && (int)$gp->posting_version === 2)) {
            throw new InvalidArgumentException('UNPOST hanya untuk versi 1 atau I20 dummy versi 2.');
        }
        $opts = ['posting'=>$id,'journal_date'=>$journalDate,'expected_db'=>'pos_jaya',
            'allow_local_pos_jaya'=>true] + $domain;
        $plan = $this->writer->plan((string)$gp->company_code,'reverse',$opts);
        $this->assertPlanReady($plan);
        $this->writer->apply((string)$gp->company_code,'reverse',
            $opts + ['approval'=>trim($reason)],(string)$plan['plan_sha256'],
            'REVERSE_LOCAL_POS_JAYA_PT_JOURNAL_ONLY',$actorId);
    }

    private function eligible(string $id, string $status): object
    {
        if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD',$id)) {
            throw new InvalidArgumentException('ULID General Posting tidak valid.');
        }
        $gp=DB::table('finance_general_postings')->where('id',$id)->first();
        if (!$gp || !in_array((string)$gp->company_code,['BKJB','MDMF'],true)
            || (string)$gp->status !== $status) {
            throw new InvalidArgumentException('General Posting tidak ada, bukan milik BKJB/MDMF, atau status tidak sesuai.');
        }
        $meta=json_decode((string)$gp->metadata,true);
        $manual = is_array($meta) && ($meta['posting_mode']??'')==='V11_NATIVE_SNAPSHOT'
            && strtoupper((string)($meta['source_module']??''))==='MANUAL_JOURNAL'
            && strtoupper((string)$gp->source_code)==='ERP11_MANUAL';
        $petty = is_array($meta) && ($meta['posting_mode']??'')==='V11_NATIVE_SNAPSHOT'
            && strtoupper((string)($meta['source_module']??''))==='PETTY_CASH'
            && strtoupper((string)$gp->source_code)==='ERP11_PETTY_CASH'
            && config('finance_f15a_hf01.petty_cash_enabled', false) === true;
        $sales = is_array($meta) && ($meta['posting_mode']??'')==='V11_NATIVE_SNAPSHOT'
            && strtoupper((string)($meta['source_module']??''))==='PENJUALAN'
            && strtoupper((string)$gp->source_code)==='ERP11_PENJUALAN'
            && config('finance_f15a_hf02.sales_settlement_enabled', false) === true;
        $settlement = is_array($meta) && ($meta['posting_mode']??'')==='V11_NATIVE_SNAPSHOT'
            && strtoupper((string)($meta['source_module']??''))==='SETTLEMENT'
            && strtoupper((string)$gp->source_code)==='ERP11_SETTLEMENT'
            && config('finance_f15a_hf02.sales_settlement_enabled', false) === true;
        $payroll = is_array($meta) && ($meta['posting_mode']??'')==='V11_NATIVE_SNAPSHOT'
            && ($meta['source_module']??'')==='PAYROLL' && $gp->source_code==='ERP11_PAYROLL'
            && str_starts_with((string)($meta['source_identity']??''),'ERP_F15A_HF03_I13:')
            && config('finance_f15a_hf03.payroll_purchasing_enabled',false)===true;
        $purchasing = is_array($meta) && ($meta['posting_mode']??'')==='V11_NATIVE_SNAPSHOT'
            && ($meta['source_module']??'')==='BIAYA' && $gp->source_code==='ERP11_BIAYA'
            && str_starts_with((string)($meta['source_identity']??''),'ERP_F15A_HF03_I14:')
            && config('finance_f15a_hf03.payroll_purchasing_enabled',false)===true;
        $stock = is_array($meta) && ($meta['posting_mode']??'')==='V11_NATIVE_SNAPSHOT'
            && ($meta['source_module']??'')==='OUTLET_SHOPPING' && $gp->source_code==='ERP11_OUTLET_SHOP'
            && (bool)preg_match('/^ERP_F11_I16:GR_ACCRUAL:[0-9A-HJKMNP-TV-Z]{26}$/D',(string)($meta['source_identity']??''))
            && config('finance_f15a_hf04.stock_hpp_enabled',false)===true;
        $hpp = is_array($meta) && ($meta['posting_mode']??'')==='V11_NATIVE_SNAPSHOT'
            && ($meta['source_module']??'')==='HPP' && $gp->source_code==='ERP11_HPP'
            && (bool)preg_match('/^ERP_F10_I17:(COGS|VARIANCE|SPOIL):[0-9A-HJKMNP-TV-Z]{26}$/D',(string)($meta['source_identity']??''))
            && config('finance_f15a_hf04.stock_hpp_enabled',false)===true;
        $i20Dummy = is_array($meta) && ($meta['posting_mode']??'')==='V11_NATIVE_SNAPSHOT'
            && config('finance_f15a_hf07_hf01.i20_dummy_enabled',false)===true
            && ((($meta['source_module']??'')==='BIAYA' && $gp->source_code==='ERP11_BIAYA'
                && (bool)preg_match('/^ERP_RA_I20(B:PO_ACCRUAL|D:ADVANCE_CLEARING):[0-9A-HJKMNP-TV-Z]{26}$/D',
                    (string)($meta['source_identity']??'')))
                || (($meta['source_module']??'')==='TRANSFER' && $gp->source_code==='ERP11_TRANSFER'
                    && (bool)preg_match('/^ERP_RA_I20C:PREPAYMENT_TRANSFER:[0-9A-HJKMNP-TV-Z]{26}$/D',
                        (string)($meta['source_identity']??''))));
        if ((!$manual && !$petty && !$sales && !$settlement && !$payroll && !$purchasing && !$stock && !$hpp && !$i20Dummy)
            || !str_starts_with((string)$gp->source_key,'ERP11:')) {
            throw new InvalidArgumentException('Pilot lokal menerima Manual/I11–I14/I16/I17/I18; I20B/C/D hanya dengan opt-in dummy HF07-HF01. I15/APB/I10/repost tidak didukung.');
        }
        if (DB::table('finance_general_posting_journals')->where('general_posting_id',$id)->exists()) {
            throw new InvalidArgumentException('GP memiliki histori jurnal legacy; jalur PT tidak boleh digunakan bersama.');
        }
        $domain=app(FinanceF03Hf03PtDomainJournalAdapter::class)->inspect((string)$gp->company_code,$id);
        if ((($manual || $i20Dummy) && $domain['domain_sources'] !== [])
            || ($petty && (count($domain['domain_sources']) !== 1
                || $domain['domain_sources'][0]['module'] !== 'I18'))
            || ($sales && (count($domain['domain_sources']) !== 1
                || $domain['domain_sources'][0]['module'] !== 'I11'))
            || ($settlement && (count($domain['domain_sources']) !== 1
                || $domain['domain_sources'][0]['module'] !== 'I12'))
            || ($payroll && (count($domain['domain_sources']) !== 1
                || $domain['domain_sources'][0]['module'] !== 'I13'))
            || ($purchasing && (count($domain['domain_sources']) !== 1
                || $domain['domain_sources'][0]['module'] !== 'I14'))
            || ($stock && (count($domain['domain_sources']) !== 1
                || $domain['domain_sources'][0]['module'] !== 'I16'))
            || ($hpp && (count($domain['domain_sources']) !== 1
                || $domain['domain_sources'][0]['module'] !== 'I17'))
            || $domain['findings'] !== []) {
            throw new InvalidArgumentException('GP membutuhkan callback domain atau memiliki temuan lineage; tidak boleh dipost lewat pilot manual.');
        }
        if ($i20Dummy) {
            app(FinanceF15AHf07Hf01I20DummyEvidenceService::class)
                ->inspect($gp, $status === 'DRAFT' ? 'post' : 'reverse');
        }
        if (!Schema::hasTable('finance_pt_general_posting_links')) {
            throw new LogicException('Tabel PT GP link belum tersedia.');
        }
        return $gp;
    }

    private function assertActive(): void
    {
        if (!$this->isActive()) {
            throw new InvalidArgumentException('Lane writer F15-A hanya tersedia pada local MySQL loopback pos_jaya dengan opt-in eksplisit.');
        }
    }

    /** Identical opt-in routing for preview, POST and reversal. */
    private function domainOptions(object $gp): array
    {
        $sourceCode = (string)$gp->source_code;
        if (in_array($sourceCode, ['ERP11_BIAYA','ERP11_TRANSFER'], true)) {
            $meta = json_decode((string)$gp->metadata, true);
            $identity = (string)($meta['source_identity'] ?? '');
            if (str_starts_with($identity,'ERP_RA_I20B:')
                || str_starts_with($identity,'ERP_RA_I20C:')
                || str_starts_with($identity,'ERP_RA_I20D:')) {
                return ['f15a_hf07_hf01_i20_dummy' => true];
            }
        }
        return match ($sourceCode) {
            'ERP11_PETTY_CASH' => ['f15a_hf01_domain' => true],
            'ERP11_PENJUALAN', 'ERP11_SETTLEMENT' => ['f15a_hf02_domain' => true],
            'ERP11_PAYROLL', 'ERP11_BIAYA' => ['f15a_hf03_domain' => true],
            'ERP11_OUTLET_SHOP', 'ERP11_HPP' => ['f15a_hf04_domain' => true],
            default => [],
        };
    }

    private function assertPlanReady(array $plan): void
    {
        if (($plan['blockers']??[]) !== [] || ($plan['status']??'')!=='LOCAL_PLAN_READY_NOT_APPLIED') {
            throw new InvalidArgumentException('Posting lokal belum bisa dilakukan: '.implode(', ',(array)($plan['blockers']??['PERIOD_OR_SNAPSHOT_NOT_READY'])));
        }
    }
}
