<?php

namespace App\Models\Backoffice;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class V17Chamber extends Model
{
    use HasUlids;

    protected $table = 'v17_chambers';

    protected $fillable = ['code', 'name', 'landing_path', 'sort_order', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }
}
