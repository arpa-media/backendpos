<?php

namespace App\Services\Finance;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/** Per-PT accounting reconciliation: read-only, with explicit not-testable states. */
final class FinanceF14BClosingParityService
{
    private const COMPANIES = ['BKJB', 'MDMF', 'APB'];
    private const PL_TYPES = ['REVENUE', 'COGS', 'EXPENSE', 'OTHER_INCOME', 'OTHER_EXPENSE'];

    public function __construct(
        private readonly FinanceF14TrialBalanceService $trial,
        private readonly FinanceF13WorksheetService $worksheet,
    ) {}

    public function report(array $filters): array
    {
        $scope = strtoupper(trim((string) ($filters['company'] ?? 'ALL')));
        // ERP-FZ13:MARKING-PARITY — use the report's exact marking scope.
        // Filtering changes the analytical view only; it never edits a journal.
        $marking = strtoupper(trim((string) ($filters['marking'] ?? 'ALL')));
        $from = (string) ($filters['date_from'] ?? '');
        $to = (string) ($filters['date_to'] ?? '');
        if (!in_array($scope, [...self::COMPANIES, 'ALL'], true)
            || !in_array($marking, ['ALL', 'MARKING', 'UNMARKING'], true)
            || !$this->dateValid($from) || !$this->dateValid($to) || $from > $to) {
            throw new InvalidArgumentException('PT, marking atau rentang tanggal tidak valid.');
        }
        $period = substr($to, 0, 7);
        $companies = $scope === 'ALL' ? self::COMPANIES : [$scope];
        $results = [];
        foreach ($companies as $company) {
            $results[] = $this->checkCompany($company, $from, $to, $marking);
        }
        $hasPosted = array_sum(array_column($results, 'posted_journals')) > 0;
        $allArithmeticPass = $hasPosted && count(array_filter($results,
            static fn (array $company): bool => !$company['arithmetic_pass'])) === 0;
        return [
            'contract' => 'ERP-FIX-FINANCE-F14-B',
            'mode' => 'READ_ONLY_ACCOUNTING_PARITY',
            'status' => !$hasPosted ? 'NO_POSTED_PT_JOURNALS_NOT_TESTABLE'
                : ($allArithmeticPass ? 'ARITHMETIC_PARITY_PASS_SIGNOFF_PENDING' : 'ACCOUNTING_PARITY_REVIEW_REQUIRED'),
            'company' => $scope,
            'marking' => $marking,
            'date_from' => $from,
            'date_to' => $to,
            'period_ym' => $period,
            'companies' => $results,
            'cutover' => [
                'ready' => false,
                'writer' => 'LEGACY_UNCHANGED',
                'gl_consumer' => 'LEGACY_UNCHANGED',
                'pt_callback_dispatch' => 'NOT_CERTIFIED',
                'gate' => 'LOCKED_IN_SOURCE',
                'why' => 'Jalur penulisan dan pembacaan aktif belum dipindah secara atomik ke jurnal V11; audit tidak mengubah gate.',
                'required_next' => [
                    'Selesaikan integrasi single writer GP, callback domain I11–I18, pembaca I12/I17, dan GL/report pada jalur V11 yang sama.',
                    'Uji POST, reversal, period lock dan penolakan Spatie HTTP dengan jurnal riil pada lingkungan lokal yang memiliki backup.',
                    'Rekonsiliasi saldo awal, penutupan tahun, Trial Balance, laba rugi, neraca dan arus kas per PT; minta persetujuan Finance Controller dan DBA.',
                ],
            ],
            'accounting_certified' => false,
            'legacy_included' => false,
            'draft_included' => false,
            'database_writes' => 0,
            'gl_posted' => false,
        ];
    }

