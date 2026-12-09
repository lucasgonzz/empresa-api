<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Modelo vehicular de una marca y un dueño. */
class VehicleModel extends Model
{
    protected $fillable = ['user_id', 'vehicle_brand_id', 'name', 'normalized_name'];

    protected $casts = ['user_id' => 'integer', 'vehicle_brand_id' => 'integer'];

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
