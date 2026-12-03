<?php

namespace App\Models\Cogs\V10;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class GlobalRecipe extends Model
{
    use HasUlids;

    protected $table = 'cogs_v10_global_recipes';

    protected $fillable = ['recipe_code', 'name', 'is_archived', 'created_by_user_id', 'updated_by_user_id'];

    protected function casts(): array
    {
        return ['is_archived' => 'boolean'];
    }

    public function versions()
    {
        return $this->hasMany(GlobalRecipeVersion::class, 'recipe_id')->orderByDesc('version_no');
    }

    public function latestVersion()
    {
        return $this->hasOne(GlobalRecipeVersion::class, 'recipe_id')->ofMany('version_no', 'max');
    }
}