    private function checkCompany(string $company, string $from, string $to, string $marking): array
    {
        $tb = $this->trial->report(['scope' => 'PT:'.$company, 'marking' => $marking,
            'date_from' => $from, 'date_to' => $to]);
        $posted = (int) $tb['posted_journals'];
        $period = $tb['period_evidence']['companies'][0] ?? null;
        $hasPeriod = (bool) ($period['evidence_present'] ?? false);
        $checks = [
            $this->check('posted_fixture', 'Jurnal PT V11 POSTED tersedia',
                $posted === 0 ? 'NOT_TESTABLE' : 'PASS',
                $posted === 0 ? 'Belum ada jurnal POSTED; lima GP DRAFT tidak boleh dihitung sebagai laporan.' : $posted.' jurnal POSTED tersedia.'),
            $this->check('period_evidence', 'Kontrol periode '.$tb['period_evidence']['period_ym'],
                !$hasPeriod ? 'PENDING' : (($period['is_locked'] ?? false) ? 'REVIEW' : 'PASS'),
                !$hasPeriod ? 'Belum ada catatan status periode untuk PT ini.'
                    : (($period['is_locked'] ?? false) ? 'Periode terkunci; posting baru harus ditolak.' : 'Periode tercatat terbuka; otorisasi POST tetap terpisah.')),
            $this->check('trial_balance', 'Neraca saldo dan jurnal per PT',
                $posted === 0 ? 'NOT_TESTABLE' : ((!empty($tb['journal_findings']) || in_array(false, $tb['checks'] ?? [], true)) ? 'FAIL' : 'PASS'),
                $posted === 0 ? 'Perlu data jurnal yang benar-benar POSTED.' : 'Memeriksa saldo awal, mutasi, saldo akhir serta header terhadap baris.'),
        ];
        $evidence = ['trial_balance_status' => $tb['status'], 'posted_journals' => $posted,
            'period_posted_journals' => (int) $tb['period_posted_journals'],
            'period' => $period, 'journal_findings' => $tb['journal_findings'],
            'trial_balance_totals' => $tb['totals'], 'profit_loss' => null,
            'balance_sheet' => null, 'cash_flow' => null];

        if ($posted === 0) {
            foreach (['profit_loss' => 'Laba rugi ↔ neraca saldo',
                'balance_sheet' => 'Neraca ↔ akun neraca saldo',
                'cash_flow' => 'Arus kas ↔ kas/bank neraca saldo'] as $code => $label) {
                $checks[] = $this->check($code, $label, 'NOT_TESTABLE', 'Tidak menganggap angka nol sebagai paritas yang lulus.');
            }
        } else {
            $this->compareWorksheets($company, $from, $to, $marking, $tb, $checks, $evidence);
        }
        $checks[] = $this->check('opening_signoff', 'Saldo awal dan bukti peralihan', 'PENDING',
            'Butuh saldo awal historis per PT dan persetujuan tertulis; keseimbangan saja tidak cukup.');
        $checks[] = $this->check('year_end', 'Penutupan laba dan laba ditahan', 'PENDING',
            'Perlu bukti jurnal penutup dan carry-forward tahun sebelumnya yang disetujui.');
        $checks[] = $this->check('approval', 'Persetujuan Finance Controller / DBA', 'PENDING',
            'Belum ada signoff yang dapat diverifikasi oleh pemeriksaan ini.');

        $arithmetic = $posted > 0 && count(array_filter($checks, static fn (array $c): bool =>
            in_array($c['code'], ['trial_balance', 'profit_loss', 'balance_sheet', 'cash_flow'], true)
                && $c['status'] !== 'PASS')) === 0;
        return ['company_code' => $company, 'status' => $posted === 0 ? 'NO_POSTED_PT_JOURNALS_NOT_TESTABLE'
                : ($arithmetic ? 'ARITHMETIC_PASS_SIGNOFF_PENDING' : 'PARITY_REVIEW_REQUIRED'),
            'posted_journals' => $posted, 'arithmetic_pass' => $arithmetic, 'accounting_certified' => false,
            'checks' => $checks, 'evidence' => $evidence];
    }

