<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class UniversityBuilding extends Model
{
    protected $table = 'university_buildings';

    protected $primaryKey = 'building_id';

    protected $fillable = ['building_code', 'building_name', 'description', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(UniversityRoom::class, 'building_id', 'building_id');
    }
}
