<?php

declare(strict_types=1);

namespace App\Models\PurchasingV2;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** PRv2 shared vendor entity, intentionally unrelated to legacy pur_supplier_sources. */
final class ErpPdFlowV2I03Vendor extends Model
{
    use HasUlids;

    protected $table = 'pd_v2_vendors';

    protected $guarded = ['*'];

    protected $hidden = ['bank_account_ciphertext', 'bank_account_fingerprint', 'vendor_key'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'archived_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
