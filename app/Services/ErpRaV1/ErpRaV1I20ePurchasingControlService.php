<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Services\ErpPdFixV1\I25PoCommitmentReadService;
use App\Services\ErpV11\I10GeneralPostingBridgeService;
use App\Services\Finance\FinanceGeneralPostingService;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * ERP-RA-V1-I20E. Purchasing owns control, General Posting owns accounting.
 * Cancellation is a reversible hold on a source-linked GP DRAFT, never an orphaning DELETE.
 * A posted GP is reversed only by the existing atomic GL reversal writer.
 */
final class ErpRaV1I20ePurchasingControlService
{
    private const TABLE = 'erp_ra_i20e_gp_controls';
    private const LINKS = [
        'erp_ra_i20b_po_accrual_links' => 'ERP_RA_I20B:',
        'erp_ra_i20c_transfer_gp_links' => 'ERP_RA_I20C:',
        'erp_ra_i20d_gp_links' => 'ERP_RA_I20D:',
    ];

    public function __construct(
        private readonly I25PoCommitmentReadService $reader,
        private readonly I10GeneralPostingBridgeService $bridge,
        private readonly FinanceGeneralPostingService $general,
    ) {}

    private function source(Request $request, string $gpId): array
    {
        if (!Schema::hasTable(self::TABLE)) {
            throw new InvalidArgumentException('Migrasi I20-E belum dijalankan.');
        }
        $user = $request->user();
        if (!$user || !$user->is_active || str_starts_with(strtolower((string) ($user->currentAccessToken()?->name ?? '')), 'pos')) {
            throw new AuthorizationException('Hanya operator Finance Backoffice aktif.');
        }
        $matches = [];
        foreach (self::LINKS as $table => $identity) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException('Migrasi Purchasing GP belum lengkap.');
            $link = DB::table($table)->where('general_posting_id', $gpId)->first();
            if ($link) $matches[] = [$table, $identity, $link];
        }
        if (count($matches) !== 1) throw new InvalidArgumentException('GP harus tertaut tepat satu tahap I20 Purchasing.');
        [$table, $prefix, $link] = $matches[0];
        $gp = $this->bridge->ensureI10($gpId);
        $company = (string) $link->company_code;
        $requestId = (string) $link->request_id;
        $source = DB::table('pur_v2_requests')->where('id', $requestId)
            ->where('company_code', $company)->first(['id','company_code','outlet_id','mode']);
        if (!$source || (string) $gp->company_code !== $company
            || (string) ($gp->outlet_id ?? '') !== (string) ($source->outlet_id ?? '')) {
            throw new InvalidArgumentException('Tautan GP tidak sesuai PT/Outlet Purchasing.');
        }
        $metadata = json_decode((string) $gp->metadata, true);
        $identity = (string) ($metadata['v11_i10']['source_identity'] ?? '');
        if (!str_starts_with($identity, $prefix)) {
            throw new InvalidArgumentException('Identitas sumber GP tidak cocok dengan tahap Purchasing.');
        }

