<?php

namespace App\Services\ErpCoaFinanceV1;

use App\Support\OutletScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Finance V1 I11: read-only source-backed CoA crosswalk and intercompany audit.
 * NEVER stages/approves/posts/updates I15, I16, legacy purchasing or GL.
 */
final class I11StockShoppingCanonicalAuditService
{
    public const CONTRACT = 'ERP-COA-FINANCE-V1-I11';
    public const GATE = 'BLOCKED_PENDING_FINANCE_AND_LIVE_DB_SIGNOFF';
    public const DOMAINS = ['stock', 'shopping'];
    private const EVENTS = [
        'stock' => 'finance_v11_i15_events',
        'shopping' => 'finance_v11_i16_events',
    ];
    private const MAPS = [
        'stock' => 'finance_v11_i15_account_maps',
        'shopping' => 'finance_v11_i16_maps',
    ];
    private const STAGES = [
        'stock' => ['PO_COMMITMENT', 'DISPATCH_TRANSIT', 'BUYER_RECEIPT',
            'APB_RECEIVABLE', 'APB_COGS', 'BUYER_PAYMENT', 'APB_PAYMENT_RECEIVED'],
        'shopping' => ['PO_COMMITMENT', 'GR_ACCRUAL', 'PAYMENT'],
    ];

    public function __construct(private readonly I05OutletPaymentMappingService $outlets) {}

    /** @return array{0:array,1:bool} */
    public function scope(Request $request, string $company, string $domain): array
    {
        if (!in_array($domain, self::DOMAINS, true)) abort(404, 'Domain Finance I11 tidak dikenal.');
        if ($domain === 'shopping' && $company === 'APB') {
            throw ValidationException::withMessages(['company_code' => ['Outlet Shopping adalah pembelian BKJB/MDMF; APB hanya Stock Request intercompany.']]);
        }
        $this->outlets->assertReady($company);
        $legacyTables = $domain === 'stock'
            ? ['finance_purchasing_auto_events', 'wh_v3_outgoing_invoices',
                'wh_v3_goods_receipts', 'wh_v3_goods_receipt_items']
            : ['fnb_os_purchase_orders', 'fnb_os_goods_receipts', 'fnb_os_gr_batches',
                'fnb_os_po_finance_outbox', 'fnb_os_gr_finance_outbox'];
        foreach ([self::EVENTS[$domain], self::MAPS[$domain], 'finance_general_postings',
            'finance_outlet_company_mappings', 'stk_requests',
            I03CanonicalCoaService::MASTER, I06CanonicalGlBridgeService::MAP,
            ...$legacyTables] as $table) {
            if (!Schema::hasTable($table)) {
                throw ValidationException::withMessages(['setup' => ["I11 perlu {$table}; cek migrasi Finance V11 dan I03/I06."]]);
            }
        }
        $corporate = (bool) $request->attributes->get('outlet_scope_can_adjust', false)
            && !OutletScope::isLocked($request);
        // Stock Request APB has NULL outlet_id. Warehouse ownership cannot be
        // established from an APB outlet alias; allow corporate scope ONLY.
        if ($company === 'APB') {
            if (!$corporate) abort(403, 'Audit Stock Request APB PT-wide hanya untuk corporate scope.');
            return [[], true];
        }
        return [$this->outlets->allowedOutlets($request, $company), $corporate];
    }

    public function catalog(Request $request, string $company, string $domain): array
    {
        [$allowed, $corporate] = $this->scope($request, $company, $domain);
        return ['contract' => self::CONTRACT, 'domain' => $domain, 'company_code' => $company,
            'today' => CarbonImmutable::now('Asia/Makassar')->toDateString(),
            'business_timezone' => 'Asia/Makassar', 'default_marking' => 'UNMARKING',
            'outlets' => $company === 'APB' ? [] : DB::table('outlets')->whereIn('id', $allowed)
                ->orderBy('name')->get(['id', 'name'])->all(),
            'stages' => self::STAGES[$domain],
            'corporate_scope' => $corporate, 'apb_independent' => true,
            'posting_armed' => false, 'read_only' => true,
            'production_readiness' => self::GATE, 'gl_writes' => 0];
    }

