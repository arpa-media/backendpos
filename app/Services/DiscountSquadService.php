<?php

namespace App\Services;

use App\Models\Discount;
use App\Models\DiscountSquadUsage;
use App\Models\Outlet;
use App\Models\Sale;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class DiscountSquadService
{
    public function __construct(private readonly DiscountSquadIdentityResolver $identityResolver)
    {
    }

    public function currentPeriodKey(?string $timezone = null): string
    {
        return now($this->normalizeTimezone($timezone))->format('ymd');
    }

    public function periodKeyForMoment($moment, ?string $timezone = null): string
    {
        $tz = $this->normalizeTimezone($timezone);

        try {
            if ($moment instanceof \DateTimeInterface) {
                return Carbon::instance($moment)->setTimezone($tz)->format('ymd');
            }

            if (is_string($moment) && trim($moment) !== '') {
                return Carbon::parse($moment)->setTimezone($tz)->format('ymd');
            }
        } catch (\Throwable) {
            // fallback below
        }

        return $this->currentPeriodKey($tz);
    }

    public function normalizeTimezone(?string $timezone = null): string
    {
        $value = trim((string) ($timezone ?: config('app.timezone', 'Asia/Jakarta')));

        return $value !== '' ? $value : 'Asia/Jakarta';
    }

    public function resolveOutletTimezone(?string $outletId): string
    {
        $outletId = trim((string) $outletId);
        if ($outletId === '') {
            return $this->normalizeTimezone();
        }

        $timezone = Outlet::query()->whereKey($outletId)->value('timezone');

        return $this->normalizeTimezone(is_string($timezone) ? $timezone : null);
    }

    public function normalizeNisj(?string $nisj): string
    {
        return trim((string) $nisj);
    }

    /** Legacy method name kept; returns a business identity, not a login User. */
    public function findUserByNisj(?string $nisj): ?DiscountSquadIdentity
    {
        return $this->identityResolver->find($nisj);
    }

    public function isAvailableForNisj(?string $nisj, ?string $periodKey = null): bool
    {
        $normalized = $this->normalizeNisj($nisj);
        if ($normalized === '') {
            return false;
        }

        return ! DiscountSquadUsage::query()
            ->whereRaw('LOWER(TRIM(nisj)) = ?', [DiscountSquadIdentity::key($normalized)])
            ->where('period_key', $periodKey ?: $this->currentPeriodKey())
            ->exists();
    }

    public function findCommittedRetrySale(
        ?string $nisj,
        ?string $periodKey,
        ?string $outletId,
        ?string $clientSyncId
    ): ?Sale {
        $normalizedNisj = $this->normalizeNisj($nisj);
        $normalizedPeriod = trim((string) $periodKey);
        $normalizedOutletId = trim((string) $outletId);
        $normalizedClientSyncId = trim((string) $clientSyncId);

        if ($normalizedNisj === '' || $normalizedPeriod === '' || $normalizedOutletId === '' || $normalizedClientSyncId === '') {
            return null;
        }

        // This method is called from the checkout DB transaction only after the quota
        // appears occupied. A locking read intentionally bypasses an older repeatable-read
        // snapshot and waits for an overlapping first sync request to commit.
        $usage = DiscountSquadUsage::query()
            ->whereRaw('LOWER(TRIM(nisj)) = ?', [DiscountSquadIdentity::key($normalizedNisj)])
            ->where('period_key', $normalizedPeriod)
            ->lockForUpdate()
            ->first();

        if (! $usage) {
            return null;
        }

        $sale = Sale::query()
            ->whereKey((string) $usage->sale_id)
            ->where('outlet_id', $normalizedOutletId)
            ->where('client_sync_id', $normalizedClientSyncId)
            ->lockForUpdate()
            ->first();

        return $sale?->load(['items', 'payments', 'customer', 'outlet']);
    }

    public function quotaPayloadForUser(?DiscountSquadIdentity $user, ?string $periodKey = null): array
    {
        $period = $periodKey ?: $this->currentPeriodKey();
        $nisj = $this->normalizeNisj($user?->nisj);
        $available = $nisj !== '' && $this->isAvailableForNisj($nisj, $period);

        return [
            'period_key' => $period,
            'quota_total' => 1,
            'quota_used' => $available ? 0 : 1,
            'quota_remaining' => $available ? 1 : 0,
            'quota_available' => $available,
            'quota_message' => $available
                ? 'Jatah discount squad masih tersedia untuk hari ini.'
                : 'Jatah discount squad sudah terpakai untuk hari ini.',
        ];
    }

    public function searchUsers(string $q, int $limit = 10, ?string $timezone = null): Collection
    {
        $period = $this->currentPeriodKey($timezone);

        return $this->identityResolver->search($q, $limit)
            ->map(fn (DiscountSquadIdentity $identity) => array_merge(
                $identity->lookupPayload(),
                $this->quotaPayloadForUser($identity, $period),
            ))
            ->values();
    }

    public function registerUsage(
        Discount $discount,
        Sale $sale,
        DiscountSquadIdentity $identity,
        string $period
    ): DiscountSquadUsage {
        $nisj = $this->normalizeNisj($identity->nisj);

        // Checkout already computed the business-date key using transactionAt
        // and outlet timezone; never replace it with the sync/server date.
        if ($nisj === '' || !preg_match('/^\d{6}$/D', $period)
            || $period !== (string) $sale->discount_squad_period_key) {
            throw ValidationException::withMessages([
                'discount_squad_nisj' => ['NISJ atau periode discount squad tidak valid.'],
            ]);
        }

        if (! $this->isAvailableForNisj($nisj, $period)) {
            throw ValidationException::withMessages([
                'discount_squad_nisj' => ['Jatah discount squad untuk NISJ tersebut sudah terpakai hari ini.'],
            ]);
        }

        try {
            return DiscountSquadUsage::query()->create([
                'discount_id' => (string) $discount->id,
                'sale_id' => (string) $sale->id,
                'outlet_id' => (string) $sale->outlet_id,
                'user_id' => $identity->userId,
                'nisj' => $nisj,
                'user_name' => $identity->snapshotName(),
                'period_key' => $period,
                'used_at' => now(),
            ]);
        } catch (QueryException $e) {
            // Unique key is the final concurrency gate. Do not hide missing
            // tables, FK errors or other infrastructure errors as quota failures.
            if (!($e instanceof UniqueConstraintViolationException)
                && (string) ($e->errorInfo[1] ?? '') !== '1062'
                && (string) ($e->errorInfo[0] ?? '') !== '23505') {
                throw $e;
            }
            throw ValidationException::withMessages([
                'discount_squad_nisj' => ['Jatah discount squad untuk NISJ tersebut sudah terpakai hari ini.'],
            ]);
        }
    }
}
