<?php

namespace App\Services;

use App\Models\Sale;
use App\Models\SaleCancelRequest;
use App\Models\SaleItem;
use App\Models\User;
use App\Support\SaleAmountBreakdown;
use App\Support\SaleRounding;
use App\Support\SaleStatuses;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class SaleAdjustmentService
{
    public function approveCancelBill(SaleCancelRequest $request, User $decider, ?string $note = null): SaleCancelRequest
    {
        $sale = $request->sale;
        if ($sale && (string) $sale->status === SaleStatuses::PAID) {
            $sale->status = SaleStatuses::VOID;
            $sale->save();
        }

        $request->decided_by_user_id = (string) $decider->id;
        $request->decided_by_name = $decider->name;
        $request->decided_at = now();
        $request->decision_note = $note;
        $request->status = SaleCancelRequest::STATUS_APPROVED;
        $request->save();

        $this->touchSaleSummary($sale ?: ($request->sale_id ?? ''), 'cancel_bill_approved');

        return $request->refresh();
    }

    public function approveVoidItems(SaleCancelRequest $request, User $decider, ?string $note = null): SaleCancelRequest
    {
        $sale = $request->sale;
        if (! $sale) {
            throw ValidationException::withMessages([
                'sale_id' => ['Sale not found.'],
            ]);
        }
        if ((string) $sale->status !== SaleStatuses::PAID) {
            throw ValidationException::withMessages([
                'sale_id' => ['Only PAID sales can be voided.'],
            ]);
        }

        if (\App\Support\VersionedVoidV4::isV4($sale)) {
            return \Illuminate\Support\Facades\DB::transaction(function () use ($request,$decider,$note) {
                $sale = Sale::query()->lockForUpdate()->findOrFail($request->sale_id);
                $request = SaleCancelRequest::query()->lockForUpdate()->findOrFail($request->id);
                if ($request->status !== SaleCancelRequest::STATUS_PENDING) throw ValidationException::withMessages(['void_items'=>['Request already decided.']]);
                $request->setRelation('sale',$sale);
                $request->decided_by_user_id = (string) $decider->id;
                $request->decided_by_name = $decider->name;
                $request->decided_at = now();
                $request->decision_note = $note;
                $this->applyVersionedVoid($request,$decider);
                $request->status = SaleCancelRequest::STATUS_APPROVED;
                $request->save();
                return $request->refresh();
            });
        }

        $itemIds = collect($request->void_item_ids ?: [])
            ->map(fn ($id) => (string) $id)
            ->filter()
            ->values();

        if ($itemIds->isEmpty()) {
            throw ValidationException::withMessages([
                'void_item_ids' => ['Void request must include at least one item.'],
            ]);
        }

        $sale->loadMissing(['items', 'payments']);
        $items = $sale->items
            ->whereIn('id', $itemIds)
            ->filter(fn (SaleItem $item) => is_null($item->voided_at))
            ->values();

        if ($items->isEmpty()) {
            throw ValidationException::withMessages([
                'void_item_ids' => ['Selected items are already voided or unavailable.'],
            ]);
        }

        $voidReason = trim((string) ($request->reason ?: $note ?: 'Void item approved'));
        $timestamp = now();

        $items->each(function (SaleItem $item) use ($decider, $voidReason, $timestamp) {
            if (is_null($item->original_unit_price_before_void)) {
                $item->original_unit_price_before_void = (int) $item->unit_price;
            }
            if (is_null($item->original_line_total_before_void)) {
                $item->original_line_total_before_void = (int) $item->line_total;
            }
            $item->unit_price = 0;
            $item->line_total = 0;
            $item->voided_at = $timestamp;
            $item->voided_by_user_id = (string) $decider->id;
            $item->voided_by_name = $decider->name;
            $item->void_reason = $voidReason !== '' ? $voidReason : null;
            $item->save();
        });

        $this->recalculateSaleTotals($sale->fresh(['items', 'payments']));

        $request->decided_by_user_id = (string) $decider->id;
        $request->decided_by_name = $decider->name;
        $request->decided_at = $timestamp;
        $request->decision_note = $note;
        $request->status = SaleCancelRequest::STATUS_APPROVED;
        $request->save();

        $this->touchSaleSummary($sale, 'void_items_approved');

        return $request->refresh();
    }

    public function reject(SaleCancelRequest $request, User $decider, ?string $note = null): SaleCancelRequest
    {
        $request->decided_by_user_id = (string) $decider->id;
        $request->decided_by_name = $decider->name;
        $request->decided_at = now();
        $request->decision_note = $note;
        $request->status = SaleCancelRequest::STATUS_REJECTED;
        $request->save();

        return $request->refresh();
    }


    /** Caller holds sale lock in transaction. Mutates only the requested V4 sale. */
    public function applyVersionedVoid(SaleCancelRequest $request, $decider): void
    {
        $sale = $request->sale;
        if (!$sale || (string) $sale->status !== SaleStatuses::PAID || $request->void_financial_snapshot !== null) {
            throw ValidationException::withMessages(['void_items'=>['Sale not adjustable or VOID already applied.']]);
        }
        $sale->loadMissing(['items','payments']);
        $snapshot = $request->void_items_snapshot ?: [];
        $plan = \App\Support\VersionedVoidV4::plan($sale,$sale->items,$snapshot);
        if ($sale->payments->count() !== 1 || trim($plan['payment_method_name']) === '') {
            throw ValidationException::withMessages(['payment'=>['V4 VOID requires one recorded payment method.']]);
        }
        $payment = $sale->payments->first();
        if ((int) $payment->amount - (int) $sale->change_total !== $plan['before']['grand_total']) {
            throw ValidationException::withMessages(['payment'=>['V4 payment snapshot is inconsistent.']]);
        }
        foreach ($snapshot as $row) {
            $id = (string) ($row['sale_item_id'] ?? $row['id']);
            $item = $sale->items->first(fn ($i) => (string) $i->id === $id);
            $qty = (int) ($row['void_qty'] ?? $row['qty']);
            $unit = (int) $item->unit_price;
            $remaining = (int) $item->qty - $qty;
            if ($remaining > 0) {
                $void = $item->replicate();
                $item->qty = $remaining;
                $item->line_total = $remaining * $unit;
                $item->save();
            } else { $void = $item; }
            $void->qty = $qty;
            $void->unit_price = 0;
            $void->line_total = 0;
            $void->original_unit_price_before_void = $unit;
            $void->original_line_total_before_void = $unit * $qty;
            $void->voided_at = $request->decided_at ?: now();
            $void->voided_by_user_id = $decider?->id ? (string) $decider->id : null;
            $void->voided_by_name = trim((string) ($decider?->name ?? '')) ?: 'Outlet PIN';
            $void->void_reason = trim((string) ($request->reason ?: $request->decision_note ?: 'VOID approved'));
            $void->save();
        }
        $after = $plan['after'];
        foreach (['subtotal','tax_total','rounding_total','grand_total'] as $key) $sale->{$key} = $after[$key];
        // Persist verified original basis on the first successful approval only (inside sale lock).
        if (($sale->original_paid_pricing_snapshot ?? null) === null) $sale->original_paid_pricing_snapshot = $plan['original_paid_basis'];
        $sale->discount_amount = $sale->discount_total = $after['discount_amount'];
        $sale->paid_total = $after['grand_total']; $sale->change_total = 0;
        $sale->save();
        $payment->amount = $after['grand_total']; $payment->save();
        $request->void_financial_snapshot = $plan;
        $request->save();
        $this->touchSaleSummary($sale,'versioned_void_approved');
    }

    public function recalculateSaleTotals(Sale $sale): Sale
    {
        if (\App\Support\VersionedVoidV4::isV4($sale)) {
            throw ValidationException::withMessages(['void_items'=>['V4 requires versioned VOID snapshot.']]);
        }
        $sale->loadMissing(['items', 'payments']);

        $subtotal = (int) $sale->items->sum(fn (SaleItem $item) => max(0, (int) $item->line_total));
        $discountTotal = max(0, min($subtotal, (int) ($sale->discount_total ?? $sale->discount_amount ?? 0)));
        $taxPercent = max(0, (int) ($sale->tax_percent_snapshot ?? 0));
        $serviceChargeTotal = max(0, (int) ($sale->service_charge_total ?? 0));

        $preRounding = SaleAmountBreakdown::canonical($subtotal, $discountTotal, $taxPercent, 0, $serviceChargeTotal);
        $roundingSnapshot = SaleRounding::apply((int) $preRounding['before_rounding']);
        $canonical = SaleAmountBreakdown::canonical(
            $subtotal,
            $discountTotal,
            $taxPercent,
            (int) ($roundingSnapshot['rounding_total'] ?? 0),
            $serviceChargeTotal
        );

        $sale->subtotal = $subtotal;
        $sale->discount_amount = $discountTotal;
        $sale->discount_total = $discountTotal;
        $sale->tax_total = (int) $canonical['tax_total'];
        $sale->rounding_total = (int) $canonical['rounding_total'];
        $sale->grand_total = (int) $canonical['grand_total'];
        $sale->paid_total = (int) $sale->grand_total;
        $sale->change_total = 0;
        $sale->save();

        $payments = $sale->payments instanceof Collection ? $sale->payments : collect();
        if ($payments->isNotEmpty()) {
            $firstPayment = $payments->first();
            if ($firstPayment) {
                $firstPayment->amount = (int) $sale->grand_total;
                $firstPayment->save();
            }
            $payments->slice(1)->each(function ($payment) {
                $payment->amount = 0;
                $payment->save();
            });
        }

        $this->touchSaleSummary($sale, 'sale_totals_recalculated');

        return $sale->fresh(['items', 'payments', 'outlet', 'customer']);
    }

    private function touchSaleSummary(Sale|string|null $saleOrId, string $reason): void
    {
        try {
            if ($saleOrId instanceof Sale) {
                app(ReportDailySummaryRefreshService::class)->markSale($saleOrId, $reason);
                return;
            }

            $saleId = trim((string) $saleOrId);
            if ($saleId !== '') {
                app(ReportDailySummaryRefreshService::class)->markSale($saleId, $reason);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
