<?php

namespace App\Services\OutletShopping;

use App\Services\Finance\FinanceGeneralPostingService;
use App\Support\Finance\FinanceScopeResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/** V21-I10: supplier AP is settled ONLY against evidenced real cash/bank payments. */
final class OutletShoppingApSettlementService
{
    public function __construct(
        private readonly FinanceGeneralPostingService $posting,
        private readonly FinanceScopeResolver $scope,
    ) {}

    public function overview(string $outletId): array
    {
        $company = $this->company($outletId);
        $paid = DB::table('fnb_os_finance_payments')
            ->where('outlet_id', $outletId)->where('status', 'posted')
            ->select('po_id', DB::raw('SUM(amount_idr) as paid_amount_idr'))->groupBy('po_id');

        $payables = DB::table('fnb_os_po_finance_outbox as f')
            ->join('fnb_os_purchase_orders as po', function ($join): void {
                $join->on('po.id', '=', 'f.po_id')->on('po.outlet_id', '=', 'f.outlet_id');
            })
            ->join('fnb_os_goods_receipts as gr', function ($join): void {
                $join->on('gr.po_id', '=', 'po.id')->on('gr.outlet_id', '=', 'po.outlet_id');
            })
            ->leftJoinSub($paid, 'paid', fn ($join) => $join->on('paid.po_id', '=', 'po.id'))
            ->where('f.outlet_id', $outletId)->where('f.status', 'posted')
            ->where('gr.status', 'completed')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('fnb_os_gr_finance_outbox as gf')
                ->whereColumn('gf.gr_id', 'gr.id')->whereColumn('gf.outlet_id', 'f.outlet_id')
                ->whereIn('gf.status', ['posted', 'not_applicable']))
            ->orderByDesc('f.posted_at')->limit(100)
            ->get(['po.id as po_id', 'po.po_number', 'po.supplier_id',
                'f.posting_amount_idr as payable_idr', 'paid.paid_amount_idr',
                'f.posted_at as payable_posted_at'])
            ->map(function ($row): array {
                $payableCents = $this->cents((string) $row->payable_idr);
                $paidCents = $this->cents((string) ($row->paid_amount_idr ?? '0'));
                return [
                    'po_id' => (string) $row->po_id, 'po_number' => (string) $row->po_number,
                    'supplier_id' => (string) $row->supplier_id,
                    'payable_idr' => $this->idr($payableCents),
                    'paid_idr' => $this->idr($paidCents),
                    'outstanding_idr' => $this->idr(max(0, $payableCents - $paidCents)),
                    'status' => $paidCents >= $payableCents ? 'paid' : ($paidCents > 0 ? 'partial' : 'unpaid'),
                    'payable_posted_at' => $row->payable_posted_at,
                ];
            })->all();

        $payments = DB::table('fnb_os_finance_payments as p')
            ->join('fnb_os_purchase_orders as po', 'po.id', '=', 'p.po_id')
            ->where('p.outlet_id', $outletId)->where('p.company_code', $company)
            ->orderByDesc('p.created_at')->limit(100)
            ->get(['p.id', 'p.po_id', 'po.po_number', 'p.amount_idr',
                'p.payment_reference', 'p.payment_date', 'p.status', 'p.cash_bank_account_id',
                'p.finance_journal_id', 'p.created_at', 'p.reversed_at', 'p.reversal_reason'])
            ->map(fn ($row) => (array) $row)->all();

        $accounts = DB::table('finance_chart_of_accounts')
            ->where('is_active', true)->where('is_postable', true)->where('account_type', 'ASSET')
            ->orderBy('code')->get(['id', 'code', 'name'])
            ->filter(fn ($row) => $this->isCashBank((string) $row->name))
            ->map(fn ($row) => (array) $row)->values()->all();