    public function sources(Request $request, string $company, string $domain,
        ?string $outlet, string $from, string $to, string $marking): array
    {
        [$allowed] = $this->scope($request, $company, $domain);
        $this->assertWindow($from, $to);
        $query = DB::table(self::EVENTS[$domain].' as e')
            ->leftJoin('finance_general_postings as g', 'g.id', '=', 'e.general_posting_id')
            ->where('e.company_code', $company)->whereBetween('e.business_date', [$from, $to]);
        if ($company !== 'APB') {
            if ($outlet) {
                $this->outlets->requireOutlet($company, $outlet, $allowed);
                $query->where('e.outlet_id', $outlet);
            } else $query->whereIn('e.outlet_id', $allowed);
        } elseif ($outlet) {
            throw ValidationException::withMessages(['outlet_id' => ['Stock Request APB tidak punya outlet_id; pilih PT APB tanpa filter outlet.']]);
        }
        // An unposted commitment is shown as UNASSIGNED, not misrepresented
        // as UNMARKING; existing GP rows must match the selected marking.
        $rows = $query->where(function ($q) use ($marking): void {
            $q->where('g.marking', $marking);
            if ($marking === 'UNMARKING') $q->orWhereNull('g.id');
        })->orderByDesc('e.business_date')->orderByDesc('e.id')->limit(50)
            ->get(['e.id', 'e.stage', 'e.reference_id', 'e.company_code', 'e.outlet_id',
                'e.status', 'e.amount', 'e.business_date', 'e.general_posting_id',
                'g.marking as posting_marking', 'g.status as general_posting_status']);
        return ['contract' => self::CONTRACT, 'items' => $rows->all(), 'limit' => 50,
            'domain' => $domain, 'marking' => $marking, 'read_only' => true,
            'note' => 'Daftar event V11 existing, bukan seluruh PO/GR belum di-stage; event tanpa GP berstatus UNASSIGNED.',
            'db_writes' => 0];
    }

