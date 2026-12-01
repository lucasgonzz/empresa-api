<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Marca vehicular del catálogo de un dueño. */
class VehicleBrand extends Model
{
    protected $fillable = ['user_id', 'name', 'normalized_name'];

    protected $casts = ['user_id' => 'integer'];

    /**
     * Mantiene la consulta base, que no necesita relaciones precargadas.
     * @param Builder $query
     * @return Builder
     */
    public function scopeWithAll(Builder $query): Builder
    {
        return $query;
    }
}
