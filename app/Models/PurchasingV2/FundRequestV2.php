<?php

declare(strict_types=1);

namespace App\Models\PurchasingV2;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class FundRequestV2 extends Model
{
    use HasUlids;

    protected $table = 'pur_v2_requests';

    // No mass assignment from client. I05 will own creation with server-resolved identity.
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'context_snapshot' => 'array',
            'status_changed_at' => 'datetime',
            'submitted_at' => 'datetime',
            'closed_at' => 'datetime',
            'lock_version' => 'integer',
        ];
    }

    public function events(): HasMany
    {
        return $this->hasMany(FundRequestV2Event::class, 'request_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(FundRequestV2Item::class, 'request_id');
    }

    public function approvalTasks(): HasMany
    {
        return $this->hasMany(FundRequestV2ApprovalTask::class, 'request_id');
    }
}
