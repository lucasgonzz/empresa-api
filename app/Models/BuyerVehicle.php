<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Modelo de la tabla `buyer_vehicles` (extensión Autopartes). Siempre acotado por `user_id` del comercio. */
class BuyerVehicle extends Model
{
    /** @var string */
    protected $table = 'buyer_vehicles';

    /** @var array Columnas asignables en masa. */
    protected $fillable = ['user_id', 'buyer_id', 'vehicle_brand_id', 'vehicle_model_id', 'vehicle_version_id', 'brand_text', 'model_text', 'version_text', 'year', 'plate', 'alias', 'is_default'];

    /** @var array Tipos de las columnas (enteros y booleanos reales en el JSON). */
    protected $casts = ['user_id' => 'integer', 'buyer_id' => 'integer', 'vehicle_brand_id' => 'integer', 'vehicle_model_id' => 'integer', 'vehicle_version_id' => 'integer', 'year' => 'integer', 'is_default' => 'boolean'];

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
