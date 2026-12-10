<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Modelo de la tabla `vehicle_versions` (extensión Autopartes). Siempre acotado por `user_id` del comercio. */
class VehicleVersion extends Model
{
    /** @var string */
    protected $table = 'vehicle_versions';

    /** @var array Columnas asignables en masa. */
    protected $fillable = ['user_id', 'vehicle_model_id', 'name', 'normalized_name'];

    /** @var array Tipos de las columnas (enteros y booleanos reales en el JSON). */
    protected $casts = ['user_id' => 'integer', 'vehicle_model_id' => 'integer'];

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
