<?php

namespace App\Services\OutletShopping;

use App\Support\Finance\FinanceScopeResolver;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/** V21-I08. Non-blocking, opt-in immediate Finance posting after valid economic transitions. */
final class OutletShoppingAutoPostingService
{
    public function __construct(
        private readonly OutletShoppingFinancePostingService $posting,
        private readonly FinanceScopeResolver $scope,
    ) {
    }

    public function saveSetting(string $outletId, bool $enabled, ?string $actorId): array
    {
        $company = (string) $this->scope->resolve(null, $outletId)['company_code'];
        DB::transaction(function () use ($company, $outletId, $enabled, $actorId): void {
            $mapping = DB::table('fnb_os_finance_account_mappings')
                ->where('company_code', $company)->where('outlet_id', $outletId)
                ->where('is_active', true)->lockForUpdate()->first();
            if (! $mapping) {
                throw new InvalidArgumentException('Simpan mapping COA Finance PT/outlet yang valid sebelum mengaktifkan Auto Post.');
            }
            DB::table('fnb_os_finance_account_mappings')->where('id', $mapping->id)->update([
                'auto_post_on_transition' => $enabled,
                'updated_by_user_id' => $actorId, 'updated_at' => now(),
            ]);
        }, 3);
        return ['company_code' => $company, 'outlet_id' => $outletId,
            'auto_post_on_transition' => $enabled];
    }

    public function afterPoRealized(string $poId, string $outletId, ?string $actorId): array
    {
        try {
            if (! $this->enabled($outletId)) return ['status' => 'queued', 'reason' => 'manual_or_scheduler'];
            $po = DB::table('fnb_os_purchase_orders')->where('id', $poId)
                ->where('outlet_id', $outletId)->first(['id', 'status']);
            if (! $po || $po->status !== 'completed') return ['status' => 'queued', 'reason' => 'po_not_realized'];
            $event = DB::table('fnb_os_po_finance_outbox')->where('po_id', $poId)
                ->where('outlet_id', $outletId)->first(['id']);
            if (! $event) return ['status' => 'queued', 'reason' => 'po_outbox_missing'];
            return $this->posting->processOne('PO', (string) $event->id, $outletId, $actorId);
        } catch (Throwable $error) {
            // A Finance issue must not undo an already committed PO/invoice transaction.
            report($error);
            return ['status' => 'queued', 'reason' => 'finance_unavailable'];
        }
    }

    public function afterGrCompleted(string $grId, string $outletId, ?string $actorId): array
    {
        try {
            if (! $this->enabled($outletId)) return ['status' => 'queued', 'reason' => 'manual_or_scheduler'];
            $gr = DB::table('fnb_os_goods_receipts')->where('id', $grId)
                ->where('outlet_id', $outletId)->first(['id', 'po_id', 'status']);
            if (! $gr || $gr->status !== 'completed') return ['status' => 'queued', 'reason' => 'gr_not_completed'];
            $poEvent = DB::table('fnb_os_po_finance_outbox')->where('po_id', $gr->po_id)
                ->where('outlet_id', $outletId)->first(['id', 'status']);
            if (! $poEvent) return ['status' => 'queued', 'reason' => 'po_outbox_missing'];
            if ($poEvent->status !== 'posted') {
                $parent = $this->posting->processOne('PO', (string) $poEvent->id, $outletId, $actorId);
                if (($parent['status'] ?? null) !== 'posted') {
                    return ['status' => 'queued', 'reason' => 'po_finance_not_posted', 'po_finance_status' => $parent['status'] ?? null];
                }
            }
            $grEvent = DB::table('fnb_os_gr_finance_outbox')->where('gr_id', $grId)
                ->where('outlet_id', $outletId)->first(['id']);
            if (! $grEvent) return ['status' => 'queued', 'reason' => 'gr_outbox_missing'];
            return $this->posting->processOne('GR', (string) $grEvent->id, $outletId, $actorId);
        } catch (Throwable $error) {
            // Preserve GR stock completion. Outbox remains available for Finance retry/CLI.
            report($error);
            return ['status' => 'queued', 'reason' => 'finance_unavailable'];
        }
    }

    private function enabled(string $outletId): bool
    {
        $company = (string) $this->scope->resolve(null, $outletId)['company_code'];
        return DB::table('fnb_os_finance_account_mappings')
            ->where('company_code', $company)->where('outlet_id', $outletId)
            ->where('is_active', true)->where('auto_post_on_transition', true)->exists();
    }
}
