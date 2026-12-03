<?php

namespace App\Models\Backoffice;

use App\Models\AccessLevel;
use App\Models\AccessRole;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class V17UserCompanyChamber extends Model
{
    use HasUlids;

    protected $table = 'v17_user_company_chambers';

    protected $fillable = [
        'membership_id', 'chamber_code', 'access_role_id', 'access_level_id', 'is_active',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function membership()
    {
        return $this->belongsTo(V17UserCompanyMembership::class, 'membership_id');
    }

    public function role()
    {
        return $this->belongsTo(AccessRole::class, 'access_role_id');
    }

    public function level()
    {
        return $this->belongsTo(AccessLevel::class, 'access_level_id');
    }
}
