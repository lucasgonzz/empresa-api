<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Intervalo inclusivo de compatibilidad entre un artículo y un modelo. */
class ArticleVehicleCompatibility extends Model
{
    protected $fillable = ['user_id', 'article_id', 'vehicle_model_id', 'vehicle_version_id', 'year_from', 'year_to', 'observation'];

    protected $casts = ['user_id' => 'integer', 'article_id' => 'integer', 'vehicle_model_id' => 'integer', 'vehicle_version_id' => 'integer', 'year_from' => 'integer', 'year_to' => 'integer'];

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
