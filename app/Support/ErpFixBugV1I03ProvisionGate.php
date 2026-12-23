<?php

namespace App\Support;

use App\Models\PosProvisionControl;
use Illuminate\Support\Facades\DB;

/** Existing per-outlet provisioning policy. No writes, no token revocation. */
final class ErpFixBugV1I03ProvisionGate
{
    public const BLOCKED = 'POS_PROVISION_BLOCKED';
    public const UNAVAILABLE = 'POS_PROVISION_UNAVAILABLE';

    /** Missing row means default Allowed; missing storage is not a missing row. */
    public static function allowed(?bool $explicit): bool
    {
        return $explicit !== false;
    }

    public static function denialFor(string $userId, string $outletId, bool $lock = false): ?string
    {
        if ($userId === '' || $outletId === '' || ! DB::getSchemaBuilder()->hasTable('pos_provision_controls')) {
            return self::UNAVAILABLE;
        }
        $query = PosProvisionControl::query()->useWritePdo()->where('user_id', $userId)->where('outlet_id', $outletId);
        // When issuing a credential, caller holds the same user row lock as the control writer.
        if ($lock) $query->lockForUpdate();
        $row = $query->first(['allow_provision']);
        return self::allowed($row === null ? null : (bool) $row->allow_provision) ? null : self::BLOCKED;
    }

    public static function message(string $code): string
    {
        return $code === self::BLOCKED
            ? 'Provision POS user diblokir untuk outlet ini. Hubungi admin.'
            : 'Status provision POS belum dapat diverifikasi. Hubungi admin.';
    }
}
