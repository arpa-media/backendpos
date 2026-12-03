<?php

namespace App\Models\Backoffice;

use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class V17UserCompanyMembership extends Model
{
    use HasUlids;

    protected $table = 'v17_user_company_memberships';

    protected $fillable = [
        'user_id', 'company_code', 'is_active', 'effective_from', 'effective_to', 'assigned_by_user_id',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'effective_from' => 'date', 'effective_to' => 'date'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function chambers()
    {
        return $this->hasMany(V17UserCompanyChamber::class, 'membership_id');
    }
}
