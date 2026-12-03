<?php

declare(strict_types=1);

namespace App\Models\Cogs\V10;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

final class IngredientMapping extends Model
{
    use HasUlids;

    protected $table = 'cogs_v10_ingredient_mappings';

    protected $fillable = [
        'outlet_id', 'product_id', 'variant_id', 'modifier_id', 'modifier_note_id', 'slot_hash',
        'recipe_id', 'recipe_version_id', 'mapping_type', 'effective_from', 'effective_to',
        'lock_version', 'created_by_user_id', 'updated_by_user_id',
    ];

    protected $casts = [
        'effective_from' => 'date:Y-m-d',
        'effective_to' => 'date:Y-m-d',
        'lock_version' => 'integer',
    ];
}