        if ((string) $source->mode === 'PENGAJUAN') {
            $visible = $this->reader->list($request, $company, 10, $requestId)['items'] ?? [];
            if (count($visible) !== 1 || (string) $visible[0]['request_id'] !== $requestId) {
                // Cancelled/closed PO is absent from the I25 active queue, but Finance
                // must still be able to reverse its already-linked journal safely.
                if (!DB::table('pur_v2_purchase_orders')->where('request_id', $requestId)
                    ->where('company_code', $company)->exists()) {
                    throw new AuthorizationException('PR/PO tidak memiliki chain valid.');
                }
                $this->assertFinanceScope($request, $company, $source->outlet_id);
            }
        } elseif ((string) $source->mode === 'REIMBURSE' && $table === 'erp_ra_i20d_gp_links') {
            $this->assertFinanceScope($request, $company, $source->outlet_id);
        } else {
            throw new AuthorizationException('Mode atau tahap Purchasing tidak didukung.');
        }
        return [$gp, $link, $source, $table];
    }

    private function assertFinanceScope(Request $request, string $company, ?string $outlet): void
    {
        app(\App\Support\Finance\FinanceScopeResolver::class)->resolve($company, null);
        $scope = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        $ids = array_values(array_filter(array_map('strval', $scope['outlet_ids'] ?? [])));
        $corporate = (bool) $request->attributes->get('outlet_scope_can_adjust', false)
            && !OutletScope::isLocked($request);
        if ($outlet === null) {
            if (!$corporate) throw new AuthorizationException('Scope Finance PT ditolak.');
            return;
        }
        if (!in_array((string) $outlet, $ids, true)
            || !DB::table('finance_outlet_company_mappings')->where('outlet_id', $outlet)
                ->where('company_code', $company)->where('is_active', true)
                ->where(fn($q) => $q->whereNull('effective_from')
                    ->orWhereDate('effective_from', '<=', now('Asia/Jakarta')->toDateString()))
                ->where(fn($q) => $q->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', now('Asia/Jakarta')->toDateString()))->exists()) {
            throw new AuthorizationException('Outlet/PT Finance tidak aktif atau di luar scope.');
        }
    }

    public function show(Request $request, string $gpId): array
    {
        [$gp, $link, $source, $table] = $this->source($request, $gpId);
        $control = DB::table(self::TABLE)->where('general_posting_id', $gpId)->first();
        $data = $this->general->show($gpId);
        return [
            'contract' => 'ERP-RA-V1-I20E', 'mode' => 'CONTROLLED',
            'general_posting' => $data,
            'control_status' => (string) ($control->control_status ?? 'ACTIVE'),
            'control_version' => (int) ($control->version ?? 0),
            'source' => ['request_id' => $source->id, 'company_code' => $source->company_code,
                'mode' => $source->mode, 'stage' => $table === 'erp_ra_i20d_gp_links'
                    ? (string) $link->leg_code : ($table === 'erp_ra_i20b_po_accrual_links' ? 'PO_ACCRUAL' : 'TRANSFER_PAYMENT')],
        ];
    }

    /** Enrich only the Reimburse documents already visible through the I06 Finance reader. */
    /** ERP_RA_V1_I20F: reimburse GP ledger link is proven, not inferred. */
    private static function activeGpGlStatus(string $gpId, string $company): string
    {
        $links = DB::table('finance_general_posting_journals')->where('general_posting_id', $gpId)
            ->whereNull('reversal_journal_id')->limit(2)->get();
        if ($links->count() !== 1) return 'RECONCILE_I20F_GL';
        $entry = DB::table('finance_journal_entries')->where('id', $links[0]->journal_entry_id)
            ->where('company_code', $company)->where('status', 'POSTED')->first(['total_debit','total_credit']);
        if (!$entry || (float) $entry->total_debit <= 0 || round((float) $entry->total_debit, 2)
            !== round((float) $entry->total_credit, 2)) return 'RECONCILE_I20F_GL';
        return 'POSTED_CONFIRMED';
    }
    public function reimburseStages(Request $request, string $company, array $requestIds): array
    {
        if (!in_array($company, ['BKJB','MDMF'], true) || count($requestIds) > 40
            || count($requestIds) !== count(array_unique($requestIds))) {
            throw new InvalidArgumentException('Parameter Reimburse di luar batas.');
        }
        foreach ($requestIds as $id) {
            if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $id) !== 1) {
                throw new InvalidArgumentException('ID Reimburse tidak valid.');
            }
        }
        if ($requestIds === []) return ['items' => [], 'database_writes' => 0];
        $links = DB::table('erp_ra_i20d_gp_links')->where('company_code', $company)
            ->whereIn('request_id', $requestIds)->whereIn('leg_code', ['REIMBURSE_ACCRUAL','REIMBURSE_PAYMENT'])
            ->limit(81)->get();
        if ($links->count() > 80) throw new InvalidArgumentException('Batas pembacaan Reimburse terlampaui.');
        $items = [];
        foreach ($links as $link) {
            [, , $source] = $this->source($request, (string) $link->general_posting_id);
            if ((string) $source->mode !== 'REIMBURSE' || (string) $source->company_code !== $company) {
                throw new AuthorizationException('Reimburse lintas PT/mode ditolak.');
            }
            $gp = DB::table('finance_general_postings')->where('id', $link->general_posting_id)
                ->first(['id','status','posting_no']);
            $control = DB::table(self::TABLE)->where('general_posting_id', $link->general_posting_id)->first();
            $items[(string) $link->request_id][] = [
                'stage' => 'I20D_'.(string) $link->leg_code, 'non_ledger' => false,
                'general_posting_id' => $gp?->id, 'posting_no' => $gp?->posting_no,
                'gp_status' => (string) ($control?->control_status ?? '') === 'CANCELLED'
                    && $gp?->status === 'DRAFT' ? 'CANCELLED' : ($gp?->status ?? 'BROKEN_LINK'),
                'gl_status' => $gp?->status === 'POSTED' ? self::activeGpGlStatus((string) $gp->id, $company) : 'NOT_POSTED',
            ];
        }
        return ['items' => $items, 'database_writes' => 0];
    }

    public function correct(Request $request, string $gpId, array $data): array
    {
        return DB::transaction(function () use ($request, $gpId, $data): array {
            [$gp] = $this->source($request, $gpId);
            $gp = DB::table('finance_general_postings')->where('id', $gpId)->lockForUpdate()->first();
            if (!$gp) throw new InvalidArgumentException('General Posting tidak tersedia.');
            $this->assertActive($gpId);
            if ((string) $gp->status !== 'DRAFT') throw new InvalidArgumentException('Unpost jurnal terlebih dahulu.');
            $prepared = $this->bridge->prepare((string) $gp->company_code,
                $gp->outlet_id ? (string) $gp->outlet_id : null, $data['lines']);
            $this->general->correctDraft($gpId, [...$data, 'lines' => array_map(static fn (array $line): array => [
                'account_id' => $line['legacy_coa_id'], 'debit' => $line['debit'],
                'credit' => $line['credit'], 'description' => $line['description'],
            ], $prepared['lines'])], (string) $request->user()->getKey());
            return $this->show($request, $gpId);
        }, 3);
    }

    public function control(Request $request, string $gpId, string $action, string $reason, int $expectedVersion): array
    {
        return DB::transaction(function () use ($request, $gpId, $action, $reason, $expectedVersion): array {
            [$gp, $link, $source] = $this->source($request, $gpId);
            $gp = DB::table('finance_general_postings')->where('id', $gpId)->lockForUpdate()->first();
            if (!$gp) throw new InvalidArgumentException('General Posting tidak tersedia.');
            $existing = DB::table(self::TABLE)->where('general_posting_id', $gpId)->lockForUpdate()->first();
            if ((int) ($existing->version ?? 0) !== $expectedVersion) {
                throw new InvalidArgumentException('Status kontrol berubah, muat ulang detail.');
            }
            $status = (string) ($existing->control_status ?? 'ACTIVE');
            if ($action === 'CANCEL' && $status === 'CANCELLED') throw new InvalidArgumentException('Draft sudah dibatalkan.');
            if ($action === 'RESTORE' && $status !== 'CANCELLED') throw new InvalidArgumentException('Tidak ada pembatalan untuk dipulihkan.');
            if ($action === 'REVERSE' && ($status === 'CANCELLED' || (string) $gp->status !== 'POSTED')) {
                throw new InvalidArgumentException('Reversal hanya untuk GP POSTED aktif.');
            }
            if ($action === 'CANCEL' && !in_array((string) $gp->status, ['DRAFT','POSTED'], true)) {
                throw new InvalidArgumentException('Status GP tidak bisa dibatalkan.');
            }

            // All GL mutations remain within the original Finance service transaction.
            if ($action === 'REVERSE' || ($action === 'CANCEL' && (string) $gp->status === 'POSTED')) {
                $this->general->reopen($gpId, $reason, (string) $request->user()->getKey());
            }
            $next = $action === 'CANCEL' ? 'CANCELLED' : 'ACTIVE';
            $history = $existing ? (json_decode((string) $existing->history, true) ?: []) : [];
            $history[] = [ 'action' => $action, 'reason' => $reason,
                'actor_user_id' => (string) $request->user()->getKey(),
                'at' => now()->toIso8601String(), 'from' => $status, 'to' => $next ];
            $changes = ['control_status' => $next, 'version' => $expectedVersion + 1,
                'history' => json_encode(array_slice($history, -100), JSON_UNESCAPED_UNICODE),
                'updated_at' => now()];
            if ($existing) DB::table(self::TABLE)->where('general_posting_id', $gpId)->update($changes);
            else DB::table(self::TABLE)->insert($changes + [
                'id' => (string) Str::ulid(), 'general_posting_id' => $gpId,
                'request_id' => $source->id, 'company_code' => $source->company_code,
                'created_at' => now(),
            ]);
            return $this->show($request, $gpId);
        }, 3);
    }

    private function assertActive(string $gpId): void
    {
        if (DB::table(self::TABLE)->where('general_posting_id', $gpId)->where('control_status', 'CANCELLED')->exists()) {
            throw new InvalidArgumentException('Draft dibatalkan. Pulihkan melalui Purchasing Posting sebelum koreksi.');
        }
    }
}