    private function compareWorksheets(string $company, string $from, string $to, string $marking,
        array $tb, array &$checks, array &$evidence): void
    {
        $priorFrom = (new DateTimeImmutable($from))->modify('-1 year')->format('Y-m-d');
        $priorTo = (new DateTimeImmutable($to))->modify('-1 year')->format('Y-m-d');
        $common = ['scope' => 'PT:'.$company, 'marking' => $marking];
        $types = [];
        foreach ($tb['rows'] as $account) {
            $type = strtoupper((string) $account['account_type']);
            $types[$type]['period_dr'] = ($types[$type]['period_dr'] ?? 0) + $this->cents($account['period_debit']);
            $types[$type]['period_cr'] = ($types[$type]['period_cr'] ?? 0) + $this->cents($account['period_credit']);
            $types[$type]['closing_dr'] = ($types[$type]['closing_dr'] ?? 0) + $this->cents($account['closing_debit']);
            $types[$type]['closing_cr'] = ($types[$type]['closing_cr'] ?? 0) + $this->cents($account['closing_credit']);
        }
        try {
            $pl = $this->worksheet->report('profit-loss', $common + [
                'date_from'=>$from, 'date_to'=>$to, 'compare_from'=>$priorFrom,
                'compare_to'=>$priorTo, 'date_basis'=>'JOURNAL']);
            $profit = 0;
            foreach (self::PL_TYPES as $type) {
                $dr = $types[$type]['period_dr'] ?? 0;
                $cr = $types[$type]['period_cr'] ?? 0;
                $profit += $cr-$dr;
            }
            // Every debit subtracts from profit, every credit adds to it.
            $reported = $this->cents($pl['summary']['current']['net_profit'] ?? '0');
            $match = abs($profit-$reported) <= 1;
            $evidence['profit_loss'] = ['trial_profit'=>$this->amount($profit),
                'worksheet_profit'=>$this->amount($reported), 'difference'=>$this->amount($profit-$reported)];
            $checks[] = $this->check('profit_loss','Laba rugi ↔ neraca saldo',
                $match ? 'PASS' : 'FAIL', $match ? 'Laba/rugi periode cocok (basis tanggal jurnal).'
                    : 'Selisih laba rugi antara mutasi akun dan worksheet harus ditelusuri.');
        } catch (Throwable $e) {
            $checks[] = $this->check('profit_loss', 'Laba rugi ↔ neraca saldo', 'NOT_TESTABLE',
                'Pembaca worksheet gagal: '.$e->getMessage());
        }
        try {
            $asOfPrior = (new DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d');
            $bs = $this->worksheet->report('balance-sheet', $common + [
                'as_of'=>$to, 'compare_as_of'=>$asOfPrior]);
            $s = $bs['summary']['current'];
            $asset = ($types['ASSET']['closing_dr'] ?? 0)-($types['ASSET']['closing_cr'] ?? 0);
            $liability = ($types['LIABILITY']['closing_cr'] ?? 0)-($types['LIABILITY']['closing_dr'] ?? 0);
            $equity = ($types['EQUITY']['closing_cr'] ?? 0)-($types['EQUITY']['closing_dr'] ?? 0);
            $a = $this->cents($s['assets']);$l = $this->cents($s['liabilities']);
            $e = $this->cents($s['equity'])-$this->cents($s['current_earnings']);
            $match = abs($asset-$a)<=1 && abs($liability-$l)<=1 && abs($equity-$e)<=1
                && (bool) ($s['balanced'] ?? false);
            $evidence['balance_sheet'] = ['trial_assets'=>$this->amount($asset),
                'trial_liabilities'=>$this->amount($liability), 'trial_equity'=>$this->amount($equity),
                'worksheet_assets'=>(string)$s['assets'], 'worksheet_liabilities'=>(string)$s['liabilities'],
                'worksheet_equity_excluding_current_profit'=>$this->amount($e),
                'worksheet_balance_check'=>(string)$s['balance_check']];
            $checks[] = $this->check('balance_sheet','Neraca ↔ akun neraca saldo',
                $match ? 'PASS' : 'FAIL', $match ? 'Akun cocok dan aset = kewajiban + ekuitas (termasuk laba berjalan).'
                    : 'Cocokkan akun dan laba berjalan; laporan belum balance atau belum closing.');
        } catch (Throwable $e) {
            $checks[] = $this->check('balance_sheet','Neraca ↔ akun neraca saldo',
                'NOT_TESTABLE','Pembaca neraca gagal: '.$e->getMessage());
        }
        try {
            if (!Schema::hasTable('finance_f13_cash_flow_rules')) {
                throw new InvalidArgumentException('Tabel mapping arus kas belum tersedia.');
            }
            $cf = $this->worksheet->report('cash-flow', $common + [
                'date_from'=>$from,'date_to'=>$to,'compare_from'=>$priorFrom,'compare_to'=>$priorTo]);
            $cur = $cf['summary']['current'] ?? null;
            if (!is_array($cur) || !isset($cur['ending_cash'],$cur['net_cash_flow'])) {
                $checks[] = $this->check('cash_flow','Arus kas ↔ kas/bank neraca saldo',
                    'NOT_TESTABLE','Cash Flow belum dapat dihitung: '.$cf['status']);
                $evidence['cash_flow'] = ['status'=>$cf['status'], 'findings'=>$cf['findings'] ?? []];
            } else {
                $cashIds=DB::table('finance_f13_cash_flow_rules')->where('company_code',$company)
                    ->where('is_cash_account',true)->pluck('company_coa_id')->map(static fn($id):string=>(string)$id)->all();
                if (!$cashIds) {
                    $checks[] = $this->check('cash_flow','Arus kas ↔ kas/bank neraca saldo',
                        'NOT_TESTABLE','Belum ada akun Kas/Bank dalam mapping Cash Flow.');
                } else {
                    $cash = array_fill_keys($cashIds, true);$closing=0;$movement=0;
                    foreach ($tb['rows'] as $row) if(isset($cash[$row['account_id']])) {
                        $closing += $this->cents($row['closing_debit'])-$this->cents($row['closing_credit']);
                        $movement += $this->cents($row['period_debit'])-$this->cents($row['period_credit']);
                    }
                    $end = $this->cents($cur['ending_cash']);$net=$this->cents($cur['net_cash_flow']);
                    $match = abs($closing-$end)<=1 && abs($movement-$net)<=1
                        && (bool)($cur['reconciled']??false);
                    $evidence['cash_flow']=['trial_ending_cash'=>$this->amount($closing),
                        'trial_cash_movement'=>$this->amount($movement),'worksheet_ending_cash'=>$this->amount($end),
                        'worksheet_net_flow'=>$this->amount($net),'worksheet_reconciled'=>(bool)($cur['reconciled']??false)];
                    $checks[]=$this->check('cash_flow','Arus kas ↔ kas/bank neraca saldo',
                        $match?'PASS':'FAIL',$match?'Mutasi dan saldo Kas/Bank sama.':'Selisih Kas/Bank atau arus kas belum terklasifikasi.');
                }
            }
        } catch(Throwable $e) {
            $checks[] = $this->check('cash_flow','Arus kas ↔ kas/bank neraca saldo',
                'NOT_TESTABLE','Pembaca arus kas gagal: '.$e->getMessage());
        }
    }

    private function check(string $code, string $label, string $status, string $detail): array
    {
        return compact('code','label','status','detail');
    }

    private function dateValid(string $date): bool
    {
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        return $parsed!==false && $parsed->format('Y-m-d')===$date;
    }

    private function cents(mixed $value): int { return (int) round((float)$value*100); }
    private function amount(int $value): string { return number_format($value/100,2,'.',''); }
}