        return [
            'company_code' => $company, 'payables' => $payables,
            'payments' => $payments, 'cash_bank_accounts' => $accounts,
            'policy' => 'PO setelah invoice: Dr Transit/Cr Hutang. GR Completed: Dr Persediaan/Cr Transit. Bayar hanya saat bukti nyata: Dr Hutang/Cr Kas-Bank. Tanpa auto-pelunasan.',
        ];
    }

    /** Called only after Laravel has validated the file, amount/date and key. */
    public function settle(string $outletId, string $poId, array $data,
        UploadedFile $proof, ?string $actorId): array
    {
        $company = $this->company($outletId);
        $amountCents = $this->cents((string) $data['amount_idr']);
        if ($amountCents < 1) throw new InvalidArgumentException('Nominal pembayaran harus lebih dari nol.');
        $paymentDate = (string) $data['payment_date'];
        $reference = trim((string) $data['payment_reference']);
        $key = trim((string) $data['client_request_key']);
        $cashAccountId = (string) $data['cash_bank_account_id'];

        $already = DB::table('fnb_os_finance_payments')
            ->where('outlet_id', $outletId)->where('client_request_key', $key)->first();
        if ($already) return $this->duplicateResult($already, $poId, $amountCents, $paymentDate, $cashAccountId, $reference);

        // Proof bytes are stored privately; transactional errors must remove the just-created file.
        $proofPath = $proof->store('outlet-shopping/ap-settlement/'.$outletId, 'local');
        if (! $proofPath) throw new InvalidArgumentException('Bukti pembayaran gagal disimpan.');
        try {
            return DB::transaction(function () use ($outletId, $poId, $data, $actorId,
                $company, $amountCents, $paymentDate, $reference, $key, $cashAccountId,
                $proof, $proofPath): array {
                // The PO outbox lock serializes payment, reversal and outstanding calculations.
                $parent = DB::table('fnb_os_po_finance_outbox')
                    ->where('po_id', $poId)->where('outlet_id', $outletId)
                    ->lockForUpdate()->first();
                // ERP V11 I16: payment cannot mix with a V11 accrual for the same PO.
                app(\App\Services\ErpV11\I16OutletShoppingPostingService::class)->assertNoLegacyPosting('PO',$poId);
                if (! $parent || $parent->status !== 'posted' || ! $parent->finance_journal_id) {
                    throw new InvalidArgumentException('Hutang PO belum menjadi jurnal POSTED; pelunasan ditahan.');
                }
                $duplicate = DB::table('fnb_os_finance_payments')
                    ->where('outlet_id', $outletId)->where('client_request_key', $key)->first();
                if ($duplicate) return $this->duplicateResult($duplicate, $poId, $amountCents, $paymentDate, $cashAccountId, $reference);

                $po = DB::table('fnb_os_purchase_orders')
                    ->where('id', $poId)->where('outlet_id', $outletId)->first();
                if (! $po || $po->status !== 'completed' || ! $po->completed_at) {
                    throw new InvalidArgumentException('PO belum selesai dengan invoice/realisasi harga.');
                }
                $gr = DB::table('fnb_os_goods_receipts')
                    ->where('po_id', $poId)->where('outlet_id', $outletId)->first(['id', 'status']);
                if (! $gr || $gr->status !== 'completed') {
                    throw new InvalidArgumentException('GR belum Complete; pembayaran pada flow ini belum bisa dicatat.');
                }
                $grFinance = DB::table('fnb_os_gr_finance_outbox')
                    ->where('gr_id', $gr->id)->where('outlet_id', $outletId)->first();
                if (! $grFinance || ! in_array($grFinance->status, ['posted', 'not_applicable'], true)) {
                    throw new InvalidArgumentException('Finance GR belum terekonsiliasi; lakukan Retry GR terlebih dahulu.');
                }
                if ($grFinance->status === 'posted' && ! $this->validJournal(
                    (string) $grFinance->finance_journal_id, $outletId, $company)) {
                    throw new InvalidArgumentException('Jurnal GR POSTED tidak valid. Lakukan rekonsiliasi terlebih dahulu.');
                }
                if (! $this->validJournal((string) $parent->finance_journal_id, $outletId, $company)) {
                    throw new InvalidArgumentException('Jurnal hutang PO bukan POSTED pada scope yang sama.');
                }

                $brokenPayment = DB::table('fnb_os_finance_payments as p')
                    ->leftJoin('finance_journal_entries as j', 'j.id', '=', 'p.finance_journal_id')
                    ->where('p.outlet_id', $outletId)->where('p.po_id', $poId)
                    ->where('p.status', 'posted')
                    ->where(fn ($q) => $q->whereNull('j.id')->orWhere('j.status', '!=', 'POSTED')
                        ->orWhere('j.company_code', '!=', $company)->orWhere('j.outlet_id', '!=', $outletId))
                    ->exists();
                if ($brokenPayment) {
                    throw new InvalidArgumentException('Ada pembayaran berstatus POSTED dengan jurnal tidak sah; transaksi baru ditahan untuk rekonsiliasi.');
                }

                $poGeneral = DB::table('finance_general_postings')
                    ->where('id', $parent->finance_general_posting_id)
                    ->where('source_key', 'FNB-OS-PO:'.$poId)
                    ->where('status', 'POSTED')->where('outlet_id', $outletId)
                    ->where('company_code', $company)->first();
                if (! $poGeneral) throw new InvalidArgumentException('General Posting hutang PO tidak sinkron.');
                $snap = json_decode((string) $parent->mapping_snapshot, true);
                $apAccountId = (string) ($snap['ap_account_id'] ?? '');
                if ($apAccountId === '') throw new InvalidArgumentException('Snapshot COA hutang tidak tersedia.');

                $cash = DB::table('finance_chart_of_accounts')->where('id', $cashAccountId)
                    ->where('is_active', true)->where('is_postable', true)->where('account_type', 'ASSET')->first();
                if (! $cash || ! $this->isCashBank((string) $cash->name)
                    || in_array($cashAccountId, [(string) ($snap['transit_account_id'] ?? ''),
                        (string) ($snap['inventory_account_id'] ?? ''), $apAccountId], true)) {
                    throw new InvalidArgumentException('Pilih COA Kas/Bank yang aktif; bukan Persediaan/Transit/Hutang.');
                }

                $earliest = CarbonImmutable::parse((string) $po->completed_at, config('app.timezone', 'UTC'))
                    ->setTimezone('Asia/Makassar')->toDateString();
                if ($paymentDate < $earliest) throw new InvalidArgumentException('Tanggal pembayaran tidak boleh mendahului invoice PO selesai.');
                if ($paymentDate > now('Asia/Makassar')->toDateString()) {
                    throw new InvalidArgumentException('Pembayaran tanggal mendatang tidak bisa diposting.');
                }

                $payableCents = $this->cents((string) $parent->posting_amount_idr);
                $paidCents = $this->cents((string) DB::table('fnb_os_finance_payments')
                    ->where('outlet_id', $outletId)->where('po_id', $poId)
                    ->where('status', 'posted')->sum('amount_idr'));
                if ($paidCents + $amountCents > $payableCents) {
                    throw new InvalidArgumentException('Pembayaran melebihi sisa hutang PO yang sudah diposting.');
                }

                $id = (string) Str::ulid();
                $amount = $this->idr($amountCents);
                $result = $this->posting->stageSystem([
                    'source_key' => 'FNB-OS-PAY:'.$id, 'source_code' => 'PURCHASING',
                    'source_module' => 'FNB_OUTLET_SHOPPING', 'source_identity' => $id,
                    'reference_no' => $reference, 'company_code' => $company,
                    'outlet_id' => $outletId, 'marking' => (string) $poGeneral->marking,
                    'business_date' => $paymentDate, 'journal_date' => $paymentDate,
                    'description' => 'Pelunasan hutang supplier PO '.(string) $po->po_number,
                    'payable' => $amount, 'metadata' => [
                        'payment_id' => $id, 'po_id' => $poId,
                        'parent_po_journal_id' => (string) $parent->finance_journal_id,
                        'payment_reference' => $reference, 'evidence_required' => true,
                    ],
                ], [
                    ['account_id' => $apAccountId, 'debit' => $amount, 'credit' => 0, 'description' => 'Hutang supplier PO '.(string) $po->po_number],
                    ['account_id' => $cashAccountId, 'debit' => 0, 'credit' => $amount, 'description' => 'Pembayaran aktual '.$reference],
                ], $actorId, true);
                $journalId = (string) ($result['journal_entry_id'] ?? '');
                $generalId = (string) ($result['general_posting_id'] ?? '');
                if ($journalId === '' || $generalId === '' || ! $this->validJournal($journalId, $outletId, $company)) {
                    throw new InvalidArgumentException('Jurnal pembayaran belum POSTED; pelunasan dibatalkan.');
                }
                $journalDebit = $this->cents((string) DB::table('finance_journal_entries')
                    ->where('id', $journalId)->value('total_debit'));
                if ($journalDebit !== $amountCents) throw new InvalidArgumentException('Nominal jurnal pembayaran tidak sesuai bukti.');

                DB::table('fnb_os_finance_payments')->insert([
                    'id' => $id, 'outlet_id' => $outletId, 'company_code' => $company,
                    'po_id' => $poId, 'po_finance_outbox_id' => (string) $parent->id,
                    'ap_account_id' => $apAccountId, 'cash_bank_account_id' => $cashAccountId,
                    'amount_idr' => $amount, 'payment_date' => $paymentDate,
                    'payment_reference' => $reference, 'client_request_key' => $key,
                    'proof_storage_path' => $proofPath,
                    'proof_original_name' => mb_substr($proof->getClientOriginalName(), 0, 200),
                    'proof_mime' => (string) $proof->getMimeType(),
                    'finance_general_posting_id' => $generalId,
                    'finance_journal_id' => $journalId, 'status' => 'posted',
                    'created_by_user_id' => $actorId, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->audit($id, $outletId, 'pending', 'posted', $actorId,
                    'Pelunasan nyata '.$reference, $amount);
                return ['id' => $id, 'status' => 'posted', 'journal_id' => $journalId,
                    'amount_idr' => $amount, 'idempotent' => false,
                    'outstanding_idr' => $this->idr($payableCents - $paidCents - $amountCents)];
            }, 3);
        } catch (Throwable $error) {
            Storage::disk('local')->delete($proofPath);
            throw $error;
        } finally {
            // A concurrent identical retry can reach the existing row after uploading.
            $stillUsed = DB::table('fnb_os_finance_payments')->where('proof_storage_path', $proofPath)->exists();
            if (! $stillUsed) Storage::disk('local')->delete($proofPath);
        }
    }

    public function reverse(string $outletId, string $paymentId, string $reason, ?string $actorId): array
    {
        $company = $this->company($outletId);
        $reason = trim($reason);
        if (mb_strlen($reason) < 10) throw new InvalidArgumentException('Alasan reversal minimal 10 karakter.');
        return DB::transaction(function () use ($outletId, $paymentId, $reason, $actorId, $company): array {
            // Lock parent first so settlement and reversal cannot corrupt the AP balance.
            $paymentHeader = DB::table('fnb_os_finance_payments')->where('id', $paymentId)
                ->where('outlet_id', $outletId)->first(['po_id']);
            if (! $paymentHeader) throw new InvalidArgumentException('Pembayaran tidak ditemukan dalam scope outlet.');
            $parent = DB::table('fnb_os_po_finance_outbox')->where('po_id', $paymentHeader->po_id)
                ->where('outlet_id', $outletId)->lockForUpdate()->first();
            if (! $parent) throw new InvalidArgumentException('Jurnal hutang induk tidak ditemukan.');
            $payment = DB::table('fnb_os_finance_payments')->where('id', $paymentId)
                ->where('outlet_id', $outletId)->lockForUpdate()->first();
            if (! $payment) throw new InvalidArgumentException('Pembayaran tidak ditemukan.');
            if ($payment->status === 'reversed') return ['status' => 'reversed', 'idempotent' => true];
            if ($payment->status !== 'posted'
                || ! $this->validJournal((string) $payment->finance_journal_id, $outletId, $company)) {
                throw new InvalidArgumentException('Hanya jurnal pembayaran POSTED yang dapat direversal.');
            }
            $general = DB::table('finance_general_postings')
                ->where('id', $payment->finance_general_posting_id)
                ->where('source_key', 'FNB-OS-PAY:'.$paymentId)
                ->where('status', 'POSTED')->where('company_code', $company)
                ->where('outlet_id', $outletId)->first();
            if (! $general) throw new InvalidArgumentException('General Posting pembayaran tidak sinkron.');
            $this->posting->reopen((string) $general->id,
                '[FNB-OS PAYMENT] '.$reason, $actorId);
            DB::table('fnb_os_finance_payments')->where('id', $paymentId)->update([
                'status' => 'reversed', 'reversal_reason' => $reason,
                'reversed_by_user_id' => $actorId, 'reversed_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($paymentId, $outletId, 'posted', 'reversed', $actorId, $reason,
                (string) $payment->amount_idr);
            return ['id' => $paymentId, 'status' => 'reversed', 'idempotent' => false];
        }, 3);
    }

    public function ensureNoActiveSettlement(string $outletId, string $poId): void
    {
        if (DB::table('fnb_os_finance_payments')->where('outlet_id', $outletId)
            ->where('po_id', $poId)->where('status', 'posted')->exists()) {
            throw new InvalidArgumentException('Ada pembayaran POSTED. Reverse seluruh pembayaran dahulu sebelum reversal jurnal PO.');
        }
    }

    public function proof(string $outletId, string $paymentId): array
    {
        $company = $this->company($outletId);
        $row = DB::table('fnb_os_finance_payments')->where('id', $paymentId)
            ->where('outlet_id', $outletId)->where('company_code', $company)->first();
        if (! $row || ! Storage::disk('local')->exists((string) $row->proof_storage_path)) {
            throw new InvalidArgumentException('Bukti pembayaran tidak ditemukan.');
        }
        return ['path' => (string) $row->proof_storage_path,
            'mime' => (string) $row->proof_mime,
            'filename' => (string) $row->proof_original_name];
    }

    private function duplicateResult(object $row, string $poId, int $amountCents,
        string $date, string $account, string $reference): array
    {
        if ((string) $row->po_id !== $poId || $this->cents((string) $row->amount_idr) !== $amountCents
            || (string) $row->payment_date !== $date || (string) $row->cash_bank_account_id !== $account
            || (string) $row->payment_reference !== $reference) {
            throw new InvalidArgumentException('Client request key sudah dipakai untuk pembayaran berbeda.');
        }
        if ($row->status === 'reversed') {
            throw new InvalidArgumentException('Pembayaran ini telah direversal; buat transaksi baru dengan request key baru.');
        }
        if (! $this->validJournal((string) $row->finance_journal_id,
            (string) $row->outlet_id, (string) $row->company_code)) {
            throw new InvalidArgumentException('Pembayaran lama berstatus POSTED tetapi jurnal tidak sah; perlu rekonsiliasi.');
        }
        return ['id' => (string) $row->id, 'status' => (string) $row->status,
            'journal_id' => (string) $row->finance_journal_id,
            'amount_idr' => (string) $row->amount_idr, 'idempotent' => true];
    }

    private function company(string $outletId): string
    {
        return (string) $this->scope->resolve(null, $outletId)['company_code'];
    }

    private function isCashBank(string $name): bool
    {
        return (bool) preg_match('/\b(kas|bank|cash|rekening|giro|dompet|wallet|edc|qris|gopay|ovo|dana|link\s*aja|cashlez|bca|bni|bri|btn|mandiri)\b/iu', $name);
    }

    private function validJournal(string $id, string $outletId, string $company): bool
    {
        return $id !== '' && DB::table('finance_journal_entries')->where('id', $id)
            ->where('status', 'POSTED')->where('outlet_id', $outletId)
            ->where('company_code', $company)->exists();
    }

    private function cents(string $value): int
    {
        $value = trim($value);
        if (! preg_match('/^\d{1,15}(?:\.\d{1,2})?$/', $value)) {
            throw new InvalidArgumentException('Nominal rupiah tidak valid (maksimal 2 desimal).');
        }
        [$integer, $decimals] = array_pad(explode('.', $value, 2), 2, '');
        return ((int) $integer * 100) + (int) str_pad($decimals, 2, '0');
    }

    private function idr(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function audit(string $paymentId, string $outletId, string $previous,
        string $next, ?string $actorId, string $reason, string $amount): void
    {
        DB::table('fnb_os_finance_audit_logs')->insert([
            'id' => (string) Str::ulid(), 'source_kind' => 'PAY',
            'source_id' => $paymentId, 'outlet_id' => $outletId,
            'event_code' => 'FNB-OS-PAY', 'previous_status' => $previous,
            'new_status' => $next, 'actor_user_id' => $actorId, 'reason' => $reason,
            'metadata' => json_encode(['payment_id' => $paymentId, 'amount_idr' => $amount], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
