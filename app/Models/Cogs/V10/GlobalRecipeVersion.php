<?php

namespace App\Models\Cogs\V10;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class GlobalRecipeVersion extends Model
{
    use HasUlids;

    protected $table = 'cogs_v10_global_recipe_versions';

    protected $fillable = [
        'recipe_id', 'version_no', 'name', 'status', 'effective_from', 'effective_to',
        'yield_quantity', 'notes', 'lock_version', 'snapshot_hash',
        'created_by_user_id', 'updated_by_user_id', 'published_by_user_id', 'published_at',
    ];

    protected function casts(): array
    {
        return [
            'version_no' => 'integer', 'lock_version' => 'integer',
            'effective_from' => 'date:Y-m-d', 'effective_to' => 'date:Y-m-d',
            'yield_quantity' => 'decimal:8', 'published_at' => 'datetime',
        ];
    }

    public function recipe()
    {
        return $this->belongsTo(GlobalRecipe::class, 'recipe_id');
    }

    public function items()
    {
        return $this->hasMany(GlobalRecipeItem::class, 'recipe_version_id')->orderBy('sort_order');
    }
}
