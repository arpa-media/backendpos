<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Services\ErpV11\I10GeneralPostingBridgeService;
use App\Services\Finance\PtJournalPeriodEvidenceService;
use App\Support\Finance\FinanceScopeResolver;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Finance TKJ commercial invoices, isolated from Purchasing and Housemaid. */
final class I15FinanceInvoiceService
{
    private const DOCS = 'finance_i15_invoices';
    private const LINES = 'finance_i15_invoice_lines';
    private const PAYMENTS = 'finance_i15_invoice_payments';
    private const DIRECTIONS = ['INCOMING', 'OUTGOING'];

    public function __construct(
        private readonly FinanceScopeResolver $scope,
        private readonly I10GeneralPostingBridgeService $bridge,
        private readonly PtJournalPeriodEvidenceService $periods,
    ) {}

    private static function cents(mixed $number, bool $positive = false): int
    {
        $s = trim((string) $number);
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $s)) {
            throw ValidationException::withMessages(['amount' => ['Nominal maksimum 2 desimal dan tidak boleh negatif.']]);
        }
        [$unit, $decimal] = array_pad(explode('.', $s, 2), 2, '');
        $value = (int) $unit * 100 + (int) str_pad($decimal, 2, '0');
        if ($positive && $value === 0) throw ValidationException::withMessages(['amount' => ['Nominal harus lebih dari nol.']]);
        return $value;
    }

    private static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private static function quantityMillis(mixed $number): int
    {
        $s = trim((string) $number);
        if (!preg_match('/^\d{1,8}(?:\.\d{1,3})?$/D', $s)) {
            throw ValidationException::withMessages(['lines' => ['Qty harus positif dengan maksimal tiga desimal.']]);
        }
        [$n, $decimal] = array_pad(explode('.', $s, 2), 2, '');
        $q = (int) $n * 1000 + (int) str_pad($decimal, 3, '0');
        if ($q <= 0) throw ValidationException::withMessages(['lines' => ['Qty harus positif.']]);
        return $q;
    }

    private function assertReady(): void
    {
        foreach ([self::DOCS, self::LINES, self::PAYMENTS,
            'finance_v11_company_coas', 'finance_v11_i10_coa_gl_bridges'] as $table) {
            if (!Schema::hasTable($table)) {
                throw ValidationException::withMessages(['setup' => ['Jalankan migrasi Finance I15: '.$table]]);
            }
        }
    }

    private function companyScope(string $company, ?string $outlet): array
    {
        $scope = $this->scope->resolve(strtoupper($company), $outlet ?: null);
        if (!in_array($scope['company_code'], ['BKJB', 'MDMF'], true)) {
            throw ValidationException::withMessages(['company_code' => ['Invoice Finance TKJ hanya BKJB/MDMF.']]);
        }
        return $scope;
    }

    public function options(string $company, ?string $outlet, string $direction,
        array $allowedOutlets = [], bool $corporate = false): array
    {
        $this->assertReady();
        $scope = $this->companyScope($company, $outlet);
        $rows = DB::table('finance_v11_i10_coa_gl_bridges as b')
            ->join('finance_v11_company_coas as c', 'c.id', '=', 'b.v11_coa_id')
            ->join('finance_chart_of_accounts as l', 'l.id', '=', 'b.legacy_coa_id')
            ->where('b.company_code', $scope['company_code'])
            ->where('c.company_code', $scope['company_code'])
            ->where('b.is_active', true)->where('c.is_active', true)
            ->where('c.is_postable', true)->where('c.is_header', false)
            ->where('l.is_active', true)->where('l.is_postable', true)
            ->whereColumn('c.code', 'l.code')->orderBy('c.code')
            ->get(['c.id', 'c.code', 'c.name', 'c.account_type'])->map(static fn ($r) => (array) $r)->all();
        $outlets = DB::table('finance_outlet_company_mappings as m')
            ->join('outlets as o', 'o.id', '=', 'm.outlet_id')
            ->where('m.company_code', $scope['company_code'])->where('m.is_active', true)
            ->where('o.is_active', true)
            ->when(!$corporate, static fn ($q) => $q->whereIn('o.id', $allowedOutlets))
            ->orderBy('o.name')->limit(200)
            ->get(['o.id', 'o.name'])->map(static fn ($r) => (array) $r)->all();
        return ['accounts' => $rows, 'outlets' => $outlets,
            'direction' => $direction, 'company_code' => $scope['company_code']];
    }

    private function rowsAndTotals(array $data): array
    {
        $lines = $data['lines'] ?? [];
        if (!is_array($lines) || !$lines || count($lines) > 50) {
            throw ValidationException::withMessages(['lines' => ['Invoice membutuhkan 1–50 baris.']]);
        }
        $normalized = []; $subtotal = 0;
        foreach ($lines as $index => $line) {
            $qty = self::quantityMillis($line['quantity'] ?? '');
            $price = self::cents($line['unit_price'] ?? '', true);
            if ($qty > intdiv(PHP_INT_MAX - 500, $price)) {
                throw ValidationException::withMessages(['lines' => ['Nilai baris invoice melebihi batas aman.']]);
            }
            $sum = intdiv($qty * $price + 500, 1000); // deterministic half-up cents
            if ($sum <= 0) {
                throw ValidationException::withMessages(['lines' => ['Subtotal baris harus lebih dari nol.']]);
            }
            $description = trim((string) ($line['description'] ?? ''));
            if ($description === '' || mb_strlen($description) > 220) {
                throw ValidationException::withMessages(['lines' => ['Deskripsi tiap baris wajib diisi.']]);
            }
            if ($subtotal > intdiv(PHP_INT_MAX, 4) - $sum) {
                throw ValidationException::withMessages(['lines' => ['Total invoice melebihi batas aman.']]);
            }
            $subtotal += $sum;
            $normalized[] = ['line_no' => $index + 1, 'description' => $description,
                'quantity' => number_format($qty / 1000, 3, '.', ''),
                'unit_price' => self::money($price), 'line_subtotal' => self::money($sum)];
        }
        $discount = self::cents($data['discount_amount'] ?? '0');
        $tax = self::cents($data['tax_amount'] ?? '0');
        $withholding = self::cents($data['withholding_amount'] ?? '0');
        if ($discount > $subtotal || $withholding > $subtotal - $discount + $tax) {
            throw ValidationException::withMessages(['amount' => ['Diskon/potongan lebih besar dari nilai invoice.']]);
        }
        $total = $subtotal - $discount + $tax - $withholding;
        if ($total <= 0) throw ValidationException::withMessages(['amount' => ['Total invoice harus positif.']]);
        return [$normalized, ['subtotal' => self::money($subtotal),
            'discount_amount' => self::money($discount), 'tax_amount' => self::money($tax),
            'withholding_amount' => self::money($withholding), 'total_amount' => self::money($total)]];
    }

    public function save(array $input, string $direction, string $actor, ?string $id = null): array
    {
        $this->assertReady();
        if (!in_array($direction, self::DIRECTIONS, true)) {
            throw ValidationException::withMessages(['direction' => ['Jenis invoice tidak dikenali.']]);
        }
        $scope = $this->companyScope($input['company_code'], $input['outlet_id'] ?? null);
        if ($input['due_date'] < $input['invoice_date']) {
            throw ValidationException::withMessages(['due_date' => ['Tanggal jatuh tempo tidak boleh sebelum tanggal invoice.']]);
        }
        $termDays = (int) (new \DateTimeImmutable($input['invoice_date']))
            ->diff(new \DateTimeImmutable($input['due_date']))->days;
        if ($termDays > 365) {
            throw ValidationException::withMessages(['due_date' => ['Termin invoice maksimal 365 hari.']]);
        }
        [$lines, $totals] = $this->rowsAndTotals($input);
        $number = strtoupper(trim($input['invoice_number']));
        return DB::transaction(function () use ($input, $direction, $actor, $id, $scope, $lines, $totals, $number, $termDays): array {
            $old = $id ? DB::table(self::DOCS)->where('id', $id)->lockForUpdate()->first() : null;
            if ($id && (!$old || $old->company_code !== $scope['company_code'] || $old->direction !== $direction)) {
                throw ValidationException::withMessages(['invoice' => ['Invoice tidak ditemukan pada PT/jenis ini.']]);
            }
            if ($old && $old->status !== 'DRAFT') {
                throw ValidationException::withMessages(['status' => ['Invoice yang sudah diterbitkan tidak dapat diedit.']]);
            }
            $invoiceId = $id ?: (string) Str::ulid();
            if (DB::table(self::DOCS)->where('company_code', $scope['company_code'])
                ->where('direction', $direction)->where('invoice_number', $number)
                ->where('id', '!=', $invoiceId)->exists()) {
                throw ValidationException::withMessages(['invoice_number' => ['Nomor invoice sudah digunakan di PT ini.']]);
            }
            $payload = $totals + ['company_code' => $scope['company_code'], 'outlet_id' => $scope['outlet_id'],
                'direction' => $direction, 'invoice_number' => $number,
                'counterparty_name' => trim($input['counterparty_name']),
                'invoice_date' => $input['invoice_date'], 'due_date' => $input['due_date'],
                'payment_terms_days' => $termDays,
                'notes' => $input['notes'] ?? null, 'updated_at' => now()];
            if ($old) {
                DB::table(self::DOCS)->where('id', $invoiceId)->update($payload);
                DB::table(self::LINES)->where('invoice_id', $invoiceId)->delete(); // DRAFT-only details
            } else {
                DB::table(self::DOCS)->insert($payload + ['id' => $invoiceId, 'status' => 'DRAFT',
                    'currency_code' => 'IDR', 'created_by_user_id' => $actor, 'created_at' => now()]);
            }
            foreach ($lines as $line) DB::table(self::LINES)->insert($line + [
                'id' => (string) Str::ulid(), 'invoice_id' => $invoiceId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return $this->detail($invoiceId, $scope['company_code'], $direction);
        }, 3);
    }

    private function account(string $company, string $id, array $types, string $label): string
    {
        $row = DB::table('finance_v11_company_coas')->where('company_code', $company)
            ->where('id', $id)->where('is_active', true)->where('is_postable', true)
            ->where('is_header', false)->first(['account_type']);
        if (!$row || !in_array(strtoupper((string) $row->account_type), $types, true)) {
            throw ValidationException::withMessages([$label => ['CoA '.$label.' harus akun aktif per PT dengan tipe sesuai.']]);
        }
        return $id;
    }

    /** Never count a bank payment unless the invoice's AP/AR accrual GL is still exact. */
    private function recognitionPosted(object $invoice): bool
    {
        if (!$invoice->recognition_gp_id) return false;
        $gp = DB::table('finance_general_postings')->where('id', $invoice->recognition_gp_id)
            ->where('company_code', $invoice->company_code)->where('status', 'POSTED')->first();
        if (!$gp) return false;
        $meta = json_decode((string) ($gp->metadata ?? ''), true);
        if (!is_array($meta) || (string) ($meta['v11_i10']['source_identity'] ?? '')
            !== 'FIN-I15:'.$invoice->direction.':'.$invoice->id) return false;
        $links = DB::table('finance_general_posting_journals')
            ->where('general_posting_id', $gp->id)
            ->where('posting_version', $gp->posting_version)->limit(2)->get(['journal_entry_id']);
        if ($links->count() !== 1) return false;
        $j = DB::table('finance_journal_entries')->where('id', $links[0]->journal_entry_id)
            ->where('company_code', $invoice->company_code)->where('status', 'POSTED')
            ->where('source_type', 'GENERAL')->where('source_id', $gp->id)->first();
        if (!$j) return false;
        $net = self::cents($invoice->subtotal) - self::cents($invoice->discount_amount);
        $total = self::cents($invoice->total_amount);
        $tax = self::cents($invoice->tax_amount);
        $withholding = self::cents($invoice->withholding_amount);
        $legacy = [];
        foreach (['ap_ar_coa_id', 'base_coa_id', 'tax_coa_id', 'withholding_coa_id'] as $column) {
            if (!$invoice->$column) continue;
            $rows = DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code', $invoice->company_code)
                ->where('v11_coa_id', $invoice->$column)->where('is_active', true)
                ->limit(2)->get(['legacy_coa_id']);
            if ($rows->count() !== 1) return false;
            $legacy[$column] = (string) $rows[0]->legacy_coa_id;
        }
        $expected = [];
        $add = static function (string $account, string $side, int $amount) use (&$expected): void {
            if ($amount <= 0) return;
            $key = $account.':'.$side;
            $expected[$key] = ($expected[$key] ?? 0) + $amount;
        };
        if ($invoice->direction === 'INCOMING') {
            $add($legacy['base_coa_id'] ?? '', 'D', $net);
            $add($legacy['tax_coa_id'] ?? '', 'D', $tax);
            $add($legacy['withholding_coa_id'] ?? '', 'C', $withholding);
            $add($legacy['ap_ar_coa_id'] ?? '', 'C', $total);
        } else {
            $add($legacy['ap_ar_coa_id'] ?? '', 'D', $total);
            $add($legacy['withholding_coa_id'] ?? '', 'D', $withholding);
            $add($legacy['base_coa_id'] ?? '', 'C', $net);
            $add($legacy['tax_coa_id'] ?? '', 'C', $tax);
        }
        $rows = DB::table('finance_journal_entry_lines')->where('journal_entry_id', $j->id)
            ->limit(6)->get(['account_id', 'debit', 'credit']);
        if ($rows->count() < 2 || $rows->count() > 4) return false;
        $actual = []; $dr = 0; $cr = 0;
        foreach ($rows as $row) {
            $d = self::cents($row->debit); $c = self::cents($row->credit);
            if (($d > 0) === ($c > 0)) return false;
            $key = (string) $row->account_id.':'.($d > 0 ? 'D' : 'C');
            $actual[$key] = ($actual[$key] ?? 0) + $d + $c;
            $dr += $d; $cr += $c;
        }
        ksort($expected); ksort($actual);
        return $expected === $actual && $dr > 0 && $dr === $cr
            && self::cents($j->total_debit) === $dr && self::cents($j->total_credit) === $cr;
    }

    public function issue(string $id, string $company, string $direction, array $data, string $actor): array
    {
        $this->assertReady();
        return DB::transaction(function () use ($id, $company, $direction, $data, $actor): array {
            $r = DB::table(self::DOCS)->where('id', $id)->where('company_code', $company)
                ->where('direction', $direction)->lockForUpdate()->first();
            if (!$r || $r->status !== 'DRAFT' || $r->recognition_gp_id) {
                throw ValidationException::withMessages(['status' => ['Hanya invoice DRAFT tanpa GP yang dapat diterbitkan.']]);
            }
            $this->companyScope($company, $r->outlet_id);
            $ref = trim((string) $data['evidence_reference']);
            $ap = $this->account($company, $data['ap_ar_coa_id'],
                $direction === 'INCOMING' ? ['LIABILITY'] : ['ASSET', 'CURRENT_ASSET'], 'ap_ar_coa_id');
            $base = $this->account($company, $data['base_coa_id'],
                $direction === 'INCOMING' ? ['ASSET', 'CURRENT_ASSET', 'EXPENSE', 'OTHER_EXPENSE', 'COGS']
                    : ['REVENUE', 'OTHER_INCOME'], 'base_coa_id');
            $tax = self::cents($r->tax_amount);
            $wh = self::cents($r->withholding_amount);
            $taxId = $tax > 0 ? $this->account($company, $data['tax_coa_id'] ?? '',
                $direction === 'INCOMING' ? ['ASSET', 'CURRENT_ASSET', 'TAX'] : ['LIABILITY', 'TAX'], 'tax_coa_id') : null;
            $whId = $wh > 0 ? $this->account($company, $data['withholding_coa_id'] ?? '',
                $direction === 'INCOMING' ? ['LIABILITY', 'TAX'] : ['ASSET', 'CURRENT_ASSET', 'TAX'], 'withholding_coa_id') : null;
            $net = self::cents($r->subtotal) - self::cents($r->discount_amount);
            $due = self::cents($r->total_amount);
            $lines = [];
            $add = static function (?string $coa, int $debit, int $credit, string $memo) use (&$lines): void {
                if (!$coa || (!$debit && !$credit)) return;
                $lines[] = ['v11_coa_id' => $coa, 'debit' => self::money($debit),
                    'credit' => self::money($credit), 'description' => $memo];
            };
            if ($direction === 'INCOMING') {
                $add($base, $net, 0, 'Biaya/aset invoice '.$r->invoice_number);
                $add($taxId, $tax, 0, 'Pajak masukan');
                $add($whId, 0, $wh, 'Pajak dipotong (utang)');
                $add($ap, 0, $due, 'Utang vendor');
            } else {
                $add($ap, $due, 0, 'Piutang pelanggan');
                $add($whId, $wh, 0, 'Pajak dipotong pelanggan (aset)');
                $add($base, 0, $net, 'Pendapatan invoice '.$r->invoice_number);
                $add($taxId, 0, $tax, 'Pajak keluaran');
            }
            $period = $this->periods->inspect($company, (string) $r->invoice_date, (string) $r->invoice_date);
            if (!$period['i06_periods_all_explicit_open']) {
                throw ValidationException::withMessages(['period' => ['Periode invoice belum eksplisit OPEN; jangan buat GP DRAFT.']]);
            }
            try {
                $gp = $this->bridge->stage([
                    'company_code' => $company, 'outlet_id' => $r->outlet_id,
                    'source_module' => $direction === 'INCOMING' ? 'BIAYA' : 'PENJUALAN',
                    'source_identity' => 'FIN-I15:'.$direction.':'.$id,
                    'business_date' => (string) $r->invoice_date,
                    'journal_date' => (string) $r->invoice_date,
                    'marking' => 'UNMARKING', 'reference_no' => $r->invoice_number,
                    'description' => ($direction === 'INCOMING' ? 'AP' : 'AR').' Invoice '.$r->invoice_number,
                    'lines' => $lines,
                ], $actor);
            } catch (Throwable $e) {
                throw ValidationException::withMessages(['accounting' => ['Gagal membuat GP DRAFT: '.$e->getMessage()]]);
            }
            $gpId = (string) ($gp['general_posting_id'] ?? '');
            if ($gpId === '') throw ValidationException::withMessages(['gp' => ['GP DRAFT tidak terbentuk.']]);
            DB::table(self::DOCS)->where('id', $id)->update([
                'status' => 'ISSUED', 'ap_ar_coa_id' => $ap, 'base_coa_id' => $base,
                'tax_coa_id' => $taxId, 'withholding_coa_id' => $whId,
                'recognition_gp_id' => $gpId, 'evidence_reference' => $ref,
                'issued_by_user_id' => $actor, 'issued_at' => now(), 'updated_at' => now(),
            ]);
            return $this->detail($id, $company, $direction);
        }, 3);
    }

    public function detail(string $id, string $company, string $direction): array
    {
        $this->assertReady();
        $r = DB::table(self::DOCS.' as i')->leftJoin('finance_general_postings as g',
            'g.id', '=', 'i.recognition_gp_id')
            ->where('i.id', $id)->where('i.company_code', $company)->where('i.direction', $direction)
            ->first(['i.*', 'g.status as recognition_gp_status']);
        if (!$r) throw ValidationException::withMessages(['invoice' => ['Invoice tidak ditemukan.']]);
        $payments = DB::table(self::PAYMENTS.' as p')
            ->join('finance_treasury_transactions as t', 't.id', '=', 'p.treasury_transaction_id')
            ->leftJoin('finance_general_postings as tg', 'tg.id', '=', 't.general_posting_id')
            ->where('p.invoice_id', $id)->orderByDesc('p.created_at')
            ->get(['p.id', 'p.amount', 'p.treasury_transaction_id', 't.treasury_number',
                't.transaction_date', 'tg.status as treasury_gp_status']);
        $paid = array_reduce($payments->all(), static fn (int $sum, $p): int => $sum + self::cents($p->amount), 0);
        $due = self::cents($r->total_amount);
        $days = max(0, (int) now('Asia/Jakarta')->startOfDay()->diffInDays((string) $r->due_date, false) * -1);
        $recognitionReady = $this->recognitionPosted($r);
        $reversedPayment = $payments->contains(static fn ($p): bool => $p->treasury_gp_status !== 'POSTED');
        return ['invoice' => (array) $r,
            'lines' => DB::table(self::LINES)->where('invoice_id', $id)->orderBy('line_no')->get(),
            'payments' => $payments, 'paid_amount' => self::money($paid),
            'outstanding_amount' => self::money(max(0, $due - $paid)),
            'aging_days' => $r->status === 'ISSUED' && $paid < $due ? $days : 0,
            'recognition_ready' => $recognitionReady,
            'accounting_hold' => ($r->recognition_gp_status === 'POSTED' && !$recognitionReady) || $reversedPayment,
            'auto_post_gl' => false];
    }

    public function listing(string $company, string $direction, array $filters,
        array $allowedOutlets = [], bool $corporate = false): array
    {
        $this->assertReady();
        $this->companyScope($company, $filters['outlet_id'] ?? null);
        $paidSub = DB::table(self::PAYMENTS)->select('invoice_id')
            ->selectRaw('SUM(amount) as paid_amount')->groupBy('invoice_id');
        $query = DB::table(self::DOCS.' as i')
            ->leftJoinSub($paidSub, 'p', static fn ($join) => $join->on('p.invoice_id', '=', 'i.id'))
            ->leftJoin('finance_general_postings as g', 'g.id', '=', 'i.recognition_gp_id')
            ->where('i.company_code', $company)->where('i.direction', $direction)
            ->when(!$corporate, static fn ($q) => $q->whereIn('i.outlet_id', $allowedOutlets))
            ->when($filters['outlet_id'] ?? null, static fn ($q, $v) => $q->where('i.outlet_id', $v))
            ->when($filters['status'] ?? null, static fn ($q, $v) => $q->where('i.status', $v))
            ->when($filters['search'] ?? null, static fn ($q, $v) => $q->where(
                static fn ($sub) => $sub->where('i.invoice_number', 'like', '%'.$v.'%')
                    ->orWhere('i.counterparty_name', 'like', '%'.$v.'%')));
        $page = $query->orderByDesc('i.invoice_date')->orderByDesc('i.id')
            ->paginate(min(50, max(10, (int) ($filters['per_page'] ?? 20))),
                ['i.id', 'i.invoice_number', 'i.counterparty_name', 'i.invoice_date', 'i.due_date',
                    'i.outlet_id', 'i.status', 'i.total_amount', 'i.recognition_gp_id',
                    'g.status as gp_status', 'p.paid_amount']);
        $items = [];
        foreach ($page->items() as $item) {
            $row = (array) $item;
            $total = self::cents($row['total_amount']); $paid = self::cents($row['paid_amount'] ?? '0');
            $row['outstanding_amount'] = self::money(max(0, $total - $paid));
            $row['aging_days'] = $row['status'] === 'ISSUED' && $paid < $total
                ? max(0, (int) now('Asia/Jakarta')->startOfDay()->diffInDays((string) $row['due_date'], false) * -1) : 0;
            $items[] = $row;
        }
        return ['items' => $items, 'pagination' => ['total' => $page->total(),
            'page' => $page->currentPage(), 'last_page' => $page->lastPage()],
            'gl_posting_enabled' => false];
    }

    public function eligibleTreasury(string $invoiceId, string $company, string $direction): array
    {
        $invoice = $this->detail($invoiceId, $company, $direction);
        $r = (object) $invoice['invoice'];
        if ($r->status !== 'ISSUED' || !$invoice['recognition_ready']) return [];
        $bridge = DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code', $company)
            ->where('v11_coa_id', $r->ap_ar_coa_id)->where('is_active', true)->first(['legacy_coa_id']);
        if (!$bridge) return [];
        $candidates = DB::table('finance_treasury_transactions as t')
            ->join('finance_general_postings as gp', 'gp.id', '=', 't.general_posting_id')
            ->join('finance_general_posting_journals as l', function ($join): void {
                $join->on('l.general_posting_id', '=', 'gp.id')
                    ->on('l.posting_version', '=', 'gp.posting_version');
            })
            ->join('finance_journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->leftJoin(self::PAYMENTS.' as p', 'p.treasury_transaction_id', '=', 't.id')
            ->whereNull('p.id')->where('t.company_code', $company)
            ->where('t.transaction_type', $direction === 'INCOMING' ? 'bank_out' : 'bank_in')
            ->where('t.status', 'APPROVED')->where('gp.status', 'POSTED')
            ->where('j.status', 'POSTED')->whereColumn('gp.source_key', 't.source_key')
            ->where('t.counter_account_id', $bridge->legacy_coa_id)
            ->where('t.source_key', 'like', 'FIN:TREASURY:%')
            ->where('t.amount', '<=', $invoice['outstanding_amount'])
            ->where('gp.company_code', $company)->where('j.company_code', $company)
            ->where('j.source_type', 'GENERAL')->whereColumn('j.source_id', 'gp.id')
            ->orderByDesc('t.transaction_date')->limit(100)
            ->get(['t.id', 't.treasury_number', 't.transaction_date', 't.amount',
                'j.id as journal_id', 'j.total_debit', 'j.total_credit']);
        return $candidates->filter(fn ($row): bool => $this->treasuryJournalExact($row,
            $direction, (string) $bridge->legacy_coa_id))->take(50)
            ->map(static fn ($row) => ['id' => $row->id, 'treasury_number' => $row->treasury_number,
                'transaction_date' => $row->transaction_date, 'amount' => $row->amount])->values()->all();
    }

    /** Matching uses the POSTED AP/AR journal line, not just a Treasury form field. */
    private function treasuryJournalExact(object $row, string $direction, string $legacyAccount): bool
    {
        $rows = DB::table('finance_journal_entry_lines')->where('journal_entry_id', $row->journal_id)
            ->limit(101)->get(['account_id', 'debit', 'credit']);
        if ($rows->count() < 2 || $rows->count() > 100) return false;
        $debit = 0; $credit = 0; $matched = 0;
        foreach ($rows as $line) {
            $d = self::cents($line->debit); $c = self::cents($line->credit);
            if (($d > 0) === ($c > 0)) return false;
            $debit += $d; $credit += $c;
            if ((string) $line->account_id === $legacyAccount) {
                $matched += $direction === 'INCOMING' ? $d : $c;
                if (($direction === 'INCOMING' && $c > 0)
                    || ($direction === 'OUTGOING' && $d > 0)) return false;
            }
        }
        return $debit > 0 && $debit === $credit &&
            $debit === self::cents($row->total_debit) &&
            $credit === self::cents($row->total_credit) &&
            $matched === self::cents($row->amount, true);
    }

    public function linkPayment(string $invoiceId, string $company, string $direction,
        string $treasuryId, string $actor): array
    {
        $this->assertReady();
        return DB::transaction(function () use ($invoiceId, $company, $direction, $treasuryId, $actor): array {
            $r = DB::table(self::DOCS)->where('id', $invoiceId)->where('company_code', $company)
                ->where('direction', $direction)->lockForUpdate()->first();
            if (!$r || $r->status !== 'ISSUED' || !$r->recognition_gp_id) {
                throw ValidationException::withMessages(['invoice' => ['Invoice belum siap dibayar.']]);
            }
            $this->companyScope($company, $r->outlet_id);
            if (!$this->recognitionPosted($r)) {
                throw ValidationException::withMessages(['gp' => ['GL pengakuan invoice belum POSTED atau jurnal telah berubah.']]);
            }
            $t = DB::table('finance_treasury_transactions as t')
                ->join('finance_general_postings as gp', 'gp.id', '=', 't.general_posting_id')
                ->join('finance_general_posting_journals as l', function ($join): void {
                    $join->on('l.general_posting_id', '=', 'gp.id')
                        ->on('l.posting_version', '=', 'gp.posting_version');
                })
                ->join('finance_journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
                ->where('t.id', $treasuryId)->where('t.company_code', $company)
                ->where('t.transaction_type', $direction === 'INCOMING' ? 'bank_out' : 'bank_in')
                ->where('t.status', 'APPROVED')->where('gp.status', 'POSTED')
                ->where('j.status', 'POSTED')->whereColumn('gp.source_key', 't.source_key')
                ->where('gp.company_code', $company)->where('j.company_code', $company)
                ->where('j.source_type', 'GENERAL')->whereColumn('j.source_id', 'gp.id')
                ->where('t.source_key', 'like', 'FIN:TREASURY:%')
                ->lockForUpdate()
                ->first(['t.id', 't.amount', 't.counter_account_id',
                    'j.id as journal_id', 'j.total_debit', 'j.total_credit']);
            if (!$t) throw ValidationException::withMessages(['treasury' => ['Pilih transaksi bank Treasury yang sudah POSTED di GP.']]);
            if (DB::table(self::PAYMENTS)->where('treasury_transaction_id', $treasuryId)->exists()) {
                throw ValidationException::withMessages(['treasury' => ['Transaksi bank sudah dipakai invoice lain.']]);
            }
            $bridge = DB::table('finance_v11_i10_coa_gl_bridges')
                ->where('company_code', $company)->where('v11_coa_id', $r->ap_ar_coa_id)
                ->where('is_active', true)->limit(2)->get(['legacy_coa_id']);
            if ($bridge->count() !== 1 || (string) $bridge[0]->legacy_coa_id !== (string) $t->counter_account_id) {
                throw ValidationException::withMessages(['treasury' => ['Counter-account Treasury tidak sama dengan AP/AR CoA invoice.']]);
            }
            if (!$this->treasuryJournalExact($t, $direction, (string) $bridge[0]->legacy_coa_id)) {
                throw ValidationException::withMessages(['treasury' => ['Jurnal Treasury POSTED tidak sesuai nominal dan akun AP/AR.']]);
            }
            $paid = DB::table(self::PAYMENTS)->where('invoice_id', $invoiceId)->sum('amount');
            $remaining = self::cents($r->total_amount) - self::cents((string) $paid);
            if (self::cents($t->amount, true) > $remaining) {
                throw ValidationException::withMessages(['treasury' => ['Nilai bank melebihi sisa invoice.']]);
            }
            DB::table(self::PAYMENTS)->insert(['id' => (string) Str::ulid(),
                'invoice_id' => $invoiceId, 'treasury_transaction_id' => $treasuryId,
                'amount' => $t->amount, 'linked_by_user_id' => $actor, 'created_at' => now()]);
            return $this->detail($invoiceId, $company, $direction);
        }, 3);
    }
}
