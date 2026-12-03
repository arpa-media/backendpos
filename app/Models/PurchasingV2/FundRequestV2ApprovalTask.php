<?php

declare(strict_types=1);

namespace App\Models\PurchasingV2;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class FundRequestV2ApprovalTask extends Model
{
    use HasUlids;

    protected $table = 'pur_v2_approval_tasks';
    protected $guarded = ['*'];
    protected function casts(): array
    {
        return ['actor_snapshot' => 'array', 'metadata' => 'array', 'decided_at' => 'datetime'];
    }
    public function request(): BelongsTo
    {
        return $this->belongsTo(FundRequestV2::class, 'request_id');
    }
}
