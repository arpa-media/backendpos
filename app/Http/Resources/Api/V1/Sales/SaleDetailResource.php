<?php

namespace App\Http\Resources\Api\V1\Sales;

use App\Http\Resources\Api\V1\Customers\CustomerResource;
use App\Support\DeliveryNoTaxReadModel;
use App\Support\TransactionDate;
use App\Http\Resources\Api\V1\Pos\SaleItemResource;
use App\Http\Resources\Api\V1\Pos\SalePaymentResource;
use App\Http\Resources\Api\V1\Sales\SaleCancelRequestResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SaleDetailResource extends JsonResource
{
    /**
     * @param Request $request
     */
    public function toArray($request): array
    {
        $s = $this->resource;

        $memberCustomer = strtolower(trim((string) ($s->discount_reason ?? ''))) === 'member';
        $printCustomerName = trim((string) ($s->bill_name ?: optional($s->customer)->name ?: ''));
        if ($memberCustomer && $printCustomerName !== '' && stripos($printCustomerName, 'Member ') !== 0) {
            $printCustomerName = 'Member ' . $printCustomerName;
        }


        $timezone = optional($s->outlet)->timezone;
        $rawCreatedAt = method_exists($s, 'getRawOriginal') ? $s->getRawOriginal('created_at') : $s->created_at;
        $rawUpdatedAt = method_exists($s, 'getRawOriginal') ? $s->getRawOriginal('updated_at') : $s->updated_at;

        $payload = [
            'id' => (string) $s->id,
            'outlet_id' => (string) $s->outlet_id,

            'sale_number' => (string) (($s->printed_sale_number ?? null) ?: $s->sale_number),
            'queue_no' => ($s->printed_queue_no ?? null) ? (string) $s->printed_queue_no : ($s->queue_no ? (string) $s->queue_no : null),
            'canonical_sale_number' => (string) $s->sale_number,
            'canonical_queue_no' => $s->queue_no ? (string) $s->queue_no : null,
            'printed_sale_number' => ($s->printed_sale_number ?? null) ? (string) $s->printed_sale_number : (string) $s->sale_number,
            'printed_queue_no' => ($s->printed_queue_no ?? null) ? (string) $s->printed_queue_no : ($s->queue_no ? (string) $s->queue_no : null),
            'printed_cashier_name' => ($s->printed_cashier_name ?? null) ? (string) $s->printed_cashier_name : (string) ($s->cashier_name ?? ''),
            'printed_at' => optional($s->printed_at)->toISOString(),
            'channel' => (string) $s->channel,
            'pricing_rule_version' => $s->pricing_rule_version,
            'online_order_source' => $s->online_order_source ? (string) $s->online_order_source : null,
            'status' => (string) $s->status,

            'bill_name' => (string) $s->bill_name,
            'is_member_customer' => $memberCustomer,
            'print_customer_name' => $printCustomerName !== '' ? $printCustomerName : null,
            'customer_id' => $s->customer_id ? (string) $s->customer_id : null,
            'table_chamber' => $s->table_chamber ? (string) $s->table_chamber : null,
            'table_number' => $s->table_number ? (string) $s->table_number : null,
            'customer' => $this->whenLoaded('customer', fn () => new CustomerResource($s->customer)),

            'cashier_id' => (string) $s->cashier_id,
            'cashier_name' => $s->cashier_name,
            'cashier' => [
                'id' => (string) $s->cashier_id,
                'name' => (string) ($s->cashier_name ?? ''),
            ],

            'outlet_name' => (string) optional($s->outlet)->name,
            'outlet_name_snapshot' => (string) (optional($s->outlet)->name ?? ''),
            'outlet_address' => (string) optional($s->outlet)->address,
            'outlet' => $s->relationLoaded('outlet') && $s->outlet
                ? [
                    'id' => (string) $s->outlet->id,
                    'name' => (string) $s->outlet->name,
                    'address' => (string) ($s->outlet->address ?? ''),
                    'timezone' => (string) ($s->outlet->timezone ?? config('app.timezone', 'Asia/Jakarta')),
                ]
                : null,

            'payment_method_name' => $s->payment_method_name,
            'payment_method_type' => $s->payment_method_type,

            'subtotal' => (int) $s->subtotal,

            'discount_type' => (string) ($s->discount_type ?? 'NONE'),
            'discount_value' => (int) ($s->discount_value ?? 0),
            'discount_amount' => (int) ($s->discount_amount ?? 0),
            'discount_reason' => $s->discount_reason,
            'discount_total' => (int) $s->discount_total,

            'tax_id' => $s->tax_id ? (string) $s->tax_id : null,
            // Patch-8: receipt should show "Tax (name)" instead of "No Tax".
            'tax_name' => (string) ($s->tax_name_snapshot ?? 'Tax'),
            'tax_percent' => (int) ($s->tax_percent_snapshot ?? 0),
            'tax_total' => (int) $s->tax_total,

            'service_charge_total' => (int) $s->service_charge_total,
            'total_before_rounding' => max(0, (int) $s->grand_total - (int) ($s->rounding_total ?? 0)),
            'rounding_total' => (int) ($s->rounding_total ?? 0),
            'grand_total' => (int) $s->grand_total,
            'paid_total' => (int) $s->paid_total,
            'change_total' => (int) $s->change_total,
            'marking' => (int) ($s->marking ?? 1),

            'note' => $s->note,

            'items' => SaleItemResource::collection($this->whenLoaded('items')),
            'payments' => SalePaymentResource::collection($this->whenLoaded('payments')),

            'latest_request_type' => method_exists($s, 'cancelRequests') && $s->relationLoaded('cancelRequests') && $s->cancelRequests->count()
                ? (string) optional($s->cancelRequests->sortByDesc('created_at')->first())->request_type
                : null,
            'cancel_requests' => SaleCancelRequestResource::collection($this->whenLoaded('cancelRequests')),
            'created_at' => TransactionDate::toSaleIso($rawCreatedAt, $timezone, (string) $s->sale_number),
            'updated_at' => TransactionDate::toSaleIso($rawUpdatedAt, $timezone, (string) $s->sale_number),
            'created_at_text' => TransactionDate::formatSaleLocal($rawCreatedAt, $timezone, (string) $s->sale_number),
            'updated_at_text' => TransactionDate::formatSaleLocal($rawUpdatedAt, $timezone, (string) $s->sale_number),
        ];

        return DeliveryNoTaxReadModel::normalizeSaleArray($payload);
    }
}
