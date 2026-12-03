<?php

declare(strict_types=1);

namespace App\Models\PurchasingV2;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class FundRequestV2Item extends Model
{
    use HasUlids;

    protected $table = 'pur_v2_request_items';
    protected $guarded = ['*'];
    protected function casts(): array
    {
        return ['metadata' => 'array', 'qty' => 'decimal:4', 'estimated_unit_price' => 'decimal:2', 'estimated_total' => 'decimal:2'];
    }
    public function request(): BelongsTo
    {
        return $this->belongsTo(FundRequestV2::class, 'request_id');
    }
}
