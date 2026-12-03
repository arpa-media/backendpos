<?php

namespace App\Services\ErpV11;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * ERP-FIX V1 I05: payment methods are global; outlet availability lives only
 * in the active outlet_payment_method pivot. This query never writes data.
 */
final class I05OutletPaymentScope
{
    public static function assertReady(): void
    {
        if (! Schema::hasTable('outlet_payment_method')) {
            throw ValidationException::withMessages([
                'setup' => ['Missing outlet_payment_method. Apply the global payment method migration before Finance CoA mapping.'],
            ]);
        }
    }

    /** @param array<int, string> $outletIds */
    public static function forOutlets(array $outletIds): Builder
    {
        self::assertReady();
        $outletIds = array_values(array_unique(array_filter($outletIds, static fn ($value): bool => is_string($value) && $value !== '')));

        $query = DB::table('outlet_payment_method as opm')
            ->join('payment_methods as pm', 'pm.id', '=', 'opm.payment_method_id')
            ->whereIn('opm.outlet_id', $outletIds)
            ->where('opm.is_active', true)
            ->where('pm.is_active', true);

        if (Schema::hasColumn('payment_methods', 'deleted_at')) {
            $query->whereNull('pm.deleted_at');
        }

        return $query;
    }

    public static function existsForOutlet(string $outletId, string $paymentMethodId): bool
    {
        return self::forOutlets([$outletId])
            ->where('opm.outlet_id', $outletId)
            ->where('pm.id', $paymentMethodId)
            ->exists();
    }
}