    public function preview(Request $request, string $company, string $domain,
        string $eventId, string $marking): array
    {
        [$allowed, $corporate] = $this->scope($request, $company, $domain);
        $event = DB::table(self::EVENTS[$domain])->where('company_code', $company)
            ->where('id', $eventId)->first();
        if (!$event) abort(404, 'Event tidak ada dalam PT/domain ini.');
        if ($company !== 'APB') {
            $this->outlets->requireOutlet($company, (string) $event->outlet_id, $allowed);
        }
        $issues = [];
        if (!in_array((string) $event->stage, self::STAGES[$domain], true)) {
            throw ValidationException::withMessages(['event_id' => ['Tahap economic event tidak dikenal.']]);
        }
        if ($company !== 'APB' && !DB::table('finance_outlet_company_mappings')
            ->where('company_code', $company)->where('outlet_id', $event->outlet_id)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $event->business_date))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $event->business_date))
            ->exists()) {
            $issues[] = 'HISTORICAL_PT_OUTLET_MAPPING_NOT_VERIFIED';
        }
        $gp = $event->general_posting_id ? DB::table('finance_general_postings')
            ->where('id', $event->general_posting_id)->first(['id', 'company_code', 'outlet_id',
                'marking', 'status', 'source_key', 'business_date']) : null;
        if ($gp && $gp->marking !== $marking) abort(404, 'Marking event berbeda dari filter; data tidak ditampilkan.');
        if (!$gp && $marking === 'MARKING') abort(404, 'Event tanpa GP bukan MARKING; ubah filter ke UNMARKING.');
        if ($event->general_posting_id && !$gp) $issues[] = 'DANGLING_GENERAL_POSTING_ID';
        if ($gp && ((string) $gp->company_code !== $company
            || (string) ($gp->outlet_id ?? '') !== (string) ($event->outlet_id ?? '')
            || (string) $gp->business_date !== (string) $event->business_date)) {
            $issues[] = 'GENERAL_POSTING_SCOPE_DATE_MISMATCH';
        }
        if (!$gp && $event->stage !== 'PO_COMMITMENT') $issues[] = 'GENERAL_POSTING_NOT_LINKED';
        if ($gp && $gp->status === 'POSTED') $issues[] = 'SOURCE_ALREADY_POSTED_NEVER_DUPLICATE';
        if (!$gp) $issues[] = 'MARKING_UNASSIGNED_NO_GENERAL_POSTING';

        $snapshot = json_decode((string) $event->source_snapshot, true);
        if (!is_array($snapshot) || (string) ($snapshot['company_code'] ?? '') !== $company
            || (string) ($snapshot['stage'] ?? '') !== (string) $event->stage
            || (string) ($snapshot['reference_id'] ?? '') !== (string) $event->reference_id
            || (string) ($snapshot['business_date'] ?? '') !== (string) $event->business_date) {
            $issues[] = 'SOURCE_SNAPSHOT_IDENTITY_MISMATCH';
            $snapshot = [];
        }
        $value = self::cents((string) $event->amount);
        if ($value <= 0) $issues[] = 'NON_POSITIVE_EVENT_AMOUNT';
        $roles = $this->roles($domain, $event, $issues);
        $lines = []; $debit = 0; $credit = 0; $mapped = [];
        $bankKey = $domain === 'stock' ? (string) ($snapshot['treasury_key'] ?? '')
            : (string) ($snapshot['bank_key'] ?? '');
        $counterparty = $domain === 'stock' ? $this->counterparty($event, $issues) : null;
        foreach ($roles as $spec) {
            [$role, $dr, $cr] = $spec;
            $key = $role === 'BANK' ? $bankKey : '';
            $found = $this->canonicalRole($company, $domain, (string) ($event->outlet_id ?? ''),
                $role, $key, $counterparty, $issues);
            $mapped[$role] = $found;
            $debit += $dr; $credit += $cr;
            $lines[] = ['role' => $role, 'code' => $found['code'] ?? null,
                'name' => $found['name'] ?? 'MAPPING CANONICAL BELUM TERKONFIRMASI',
                'legacy_v11_coa_id' => $found['v11_coa_id'] ?? null,
                'debit' => self::money($dr), 'credit' => self::money($cr)];
        }
        if ($domain === 'stock') $this->stockDocuments($event, $counterparty, $issues);
        else $this->shoppingDocuments($event, $issues);
        $this->legacyCollisions($domain, $event, $issues);

        $pair = $domain === 'stock' ? $this->intercompanyPair($event, $corporate) : null;
        if ($pair && $pair['is_elimination_candidate']) $issues[] = 'INTERCOMPANY_ELIMINATION_REQUIRED_NOT_EXECUTED';
        $issues[] = 'I06_CANONICAL_GL_CUTOVER_NOT_ARMED';
        $issues[] = 'SOURCE_FINGERPRINT_AND_STOCK_VALUATION_REPLAY_PENDING';
        if ($debit !== $credit || ($value > 0 && !$lines)) $issues[] = 'JOURNAL_AMOUNT_NOT_BALANCED';

        return ['contract' => self::CONTRACT, 'mode' => 'READ_ONLY_INTERCOMPANY_PURCHASING_COA_AUDIT',
            'domain' => $domain, 'company_code' => $company, 'event_id' => $eventId,
            'stage' => (string) $event->stage, 'source_status' => (string) $event->status,
            'business_date' => (string) $event->business_date, 'outlet_id' => $event->outlet_id,
            'marking' => $gp?->marking ?? 'UNASSIGNED', 'general_posting_status' => $gp?->status,
            'amount' => self::money(max(0, $value)), 'lines' => $lines,
            'total_debit' => self::money($debit), 'total_credit' => self::money($credit),
            'balanced_by_amount' => $value > 0 ? $debit === $credit && $debit > 0 : false,
            'is_non_ledger_commitment' => (string) $event->stage === 'PO_COMMITMENT',
            'source_accounting_verified' => false, 'intercompany' => $pair,
            'blockers' => array_values(array_unique($issues)), 'posting_armed' => false,
            'production_readiness' => self::GATE, 'db_writes' => 0, 'gl_writes' => 0,
        ];
    }

    private function roles(string $domain, object $event, array &$issues): array
    {
        $amount = self::cents((string) $event->amount);
        if ($amount < 0) $amount = 0;
        if ($event->stage === 'PO_COMMITMENT') return [];
        if ($domain === 'stock') {
            [$debit, $credit] = match ((string) $event->stage) {
                'DISPATCH_TRANSIT' => ['TRANSIT', 'INVENTORY'],
                'BUYER_RECEIPT' => ['INVENTORY', 'INTERCOMPANY_AP'],
                'APB_RECEIVABLE' => ['INTERCOMPANY_AR', 'INTERCOMPANY_SALES'],
                'APB_COGS' => ['INTERCOMPANY_COGS', 'TRANSIT'],
                'BUYER_PAYMENT' => ['INTERCOMPANY_AP', 'BANK'],
                'APB_PAYMENT_RECEIVED' => ['BANK', 'INTERCOMPANY_AR'],
                default => ['', ''],
            };
            return [[$debit, $amount, 0], [$credit, 0, $amount]];
        }
        if ($event->stage === 'PAYMENT') {
            return [['SUPPLIER_AP', $amount, 0], ['BANK', 0, $amount]];
        }
        $stock = self::cents((string) ($event->inventory_amount ?? '0'));
        $tax = self::cents((string) ($event->input_tax_amount ?? '0'));
        $delta = $amount - $stock - $tax;
        if ($stock <= 0 || $tax < 0) $issues[] = 'INVALID_GR_STOCK_VALUATION_OR_INPUT_TAX';
        if (abs($delta) !== self::cents((string) ($event->variance_amount ?? '0'))) {
            $issues[] = 'GR_INVOICE_STOCK_TAX_VARIANCE_MISMATCH';
        }
        $result = [['INVENTORY', max(0, $stock), 0], ['SUPPLIER_AP', 0, $amount]];
        if ($tax > 0) $result[] = ['INPUT_TAX', $tax, 0];
        if ($delta > 0) $result[] = ['PRICE_VARIANCE', $delta, 0];
        if ($delta < 0) $result[] = ['PRICE_VARIANCE', 0, -$delta];
        return $result;
    }

    private function canonicalRole(string $company, string $domain, string $outlet, string $role,
        string $bankKey, ?string $counterparty, array &$issues): ?array
    {
        $q = DB::table(self::MAPS[$domain])->where('company_code', $company)
            ->where('role', $role)->where('treasury_key', $bankKey)->where('is_active', true);
        if ($domain === 'shopping') $q->where('outlet_id', $outlet);
        else $q->where(fn ($x) => $x->whereNull('outlet_id')
            ->when($outlet !== '', fn ($z) => $z->orWhere('outlet_id', $outlet)))
            ->orderByRaw('CASE WHEN outlet_id IS NULL THEN 1 ELSE 0 END');
        $maps = $q->limit(3)->get(['v11_coa_id', 'outlet_id']);
        if ($maps->isEmpty()) {
            $issues[] = 'V11_ROLE_MAPPING_MISSING:'.$role;
            return null;
        }
        $chosen = $maps->first();
        if ($domain === 'stock' && $outlet !== '' && $role === 'INVENTORY'
            && !$chosen->outlet_id) $issues[] = 'INVENTORY_ROLE_USING_PT_WIDE_MAPPING_VERIFY_OUTLET';
        $same = $maps->filter(fn ($m) => (string) ($m->outlet_id ?? '') === (string) ($chosen->outlet_id ?? ''));
        if ($same->count() > 1) $issues[] = 'V11_ROLE_MAPPING_AMBIGUOUS:'.$role;
        $bridges = DB::table(I06CanonicalGlBridgeService::MAP.' as m')
            ->join(I03CanonicalCoaService::MASTER.' as c', 'c.id', '=', 'm.canonical_coa_id')
            ->where('m.company_code', $company)->where('m.v11_coa_id', $chosen->v11_coa_id)
            ->where('c.company_code', $company)
            ->where('c.workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256)
            ->limit(2)->get(['m.status', 'm.is_active', 'c.code', 'c.name',
                'c.account_type', 'c.is_active as coa_active', 'c.is_postable', 'c.is_header']);
        if ($bridges->count() !== 1) {
            $issues[] = 'I06_V11_TO_CANONICAL_CROSSWALK_NOT_UNIQUE:'.$role;
            return ['v11_coa_id' => (string) $chosen->v11_coa_id];
        }
        $coa = $bridges->first();
        if ($coa->status !== 'APPROVED' || !(bool) $coa->is_active
            || !(bool) $coa->coa_active || !(bool) $coa->is_postable || (bool) $coa->is_header) {
            $issues[] = 'I06_CANONICAL_LEAF_UNAPPROVED_OR_INACTIVE:'.$role;
        }
        $code = (string) $coa->code; $name = (string) $coa->name;
        $type = (string) $coa->account_type;
        $valid = match ($role) {
            'INVENTORY' => $type === 'ASSET' && str_starts_with($code, '105') && !str_starts_with($code, '10509'),
            'TRANSIT' => $type === 'ASSET' && str_starts_with($code, '10509'),
            'INTERCOMPANY_AR' => $type === 'ASSET' && str_starts_with($code, '10407')
                && ($counterparty === null || str_contains(mb_strtoupper($name), 'PT '.$counterparty)),
            'INTERCOMPANY_AP' => $type === 'LIABILITY' && str_starts_with($code, '20103')
                && str_contains(mb_strtoupper($name), 'PT APB'),
            'SUPPLIER_AP' => $type === 'LIABILITY' && str_starts_with($code, '201'),
            'INTERCOMPANY_SALES' => $type === 'REVENUE' && str_starts_with($code, '4'),
            'INTERCOMPANY_COGS' => in_array($type, ['EXPENSE', 'OTHER_EXPENSE'], true)
                && str_starts_with($code, '5'),
            'BANK' => $type === 'ASSET' && str_starts_with($code, '102'),
            'INPUT_TAX' => $type === 'ASSET' && (str_contains(mb_strtoupper($name), 'PAJAK')
                || str_contains(mb_strtoupper($name), 'PPN')),
            'PRICE_VARIANCE' => in_array($type, ['EXPENSE', 'OTHER_EXPENSE', 'REVENUE'], true),
            default => false,
        };
        if (!$valid) $issues[] = 'CANONICAL_ACCOUNT_ROLE_WRONG_PT_TYPE_OR_COUNTERPARTY:'.$role;
        return ['v11_coa_id' => (string) $chosen->v11_coa_id, 'code' => $code, 'name' => $name];
    }

    private function counterparty(object $event, array &$issues): ?string
    {
        if ($event->company_code !== 'APB') return 'APB';
        $buyer = DB::table('stk_requests as r')
            ->join('finance_outlet_company_mappings as m', 'm.outlet_id', '=', 'r.outlet_id')
            ->where('r.id', $event->request_id)->where('m.is_active', true)
            ->whereIn('m.company_code', ['BKJB', 'MDMF'])
            ->where(fn ($q) => $q->whereNull('m.effective_from')->orWhereColumn('m.effective_from', '<=', 'r.request_date'))
            ->where(fn ($q) => $q->whereNull('m.effective_to')->orWhereColumn('m.effective_to', '>=', 'r.request_date'))
            ->limit(2)->distinct()->pluck('m.company_code')->all();
        if (count($buyer) !== 1) {
            $issues[] = 'APB_BUYER_COMPANY_AT_REQUEST_DATE_AMBIGUOUS';
            return null;
        }
        return (string) $buyer[0];
    }

    private function stockDocuments(object $e, ?string $counterparty, array &$issues): void
    {
        if ($e->company_code === 'APB' && !$e->warehouse_id) $issues[] = 'APB_WAREHOUSE_OWNERSHIP_NOT_VERIFIED';
        if ($e->invoice_id) {
            $inv = DB::table('wh_v3_outgoing_invoices')->where('id', $e->invoice_id)
                ->first(['id', 'source_id', 'destination_id', 'grand_total', 'stock_valuation_total']);
            if (!$inv || (string) $inv->source_id !== (string) $e->request_id) {
                $issues[] = 'STOCK_INVOICE_REQUEST_LINK_MISMATCH';
            }
            if ($inv && DB::table('wh_v3_goods_receipts as g')
                ->join('wh_v3_goods_receipt_items as gi', 'gi.goods_receipt_id', '=', 'g.id')
                ->where('g.outgoing_invoice_id', $inv->id)->where('gi.not_received_qty_base', '>', 0)->exists()) {
                $issues[] = 'PARTIAL_GR_COST_ALLOCATION_NEEDS_FINANCE_APPROVAL';
            }
        }
        if ($e->company_code === 'APB' && !$counterparty) $issues[] = 'INTERCOMPANY_COUNTERPARTY_MISSING';
    }

    private function shoppingDocuments(object $e, array &$issues): void
    {
        $po = DB::table('fnb_os_purchase_orders')->where('id', $e->po_id)
            ->first(['id', 'outlet_id', 'status']);
        if (!$po || (string) $po->outlet_id !== (string) $e->outlet_id) {
            $issues[] = 'SHOPPING_PO_OUTLET_LINK_MISMATCH';
        }
        if ($e->stage === 'GR_ACCRUAL') {
            $gr = DB::table('fnb_os_goods_receipts')->where('id', $e->gr_id)
                ->first(['id', 'po_id', 'outlet_id', 'status']);
            if (!$gr || (string) $gr->po_id !== (string) $e->po_id
                || (string) $gr->outlet_id !== (string) $e->outlet_id || $gr->status !== 'completed') {
                $issues[] = 'GR_PO_OUTLET_OR_FINAL_STATUS_MISMATCH';
            }
            if (!DB::table('fnb_os_gr_batches')->where('gr_id', $e->gr_id)
                ->where('mode', 'final')->where('status', 'posted')->exists()) {
                $issues[] = 'GR_FINAL_RELEASED_STOCK_EVIDENCE_NOT_VERIFIED';
            }
        }
    }

    private function legacyCollisions(string $domain, object $e, array &$issues): void
    {
        if ($domain === 'stock') {
            if (!$e->invoice_id) return;
            $grId = DB::table('wh_v3_outgoing_invoices')->where('id', $e->invoice_id)->value('goods_receipt_id');
            if (!$grId) return;
            if (DB::table('finance_purchasing_auto_events')
                ->where('event_key', 'STOCK_REQUEST_GR:'.$grId)->whereIn('status', ['DRAFT', 'POSTED'])->exists()
                || DB::table('finance_general_postings')->where('source_key', 'FIN-PUR-STOCK-GR:'.$grId)
                    ->whereIn('status', ['DRAFT', 'POSTED'])->exists()) {
                $issues[] = 'LEGACY_STOCK_RECEIPT_POSTING_COLLISION';
            }
            return;
        }
        $po = (string) $e->po_id;
        $gr = (string) ($e->gr_id ?? '');
        $legacy = DB::table('fnb_os_po_finance_outbox')->where('po_id', $po)
            ->where(fn ($q) => $q->where('status', 'posted')->orWhereNotNull('finance_journal_id'))->exists();
        if ($gr) $legacy = $legacy || DB::table('fnb_os_gr_finance_outbox')->where('gr_id', $gr)
            ->where(fn ($q) => $q->where('status', 'posted')->orWhereNotNull('finance_journal_id'))->exists();
        if ($legacy || DB::table('finance_general_postings')
            ->whereIn('source_key', array_filter(['FNB-OS-PO:'.$po, $gr ? 'FNB-OS-GR:'.$gr : null]))
            ->whereIn('status', ['DRAFT', 'POSTED'])->exists()) {
            $issues[] = 'LEGACY_OUTLET_SHOPPING_POSTING_COLLISION';
        }
    }

    private function intercompanyPair(object $e, bool $corporate): array
    {
        if (!$corporate || !$e->invoice_id) {
            return ['visibility' => 'RESTRICTED_OR_NO_INVOICE', 'is_elimination_candidate' => false];
        }
        $items = DB::table(self::EVENTS['stock'])->where('invoice_id', $e->invoice_id)
            ->whereIn('stage', ['BUYER_RECEIPT', 'APB_RECEIVABLE', 'APB_COGS'])
            ->whereIn('status', ['DRAFT', 'POSTED'])->limit(5)
            ->get(['stage', 'company_code', 'status', 'amount']);
        $buyer = $items->first(fn ($x) => $x->stage === 'BUYER_RECEIPT');
        $seller = $items->first(fn ($x) => $x->stage === 'APB_RECEIVABLE');
        $cogs = $items->first(fn ($x) => $x->stage === 'APB_COGS');
        $pair = $buyer && $seller && in_array($buyer->company_code, ['BKJB', 'MDMF'], true)
            && $seller->company_code === 'APB' && $buyer->status === 'POSTED'
            && $seller->status === 'POSTED' && (string) $buyer->amount === (string) $seller->amount;
        return ['visibility' => 'CORPORATE_PT_PAIR', 'invoice_id' => (string) $e->invoice_id,
            'buyer_status' => $buyer?->status, 'apb_receivable_status' => $seller?->status,
            'apb_cogs_status' => $cogs?->status, 'is_elimination_candidate' => (bool) $pair,
            'elimination_posted' => false,
            'note' => 'Pasangan buyer AP dan seller APB AR + APB sale/COGS bukan satu GL. Eliminasi konsolidasi perlu signoff Finance dan referensi jurnal.' ];
    }

    private function assertWindow(string $from, string $to): void
    {
        if ($from > $to || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 31) {
            throw ValidationException::withMessages(['date_from' => ['Audit maksimal 31 hari per permintaan.']]);
        }
    }

    public static function cents(mixed $value): int
    {
        $s = trim((string) $value);
        if (!preg_match('/^-?(?:0|[1-9][0-9]{0,10})(?:\.[0-9]{1,2})?$/D', $s)) {
            throw ValidationException::withMessages(['amount' => ['Nilai decimal maksimum dua sen, bukan float/exponent.']]);
        }
        $negative = str_starts_with($s, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($s, '-'), 2), 2, '');
        $c = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        return $negative ? -$c : $c;
    }

    public static function money(int $c): string
    {
        return ($c < 0 ? '-' : '').intdiv(abs($c), 100).'.'
            .str_pad((string) (abs($c) % 100), 2, '0', STR_PAD_LEFT);
    }
}
