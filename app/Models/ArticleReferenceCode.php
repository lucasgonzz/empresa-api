<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Modelo de la tabla `article_reference_codes` (extensión Autopartes). Siempre acotado por `user_id` del comercio. */
class ArticleReferenceCode extends Model
{
    /** @var string */
    protected $table = 'article_reference_codes';

    /** @var array Columnas asignables en masa. */
    protected $fillable = ['user_id', 'article_id', 'code', 'normalized_code', 'source'];

    /** @var array Tipos de las columnas (enteros y booleanos reales en el JSON). */
    protected $casts = ['user_id' => 'integer', 'article_id' => 'integer'];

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
